<?php
/** Verify deadline-only repair deferral and failure-record ordering without host commands. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/matcherFixture.php';
require_once dirname(__DIR__, 2).'/systemdControlChannel.php';

class SystemdControlChannelDeferralTest extends TestCase
{
    public function setUp(): void
    {
        $this->pmssTrackEnvOverrides(['PMSS_RUNTIME_DIR' => $this->pmssMakeTempDir('control-defer-')]);
    }

    /** Fail the selected probe once, then supply health if recovery reprobes. */
    private function check($result, bool $sessions, callable $starvation, array &$steps, array &$logs, array &$commands): int
    {
        $version = ['rc' => 0, 'stdout' => 'Version=252'];
        $results = array_merge($sessions ? [$version, $result] : [$result], [$version, ['rc' => 0]]);
        $capture = static function ($command, $timeout) use (&$results, &$commands) {
            $commands[] = [$command, $timeout];
            return array_shift($results);
        };
        return \pmssSystemdControlChannelCheck($capture, $this->pmssMakeStepRunner($steps),
            $this->pmssMakeArrayLogger($logs), 'pmssSystemdControlChannelRecordIo', $starvation);
    }

    public function testBothProbeDeadlinesDeferOnlyAfterRecordingAndBeforeLogging(): void
    {
        foreach ([false, true] as $sessions) foreach ([124, 137] as $rc) {
            foreach (['host CPU starved (cpu steal 74.0% >= 25%)', 'host CPU load could not be measured'] as $verdict) {
                \pmssSystemdControlChannelRecordIo('');
                $steps = []; $logs = []; $commands = []; $calls = 0;
                $reason = $sessions ? 'loginctl_sessions' : 'systemctl_version';
                $starvation = function () use (&$calls, &$logs, $reason, $verdict): string {
                    ++$calls;
                    $record = json_decode(file_get_contents(\pmssSystemdControlChannelRecordPath()), true);
                    $this->assertSame(1, $record['consecutive_failures']);
                    $this->assertSame($reason, $record['reason']);
                    $this->assertSame([], $logs, 'record, then verdict, then failure log');
                    return $verdict;
                };
                $this->assertSame(1, $this->check(['rc' => $rc, 'stderr' => "deadline reached\nignored"],
                    $sessions, $starvation, $steps, $logs, $commands));
                $this->assertSame(1, $calls);
                $this->assertSame([], $steps);
                $this->assertSame($sessions ? 2 : 1, count($commands), 'no recovery reprobe');
                $this->assertSame(array_fill(0, count($commands), 15), array_column($commands, 1));
                $this->assertSame(1, count($logs));
                $this->assertMatches('/^control channel failed: '.$reason.'; rc='.$rc.' seconds=\d+\.\d{3} stderr=deadline reached; repair deferred: /', $logs[0]);
                $this->assertStringContainsString('repair deferred: '.$verdict, $logs[0]);
                $this->assertStringNotContainsString('starting recovery', $logs[0]);
                $this->assertTrue(is_file(\pmssSystemdControlChannelRecordPath()));
            }
        }
    }

    public function testDeadlineWithCpuToSpareRunsAllThreeSteps(): void
    {
        foreach ([false, true] as $sessions) foreach ([124, 137] as $rc) {
            $steps = []; $logs = []; $commands = []; $calls = 0;
            $starvation = static function () use (&$calls): string { ++$calls; return ''; };
            $this->assertSame(0, $this->check(['rc' => $rc], $sessions, $starvation, $steps, $logs, $commands));
            $this->assertSame(1, $calls);
            $this->assertSame([
                'timeout --kill-after=5s 45s systemctl daemon-reexec',
                'timeout --kill-after=5s 45s systemctl restart dbus',
                'timeout --kill-after=5s 45s systemctl restart systemd-logind',
            ], array_column($steps, 1));
            $this->assertSame($sessions ? 4 : 3, count($commands));
            $this->assertStringContainsString('; starting recovery', $logs[0]);
            $this->assertSame('control channel recovered', $logs[1]);
            $this->assertFalse(is_file(\pmssSystemdControlChannelRecordPath()));
        }
    }

    public function testErrorsAndMalformedEvidenceRepairWithoutReadingLoad(): void
    {
        $lookup = new \PmssTestingOffsetTrap(new \Error('unexpected lookup'), ['rc' => 124]);
        $text = \pmssTestingStringableValue('bad', new \Error('unexpected conversion'));
        $cases = [null, new \stdClass(), $lookup, [], ['rc' => '124'], ['rc' => 124.0],
            ['rc' => 1], ['rc' => 1, 'stderr' => $text], ['rc' => $text, 'stderr' => []]];
        foreach ([false, true] as $sessions) foreach ($cases as $result) {
            $steps = []; $logs = []; $commands = [];
            $this->assertSame(0, $this->check($result, $sessions,
                static function (): string { throw new \RuntimeException('only deadlines may read load'); },
                $steps, $logs, $commands));
            $this->assertSame(3, count($steps));
            $rc = is_array($result) && ($result['rc'] ?? null) === 1 ? '1' : 'unknown';
            $this->assertStringContainsString('; rc='.$rc.' seconds=', $logs[0]);
            $this->assertStringContainsString(' stderr=; starting recovery', $logs[0]);
        }
    }
}
