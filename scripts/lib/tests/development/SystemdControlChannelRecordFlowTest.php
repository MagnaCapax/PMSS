<?php
/** Verify control-channel failure records survive failed and interrupted recovery. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/systemdControlChannel.php';

class SystemdControlChannelRecordFlowTest extends TestCase
{
    public function setUp(): void
    {
        $this->pmssTrackEnvOverrides(['PMSS_RUNTIME_DIR' => $this->pmssMakeTempDir('control-flow-')]);
    }

    /** Supply functional probe responses without running manager commands. */
    private function capture(array $results): callable
    {
        return static function () use (&$results): array { return array_shift($results); };
    }

    public function testBothSuccessfulPathsRemoveAnExistingRecord(): void
    {
        $healthy = [['rc' => 0, 'stdout' => 'Version=252'], ['rc' => 0]];
        foreach ([$healthy, array_merge([['rc' => 1]], $healthy)] as $results) {
            $this->assertTrue(\pmssSystemdControlChannelRecordIo('systemctl_version'));
            $logs = [];
            $this->assertSame(0, \pmssSystemdControlChannelCheck($this->capture($results),
                static function (): int { return 0; }, $this->pmssMakeArrayLogger($logs), 'pmssSystemdControlChannelRecordIo'));
            $this->assertSame(false, is_file(\pmssSystemdControlChannelRecordPath()));
            if (count($results) === 2) {
                $this->assertSame([], $logs);
            } else {
                $this->assertSame(2, count($logs));
                $this->assertMatches('/^control channel failed: systemctl_version; rc=1 seconds=\d+\.\d{3} stderr=; starting recovery$/', $logs[0]);
                $this->assertSame('control channel recovered', $logs[1]);
            }
        }
    }

    public function testBothFailurePathsLeaveTheDetectionRecord(): void
    {
        foreach ([124, 0] as $stepResult) {
            \pmssSystemdControlChannelRecordIo('');
            $logs = [];
            $results = [['rc' => 0, 'stdout' => 'Version=252'], ['rc' => 1], ['rc' => 1]];
            $this->assertSame(1, \pmssSystemdControlChannelCheck($this->capture($results),
                static function () use ($stepResult): int { return $stepResult; },
                $this->pmssMakeArrayLogger($logs), 'pmssSystemdControlChannelRecordIo'));
            $record = json_decode(file_get_contents(\pmssSystemdControlChannelRecordPath()), true);
            $this->assertSame(1, $record['consecutive_failures']);
            $this->assertSame('loginctl_sessions', $record['reason']);
        }
    }

    public function testRecordExistsBeforeTheFirstLogEvenIfLoggingThrows(): void
    {
        $this->assertThrowsRuntime(function (): void {
            \pmssSystemdControlChannelCheck($this->capture([['rc' => 1]]),
                static function (): int { throw new \RuntimeException('unexpected recovery'); },
                static function (): void { throw new \RuntimeException('log stalled'); },
                'pmssSystemdControlChannelRecordIo');
        }, 'log stalled');
        $this->assertSame(1, json_decode(file_get_contents(\pmssSystemdControlChannelRecordPath()), true)['consecutive_failures']);
    }

    public function testFailedAndThrowingIoKeepSuccessfulAndFailedReturnCodes(): void
    {
        foreach ([false, true] as $throws) {
            $io = static function () use ($throws): bool {
                if ($throws) throw new \RuntimeException('I/O failed');
                return false;
            };
            foreach ([0, 1] as $expected) {
                $logs = [];
                $results = $expected === 0 ? [['rc' => 0, 'stdout' => 'Version=252'], ['rc' => 0]] : [['rc' => 1]];
                $this->assertSame($expected, \pmssSystemdControlChannelCheck($this->capture($results),
                    static function (): int { return 1; }, $this->pmssMakeArrayLogger($logs), $io));
                $this->assertSame(1, count(array_filter($logs, static function ($line): bool { return strpos($line, '[WARN]') === 0; })));
            }
        }
    }
}
