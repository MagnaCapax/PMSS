<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/rtorrent/watchdog.php';

class rtorrentWatchdogDecisionTest extends TestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-rtorrent-watchdog-']; }

    public function testCronLogHonorsForceAndDebugFlags(): void
    {
        $this->assertSame('', $this->pmssCaptureStdout(static function (): void {
            \pmssCheckRtorrentLog('hidden', false, false);
        })[1]);

        foreach ([[true, false], [false, true]] as $case) {
            $output = $this->pmssCaptureStdout(static function () use ($case): void {
                \pmssCheckRtorrentLog('visible', $case[0], $case[1]);
            })[1];
            $this->assertStringContainsString(' visible', $output);
        }
    }

    public function testWatchdogStatePathsPreserveExistingFileNames(): void
    {
        $paths = \rtorrentProcessWatchdogStatePaths('/run/pmss/', 'fixtur01');

        $this->assertEquals([
            'missing' => '/run/pmss/checkRtorrent-missing-fixtur01.ts',
            'unresponsive' => '/run/pmss/checkRtorrent-unresponsive-fixtur01.ts',
            'acceptQueueWedge' => '/run/pmss/checkRtorrent-accept-queue-fixtur01.count',
            'startMarker' => '/run/pmss/checkRtorrent-started-fixtur01.ts',
            'startFailure' => '/run/pmss/checkRtorrent-start-failure-fixtur01.count',
            'sessionReset' => '/run/pmss/checkRtorrent-session-reset-fixtur01.ts',
            'escalation' => '/run/pmss/checkRtorrent-escalated-fixtur01.flag',
        ], $paths);
    }

    public function testClearResolvedWatchdogStatePreservesExistingMarkerSemantics(): void
    {
        $state = \rtorrentProcessWatchdogStatePaths($this->tempDir, 'fixtur01');
        $this->pmssWriteFiles('/', array_fill_keys($state, '1'));

        \rtorrentProcessClearResolvedWatchdogState($state, true, false);
        $this->assertFalse(file_exists($state['missing']), 'missing marker clears once rtorrent is present');
        $this->assertTrue(file_exists($state['acceptQueueWedge']), 'queue wedge marker remains while rtorrent is present');
        foreach (['startMarker', 'startFailure', 'sessionReset', 'escalation'] as $key) {
            $this->assertFalse(file_exists($state[$key]), $key.' clears once start path has resolved');
        }

        $this->pmssWriteFiles('/', array_fill_keys($state, '1'));
        \rtorrentProcessClearResolvedWatchdogState($state, false, false);
        $this->assertFalse(file_exists($state['missing']), 'missing marker clears when no executor remains');
        $this->assertFalse(file_exists($state['acceptQueueWedge']), 'queue wedge marker clears when rtorrent is gone');
        foreach (['startMarker', 'startFailure', 'sessionReset', 'escalation'] as $key) {
            $this->assertTrue(file_exists($state[$key]), $key.' remains until a process or executor appears');
        }
    }

    public function testStateWritesRequireCompletePayloads(): void
    {
        // Inject write results in a child process without touching live marker files.
        $script = 'namespace WatchdogStateWriteFixture;'.$this->pmssInlinePhpLimitedWriteShims().$this->pmssInlinePhpFileWriteCompleteShim();
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/rtorrent/watchdogState.php', 'WatchdogStateWriteFixture', ['watchdogEscalation.php']);
        $script .= <<<'PHP'
[$path, $payload, $GLOBALS['limit'], $escalation] = json_decode(getenv('PMSS_TEST_STATE_WRITE'), true);
$GLOBALS['requests'] = [];
$result = $escalation
    ? rtorrentProcessWriteEscalationState($path, 'fixtur01', 6, 900)
    : rtorrentProcessWriteStateFile($path, $payload);
echo json_encode([$result, file_get_contents($path), $GLOBALS['requests']]);
PHP;
        $path = $this->tempDir.'/write-marker';
        foreach (['', '0', '1700000000', "binary\0payload", '{"timestamp":900,"user":"fixtur01","count":6}'] as $payload) {
            $escalation = substr($payload, 0, 1) === '{';
            foreach ([false, 0, 1, max(0, strlen($payload) - 1), strlen($payload), null] as $limit) {
                $this->pmssWriteFile($path, 'prior marker');
                $bytes = $limit === false ? 'prior marker' : ($limit === null ? $payload : substr($payload, 0, $limit));
                $complete = $limit !== false && ($limit === null || $limit >= strlen($payload));
                $this->assertSame([$complete, $bytes, [[$path, $payload, LOCK_EX]]],
                    $this->pmssRunInlinePhpJson($script, [
                        'PMSS_TEST_STATE_WRITE' => json_encode([$path, $payload, $limit, $escalation]),
                    ]));
            }
        }
    }

    public function testEscalationEncodingFailurePreservesExistingAndAbsentMarkers(): void
    {
        $path = \rtorrentProcessWatchdogStatePaths($this->tempDir, 'fixtur01')['escalation'];
        $original = '{"timestamp":900,"user":"fixtur01","count":6}';
        // Invalid UTF-8 at each position and truncated/overlong sequences fail encoding.
        foreach (["\xfffixtur01", "fix\xfftur01", "fixtur01\xff", "\xc3", "\xc0\xaf"] as $user) {
            $this->pmssWriteFile($path, $original);
            $this->assertFalse(\rtorrentProcessWriteEscalationState($path, $user, 7, 1000));
            $this->assertSame($original, file_get_contents($path));
            $this->assertSame(['action' => 'wait', 'age' => 100], \rtorrentProcessEscalationRetryState($path, 180, 1000));

            unlink($path);
            $this->assertFalse(\rtorrentProcessWriteEscalationState($path, $user, 7, 1000));
            $this->assertFalse(file_exists($path));
        }
    }

    public function testEscalationEncodingPreservesLegacyBytes(): void
    {
        $path = \rtorrentProcessWatchdogStatePaths($this->tempDir, 'fixtur01')['escalation'];
        foreach ([
            ['fixtur01', 'fixtur01'],
            ['', ''],
            ['a/b', 'a\\/b'],
            ["a\n", 'a\\n'],
            ["\xc3\xa4", '\\u00e4'],
        ] as $case) {
            $this->assertTrue(\rtorrentProcessWriteEscalationState($path, $case[0], 6, 900));
            $this->assertSame('{"timestamp":900,"user":"'.$case[1].'","count":6}', file_get_contents($path));
        }
        $this->assertFalse(\rtorrentProcessWriteEscalationState($this->tempDir.'/missing/marker', 'fixtur01', 6, 900));
    }

    public function testEscalationRetryStateUsesMarkerTimestamp(): void
    {
        $state = \rtorrentProcessWatchdogStatePaths($this->tempDir, 'fixtur01');

        $this->assertSame(['action' => 'record', 'age' => 0], \rtorrentProcessEscalationRetryState($state['escalation'], 180, 1000));

        \rtorrentProcessWriteEscalationState($state['escalation'], 'fixtur01', 6, 900);
        $this->assertSame(['action' => 'wait', 'age' => 99], \rtorrentProcessEscalationRetryState($state['escalation'], 180, 999));
        $this->assertSame(['action' => 'retry', 'age' => 180], \rtorrentProcessEscalationRetryState($state['escalation'], 180, 1080));

        $this->pmssWriteFile($state['escalation'], '500');
        $this->assertSame(['action' => 'retry', 'age' => 500], \rtorrentProcessEscalationRetryState($state['escalation'], 180, 1000));

        $this->pmssWriteFile($state['escalation'], 'not-json');
        $this->assertSame(['action' => 'record', 'age' => 0], \rtorrentProcessEscalationRetryState($state['escalation'], 180, 1000));
    }

    public function testEscalatedStartFailureRetriesOnceAfterBoundedIntervalAndClearsOnSuccess(): void
    {
        $state = \rtorrentProcessWatchdogStatePaths($this->tempDir, 'fixtur01');
        \rtorrentProcessWriteEscalationState($state['escalation'], 'fixtur01', 6, time() - 3600);
        $attempts = 0;

        $this->pmssCaptureStdout(static function () use ($state, &$attempts): void {
            \pmssCheckRtorrentHandleEscalatedStartFailure(
                'fixtur01',
                $state,
                6,
                180,
                self::pmssMakeCallbacks(['log' => null])['log'],
                false,
                static function (string $user, callable $logCallback, string $startMarker) use (&$attempts): int {
                    $attempts++;
                    file_put_contents($startMarker, 'started');
                    return 0;
                }
            );
        });

        $this->assertSame(1, $attempts, 'elapsed escalation interval should permit exactly one start attempt');
        $this->assertFalse(file_exists($state['escalation']), 'successful bounded retry clears escalation flag');
        $this->assertSame('started', (string) file_get_contents($state['startMarker']));
    }

    public function testEscalatedStartFailureWaitsBeforeBoundedInterval(): void
    {
        $state = \rtorrentProcessWatchdogStatePaths($this->tempDir, 'fixtur01');
        \rtorrentProcessWriteEscalationState($state['escalation'], 'fixtur01', 6, time());
        $before = (string) file_get_contents($state['escalation']);
        $attempts = [];

        $this->pmssCaptureStdout(static function () use ($state, &$attempts): void {
            \pmssCheckRtorrentHandleEscalatedStartFailure(
                'fixtur01',
                $state,
                6,
                3600,
                self::pmssMakeCallbacks(['log' => null])['log'],
                false,
                self::pmssMakeCallbacks(['start' => 0], $attempts)['start']
            );
        });

        $this->assertSame([], $attempts, 'fresh escalation interval must not attempt a start');
        $this->assertSame($before, (string) file_get_contents($state['escalation']), 'waiting must not re-arm the interval');
        $this->assertFalse(file_exists($state['startMarker']), 'waiting must not touch the start marker');
    }

    public function testEscalatedStartFailureRearmsAfterFailedOneShot(): void
    {
        $state = \rtorrentProcessWatchdogStatePaths($this->tempDir, 'fixtur01');
        \rtorrentProcessWriteEscalationState($state['escalation'], 'fixtur01', 6, time() - 3600);
        $before = time();
        $attempts = [];

        $this->pmssCaptureStdout(static function () use ($state, &$attempts): void {
            \pmssCheckRtorrentHandleEscalatedStartFailure(
                'fixtur01',
                $state,
                7,
                180,
                self::pmssMakeCallbacks(['log' => null])['log'],
                false,
                self::pmssMakeCallbacks(['start' => 1], $attempts)['start']
            );
        });

        $payload = json_decode((string) file_get_contents($state['escalation']), true);
        $this->assertSame(['start'], $attempts, 'failed one-shot still attempts only once');
        $this->assertTrue(is_array($payload), 'failed one-shot should leave a JSON escalation marker');
        $this->pmssAssertArraySubsetSame(['user' => 'fixtur01', 'count' => 7], $payload);
        $this->assertTrue((int) $payload['timestamp'] >= $before, 'failed one-shot should re-arm the interval from now');
    }

    public function testGraceStateUsesBaseAndExtendsAfterRecentRestartMarkers(): void
    {
        $marker = $this->tempDir.'/restart-marker';

        foreach ([
            [null, 1000, 120, 0],
            ['900', 1000, 600, 100],
            ['1000', 1000, 120, 0],
            ['1000', 999, 120, 0],
            ['1000', 8199, 600, 7199],
            ['1000', 8200, 1200, 7200],
            ['1000', 9000, 1200, 8000],
            ['1000', 15399, 1200, 14399],
            ['1000', 15400, 120, 14400],
            ['1', 20001, 120, 20000],
        ] as $case) {
            if ($case[0] === null) {
                @unlink($marker);
            } else {
                $this->pmssWriteFile($marker, $case[0]);
            }
            $this->assertEquals(['grace' => $case[2], 'restartAge' => $case[3]], \rtorrentProcessUnresponsiveGraceState($marker, 120, $case[1]));
        }
    }

    public function testScgiDecisionExtendsGraceForUnsafeStatesOrOpenQueue(): void
    {
        $path = $this->tempDir.'/accept-queue.count';
        $aliveStates = [44 => ['pid' => 44, 'stat' => 'Sl', 'wchan' => 'poll_schedule_timeout']];

        foreach ([
            'missing process state' => [[44], [], ['recvQ' => 100, 'sendQ' => 100], 'process state is unavailable'],
            'uninterruptible I/O state' => [[44], [44 => ['pid' => 44, 'stat' => 'Dl', 'wchan' => 'io_schedule']], ['recvQ' => 100, 'sendQ' => 100], 'uninterruptible I/O state'],
            'missing queue' => [[44], $aliveStates, null, 'queue=unavailable'],
            'open queue' => [[44], $aliveStates, ['recvQ' => 1, 'sendQ' => 100], 'recvQ=1 sendQ=100'],
        ] as $label => $case) {
            $decision = \rtorrentProcessScgiUnresponsiveDecision($case[0], $case[1], $case[2], $path, 3);

            $this->assertSame('extend_grace', $decision['action'], $label);
            $this->assertStringContainsString($case[3], $decision['message'], $label);
            $this->assertFalse(file_exists($path), $label.' must not advance queue wedge count');
        }
    }

    public function testScgiDecisionObservesSaturatedQueueUntilThresholdThenRestarts(): void
    {
        $path = $this->tempDir.'/accept-queue.count';
        $states = [44 => ['pid' => 44, 'stat' => 'Sl', 'wchan' => 'poll_schedule_timeout']];
        $queue = ['recvQ' => 100, 'sendQ' => 100];

        // Freeze both the decision sequence and its persisted counter bytes.
        foreach (['observe_wedge', 'observe_wedge', 'restart'] as $index => $action) {
            $decision = \rtorrentProcessScgiUnresponsiveDecision([44], $states, $queue, $path, 3);
            $this->assertSame($action, $decision['action']);
            $this->assertStringContainsString($index === 2 ? 'consecutive checks' : 'count='.($index + 1).'/3', $decision['message']);
            $this->assertSame((string) ($index + 1), (string) file_get_contents($path));
        }
    }

    public function testScgiDecisionRestartsWhenSocketFileIsGoneButListenerRemains(): void
    {
        $path = $this->tempDir.'/accept-queue.count';
        $states = [44 => ['pid' => 44, 'stat' => 'Sl', 'wchan' => 'poll_schedule_timeout']];

        // File removed while the process holds the bind: only a restart recreates the path (#723).
        $decision = \rtorrentProcessScgiUnresponsiveDecision([44], $states, ['recvQ' => 0, 'sendQ' => 100], $path, 3, false);
        $this->assertSame('restart', $decision['action']);
        $this->assertStringContainsString('socket file is missing', $decision['message']);
        $this->assertFalse(file_exists($path), 'a missing file must not touch the queue wedge counter');
    }

    public function testScgiDecisionKeepsGraceWhenSocketFileIsGoneAndNothingIsBound(): void
    {
        $path = $this->tempDir.'/accept-queue.count';
        $aliveStates = [44 => ['pid' => 44, 'stat' => 'Sl', 'wchan' => 'poll_schedule_timeout']];

        // Never bound (full disk or inodes) or no usable ss output: restarting cannot help and would repeat.
        $decision = \rtorrentProcessScgiUnresponsiveDecision([44], $aliveStates, null, $path, 3, false);
        $this->assertSame('extend_grace', $decision['action']);
        // Uninterruptible I/O and unknown process state still win over a missing file.
        $decision = \rtorrentProcessScgiUnresponsiveDecision([44], [44 => ['pid' => 44, 'stat' => 'Dl', 'wchan' => 'io_schedule']], ['recvQ' => 0, 'sendQ' => 100], $path, 3, false);
        $this->assertSame('extend_grace', $decision['action']);
        $decision = \rtorrentProcessScgiUnresponsiveDecision([44], [], ['recvQ' => 0, 'sendQ' => 100], $path, 3, false);
        $this->assertSame('extend_grace', $decision['action']);
        // A present file with an open queue keeps the old grace behaviour.
        $decision = \rtorrentProcessScgiUnresponsiveDecision([44], $aliveStates, ['recvQ' => 0, 'sendQ' => 100], $path, 3, true);
        $this->assertSame('extend_grace', $decision['action']);
        $this->assertFalse(file_exists($path));
    }

    public function testAliveProcessCallerPassesTheSocketFileObservation(): void
    {
        $source = $this->pmssReadRepoFile('scripts/lib/rtorrent/watchdogScgi.php');
        $this->assertOrderedStrings([
            'function pmssCheckRtorrentHandleAliveProcess(',
            '$acceptQueueWedgeCycles,',
            'rtorrentScgiSocketFileExists($socketPath)',
        ], $source);
    }

    public function testSocketFileProbeSeesTheCurrentFilesystemAndRejectsUnusablePaths(): void
    {
        $path = $this->tempDir.'/rtorrent.socket';
        $this->assertFalse(\rtorrentScgiSocketFileExists($path));
        $this->pmssWriteFile($path, '');
        $this->assertTrue(\rtorrentScgiSocketFileExists($path));
        unlink($path);
        $this->assertFalse(\rtorrentScgiSocketFileExists($path), 'a removal must be seen despite the stat cache');
        $this->assertFalse(\rtorrentScgiSocketFileExists(''));
        $this->assertFalse(\rtorrentScgiSocketFileExists("/x\0y"));
    }
    public function testChangedConfigReportPublishesAndClearsStateFile(): void
    {
        $path = $this->tempDir.'/changedConfigs';

        \pmssCheckRtorrentPublishChangedConfigReport(['fixtur01 -> fixtur02'], $path, false);
        $this->assertSame('fixtur01 -> fixtur02', (string) file_get_contents($path));

        \pmssCheckRtorrentPublishChangedConfigReport([], $path, false);
        $this->assertFalse(file_exists($path));
    }

    public function testChangedConfigReportRejectsUnsafeReportPath(): void
    {
        $path = $this->tempDir.'/nested/../changedConfigs';

        $output = $this->pmssCaptureStdout(static function () use ($path): void {
            \pmssCheckRtorrentPublishChangedConfigReport(['fixtur01 -> fixtur02'], $path, false);
        })[1];

        $this->assertStringContainsString('WARN: unsafe changed config report path:', $output);
        $this->assertFalse(file_exists($this->tempDir.'/changedConfigs'));
    }

    public function testChangedConfigReportWarnsOnIncompleteWrites(): void
    {
        // Reuse the marker-write fixture to inject report failures without live cron paths.
        $script = 'namespace WatchdogReportWriteFixture;'.$this->pmssInlinePhpLimitedWriteShims().$this->pmssInlinePhpFileWriteCompleteShim();
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/rtorrent/watchdog.php', 'WatchdogReportWriteFixture');
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/testing/outputFixture.php', 'WatchdogReportWriteFixture');
        $script .= <<<'PHP'
[$path, $changes, $GLOBALS['limit']] = json_decode(getenv('PMSS_TEST_REPORT_WRITE'), true);
$GLOBALS['requests'] = [];
[$result, $output] = pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssCheckRtorrentPublishChangedConfigReport', [$changes, $path, false]);
echo json_encode([$result, file_get_contents($path),
    strpos($output, 'WARN: failed to write changed config report: '.$path) !== false, $GLOBALS['requests']]);
PHP;
        $path = $this->tempDir.'/changedConfigs';
        foreach ([[''], ['0'], ['fixtur01 -> fixtur02'], ['fixtur01 -> fixtur02', 'fixtur03 -> fixtur04']] as $changes) {
            $payload = implode("\n", $changes);
            foreach ([false, 0, 1, max(0, strlen($payload) - 1), strlen($payload), null] as $limit) {
                $this->pmssWriteFile($path, 'prior report');
                $bytes = $limit === false ? 'prior report' : ($limit === null ? $payload : substr($payload, 0, $limit));
                $complete = $limit !== false && ($limit === null || $limit >= strlen($payload));
                // Retain void return, one unflagged write, original bytes and no retry/cleanup.
                $this->assertSame([null, $bytes, !$complete, [[$path, $payload, 0]]],
                    $this->pmssRunInlinePhpJson($script, [
                        'PMSS_TEST_REPORT_WRITE' => json_encode([$path, $changes, $limit]),
                    ]));
            }
        }
    }
}
