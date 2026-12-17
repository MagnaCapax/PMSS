<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/watchdog.php';

class UserLifecycleWatchdogTest extends TestCase
{
    public function testMalformedProcessPatternsSkipProbeAndResetReferences(): void
    {
        $log = $this->pmssMakeTempFile('watchdog-pgrep-invalid-');
        $binDir = $this->pmssMakeInvocationLogStub('pgrep', $log, 'watchdog-pgrep-invalid-bin-');
        $this->pmssWithPathPrefix($binDir, function (): void {
            foreach (['', "\0", "\0^demo", "^de\0mo", "^demo\0", " \0 "] as $pattern) {
                $rc = 99;
                $output = ['stale'];
                list($pids, $stdout) = $this->pmssCaptureStdout(function () use ($pattern, &$rc, &$output): array {
                    return pmssUserWatchdogProcessPids('fixtur01', $pattern, ['full' => true, 'captureStderr' => true], $rc, $output);
                });
                $this->assertSame([], $pids);
                $this->assertSame(1, $rc);
                $this->assertSame([], $output);
                $this->assertSame('', $stdout);
                $this->assertFalse(pmssUserWatchdogProcessRunning('fixtur01', $pattern));
                $this->assertSame(null, pmssUserWatchdogProcessStartTime('fixtur01', $pattern));
            }
        });
        $this->assertSame('', file_get_contents($log));
    }

    /** Record command bytes without observing or signaling the testing machine's processes. */
    public function testValidProcessPatternsPreserveProbeCommandAndResults(): void
    {
        $script = <<<'PHP'
namespace WatchdogPatternFixture;
function exec($command, &$output, &$rc) {
    $GLOBALS['commands'][] = $command;
    $output = ['0017', '17', '9'];
    $rc = 0;
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/watchdog.php', 'WatchdogPatternFixture', ['watchdogProcess.php']);
        $script .= <<<'PHP'
$results = [];
foreach ([['^demo', []], ["demo's", ['full' => true]], [' demo ', ['exact' => true]],
    ['^demo.*worker$', ['full' => true, 'exact' => true, 'captureStderr' => true]]] as $case) {
    $rc = 99;
    $output = ['stale'];
    $pids = pmssUserWatchdogProcessPids('fixtur01', $case[0], $case[1], $rc, $output);
    $results[] = [$pids, $rc, $output];
}
echo json_encode([$GLOBALS['commands'], $results]);
PHP;
        $this->assertSame([
            ["pgrep -u 'fixtur01' '^demo' 2>/dev/null", "pgrep -u 'fixtur01' -f 'demo'\\''s' 2>/dev/null",
                "pgrep -u 'fixtur01' -x ' demo ' 2>/dev/null", "pgrep -u 'fixtur01' -f -x '^demo.*worker$' 2>&1"],
            array_fill(0, 4, [[17, 9], 0, ['0017', '17', '9']]),
        ], $this->pmssRunInlinePhpJson($script));
    }

    public function testRegenerationTimeoutRecordsLighttpdBackoff(): void
    {
        $runtime = $this->pmssMakeTempDir('pmss-lighttpd-regen-');
        $this->pmssWithEnv(['PMSS_RUNTIME_DIR' => $runtime, 'PMSS_WATCHDOG_TIMEOUT_TEST_SECONDS' => '1'], function (): void {
            $start = microtime(true);
            $result = pmssUserWatchdogCommandRun('sleep 30', 60, 'fixtur01', 'lighttpd');
            $this->assertTrue($result['timed_out']);
            $this->assertTrue(microtime(true) - $start < 20, 'the 30 s command was cut at its 1 s deadline');
            $this->assertTrue(pmssUserWatchdogBackoffActive('fixtur01', 'lighttpd'));
        });
    }

    public function testBackoffSkipsCommandCallable(): void
    {
        $runtime = $this->pmssMakeTempDir('pmss-watchdog-callable-');
        $this->pmssWithEnv(['PMSS_RUNTIME_DIR' => $runtime], function (): void {
            pmssUserWatchdogBackoffRecord('fixtur01', 'demo');
            $called = false;
            $spec = pmssUserWatchdogServiceSpec('demo', static function () use (&$called): string {
                $called = true;
                return 'true';
            }, 'start requested');
            pmssUserWatchdogEnsureServices('fixtur01', [$spec], ['demo' => false]);
            $this->assertFalse($called);
        });
    }

    public function testTimedOutAccountBacksOffWhileNextAccountStarts(): void
    {
        $runtime = $this->pmssMakeTempDir('pmss-watchdog-backoff-');
        $started = $runtime.'/fixtur02-started';
        $this->pmssWithEnv([
            'PMSS_RUNTIME_DIR' => $runtime,
            'PMSS_WATCHDOG_TIMEOUT_TEST_SECONDS' => '1',
        ], function () use ($runtime, $started): void {
            $start = microtime(true);
            $this->pmssCaptureStdout(function () use ($started): void {
                pmssUserWatchdogEnsureServices('fixtur01', [
                    pmssUserWatchdogServiceSpec('demo', 'sleep 30', 'start requested'),
                ], ['demo' => false]);
                pmssUserWatchdogEnsureServices('fixtur02', [
                    pmssUserWatchdogServiceSpec('demo', 'touch '.escapeshellarg($started), 'start requested'),
                ], ['demo' => false]);
            });
            $this->assertTrue(file_exists($started));
            $this->assertTrue(microtime(true) - $start < 20, 'the 30 s command was cut at its 1 s deadline');
            $this->assertTrue(pmssUserWatchdogBackoffActive('fixtur01', 'demo'));

            $marker = $runtime.'/fixtur01-ran';
            $this->pmssCaptureStdout(function () use ($marker): void {
                pmssUserWatchdogEnsureServices('fixtur01', [
                    pmssUserWatchdogServiceSpec('demo', 'touch '.escapeshellarg($marker), 'start requested'),
                ], ['demo' => false]);
            });
            $this->assertFalse(file_exists($marker));
            $this->assertFalse(pmssUserWatchdogBackoffActive('fixtur01', 'demo', time() + 901));
            $this->pmssWriteFile(pmssUserWatchdogBackoffPath('fixtur01', 'demo'), (string) (time() - 901));
            $this->pmssCaptureStdout(function () use ($marker): void {
                pmssUserWatchdogEnsureServices('fixtur01', [
                    pmssUserWatchdogServiceSpec('demo', 'touch '.escapeshellarg($marker), 'start requested'),
                ], ['demo' => false]);
            });
            $this->assertTrue(file_exists($marker));
        });
    }

    public function testClosedOutputPipesStillRespectDeadlineAndKillGroup(): void
    {
        $runtime = $this->pmssMakeTempDir('pmss-watchdog-closed-pipes-');
        $pidFile = $runtime.'/grandchild.pid';
        $command = 'exec /bin/sh -c '.escapeshellarg('exec 1>&- 2>&-; sleep 30 & echo $! > '.escapeshellarg($pidFile).'; wait');
        $start = microtime(true);
        $result = null;
        $this->pmssWithEnv(['PMSS_RUNTIME_DIR' => $runtime], function () use ($command, &$result): void {
            $result = pmssUserWatchdogCommandRun($command, 1, 'fixtur01', 'demo');
        });
        $this->assertTrue($result['timed_out']);
        $this->assertTrue(microtime(true) - $start < 20, 'the 30 s command was cut at its 1 s deadline');
        $this->assertTrue(file_exists($pidFile));
        $pid = (int) trim((string) file_get_contents($pidFile));
        $this->assertTrue(is_file('/bin/ps') || is_file('/usr/bin/ps'), 'ps is required to read the process state');
        // The group kill comes at the deadline; wait (bounded) for the grandchild to be gone.
        for ($try = 0; $try < 100; $try++) {
            $state = trim((string) @shell_exec('ps -o stat= -p '.(int) $pid));
            if ($state === '' || $state[0] === 'Z') break;
            usleep(50000);
        }
        $this->assertTrue($state === '' || $state[0] === 'Z');
    }

    public function testManagedConfigAppliesOnlyWhenServiceIsStopped(): void
    {
        $calledFor = [];

        $applied = pmssUserWatchdogApplyManagedConfigWhenStopped(
            'fixtur01',
            false,
            static function (string $username) use (&$calledFor): bool {
                $calledFor[] = $username;
                return true;
            }
        );

        $this->assertTrue($applied);
        $this->assertEquals(['fixtur01'], $calledFor);
    }

    public function testManagedConfigSkipsRunningMissingAndInvalidTargets(): void
    {
        $called = false;
        $applier = static function () use (&$called): bool {
            $called = true;
            return true;
        };

        $this->assertFalse(pmssUserWatchdogApplyManagedConfigWhenStopped('fixtur01', true, $applier));
        $this->assertFalse(pmssUserWatchdogApplyManagedConfigWhenStopped('fixtur01', false, 'pmssMissingConfigApplierForTest'));
        $this->assertFalse(pmssUserWatchdogApplyManagedConfigWhenStopped('bad-user', false, $applier));
        $this->assertFalse($called);
    }

    public function testRestartProcessesIfSkipsCallbackWhenServiceIsStopped(): void
    {
        $called = false;

        $running = pmssUserWatchdogRestartProcessesIf(
            'fixtur01',
            false,
            ['demo'],
            static function () use (&$called): bool {
                $called = true;
                return true;
            },
            'demo restart requested'
        );

        $this->assertFalse($called);
        $this->assertFalse($running);
    }

    public function testRestartProcessesIfUsesCustomTerminatorWhenRestartNeeded(): void
    {
        $terminated = false;

        $running = pmssUserWatchdogRestartProcessesIf(
            'fixtur01',
            true,
            ['demo'],
            self::pmssMakeCallbacks(['restartNeeded' => true])['restartNeeded'],
            'demo restart requested',
            15,
            static function () use (&$terminated): void {
                $terminated = true;
            }
        );

        $this->assertTrue($terminated);
        $this->assertFalse($running);
    }

    public function testRestartProcessesIfRefusesInvalidUsernameBeforeTerminator(): void
    {
        $terminated = false;

        $running = pmssUserWatchdogRestartProcessesIf(
            'bad-user',
            true,
            ['demo'],
            self::pmssMakeCallbacks(['restartNeeded' => true])['restartNeeded'],
            'demo restart requested',
            15,
            static function () use (&$terminated): void {
                $terminated = true;
            }
        );

        $this->assertFalse($terminated);
        $this->assertTrue($running);
    }

    public function testRestartProcessesIfLeavesRunningStateWhenRestartNotNeeded(): void
    {
        $running = pmssUserWatchdogRestartProcessesIf(
            'fixtur01',
            true,
            ['demo'],
            self::pmssMakeCallbacks(['restartNeeded' => false])['restartNeeded'],
            'demo restart requested'
        );

        $this->assertTrue($running);
    }

    public function testEnsureServicesStartsStoppedServiceFromProvidedState(): void
    {
        $marker = $this->pmssMakeTempFile('watchdog-start-');
        @unlink($marker);

        list($states, $output) = $this->pmssCaptureStdout(function () use ($marker): array {
            return pmssUserWatchdogEnsureServices('fixtur01', [
                pmssUserWatchdogServiceSpec('demo', 'touch '.escapeshellarg($marker), 'demo start requested', 'Demo'),
            ], ['demo' => false]);
        });

        $this->assertTrue(file_exists($marker));
        $this->assertEquals(['demo' => false], $states);
        $this->assertTrue(strpos($output, 'Start Demo for user: fixtur01') !== false);
    }

    public function testEnsureServicesSkipsStartForRunningServiceFromProvidedState(): void
    {
        $marker = $this->pmssMakeTempFile('watchdog-skip-');
        @unlink($marker);

        list($states,) = $this->pmssCaptureStdout(function () use ($marker): array {
            return pmssUserWatchdogEnsureServices('fixtur01', [
                pmssUserWatchdogServiceSpec('demo', 'touch '.escapeshellarg($marker), 'demo start requested', 'Demo'),
            ], ['demo' => true]);
        });

        $this->assertFalse(file_exists($marker));
        $this->assertEquals(['demo' => true], $states);
    }

    public function testEnsureServicesEvaluatesCommandCallbacks(): void
    {
        $marker = $this->pmssMakeTempFile('watchdog-callback-');
        @unlink($marker);

        $this->pmssCaptureStdout(function () use ($marker): void {
            pmssUserWatchdogEnsureServices('fixtur01', [
                pmssUserWatchdogServiceSpec('demo', static function () use ($marker): string {
                    return 'touch '.escapeshellarg($marker);
                }, 'demo start requested', 'Demo'),
            ], ['demo' => false]);
        });

        $this->assertTrue(file_exists($marker));
    }

    public function testWatchdogServiceLaunchClosesExportedLockDescriptors(): void
    {
        $lockPath = $this->pmssMakeTempDir('watchdog-lock-').'/watchdog.lock';
        $marker = $this->pmssMakeTempFile('watchdog-lock-child-');
        @unlink($marker);
        $previous = $this->pmssCaptureEnv([PMSS_UPDATE_LOCK_FDS_ENV]);
        $handle = false;

        try {
            $handle = pmssUserWatchdogLockAcquire($lockPath);
            $this->assertTrue(is_resource($handle));
            $fds = pmssLockHandleFdList($handle);
            $this->assertTrue($fds !== []);
            $closedChecks = array_map(static function (int $fd): string {
                return '[ ! -e '.escapeshellarg('/proc/self/fd/'.$fd).' ]';
            }, $fds);

            list($states,) = $this->pmssCaptureStdout(function () use ($closedChecks, $marker): array {
                return pmssUserWatchdogEnsureServices('fixtur01', [
                    pmssUserWatchdogServiceSpec('demo', implode(' && ', $closedChecks).' && touch '.escapeshellarg($marker), 'demo start requested'),
                ], ['demo' => false]);
            });

            $this->assertTrue(file_exists($marker));
            $this->assertEquals(['demo' => false], $states);
            $this->assertFalse(pmssLockFileAcquire($lockPath, true));
        } finally {
            pmssLockHandleRelease($handle);
            $this->pmssRestoreEnvMap($previous);
        }
    }

    /** A background daemon must outlive the watchdog without retaining its pipes or lock. */
    public function testServiceDaemonStdioAllowsWatchdogExitAndLockRelease(): void
    {
        $root = $this->pmssMakeTempDir('watchdog-daemon-', 0700);
        $daemon = '$root = '.var_export($root, true).';'.<<<'PHP'
file_put_contents($root.'/ready', json_encode([
    readlink('/proc/self/fd/0'), readlink('/proc/self/fd/1'), readlink('/proc/self/fd/2'),
]));
$deadline = microtime(true) + 20;
while (!file_exists($root.'/stop') && microtime(true) < $deadline) usleep(10000);
touch($root.'/done');
PHP;
        // Exercise a compound command: the redirect must cover both early output and the daemon.
        $command = 'printf launch-output; printf launch-error >&2; '.$this->pmssBuildInlinePhpCommand($daemon).' &';
        $script = 'namespace WatchdogDaemonFixture; function pmssUserLog($user, $message): void {}';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/watchdog.php', 'WatchdogDaemonFixture');
        $script .= 'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';';
        $script .= '$root = '.var_export($root, true).'; $command = '.var_export($command, true).';';
        $script .= <<<'PHP'
$lock = pmssUserWatchdogLockAcquire($root.'/watchdog.lock');
[$states, $output] = \pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssUserWatchdogEnsureServices', ['fixtur01', [
    pmssUserWatchdogServiceSpec('demo', $command, 'start requested'),
], ['demo' => false]]);
echo json_encode([is_resource($lock), $states, $output, pmssUserWatchdogBackoffActive('fixtur01', 'demo')]);
// Deliberately retain the lock until this PHP process exits.
PHP;
        $handle = false;
        try {
            $result = $this->pmssRunInlinePhpJson($script, [
                'PMSS_TEST_MODE' => '1', 'PMSS_RUNTIME_DIR' => $root,
                'PMSS_WATCHDOG_TIMEOUT_TEST_SECONDS' => '2',
                'PMSS_TIMEOUT_FIRE_LOG' => $root.'/timeout.jsonl',
                'PMSS_JSON_LOG' => $root.'/events.jsonl',
            ]);
            $this->assertSame([true, ['demo' => false], "Start demo for user: fixtur01\n", false], $result);
            $deadline = microtime(true) + 15;
            while (!is_file($root.'/ready') && microtime(true) < $deadline) usleep(10000);
            $this->assertTrue(is_file($root.'/ready'));
            $this->assertSame(['/dev/null', '/dev/null', '/dev/null'], json_decode(file_get_contents($root.'/ready'), true));
            $this->assertFalse(is_file($root.'/done'));
            $handle = pmssLockFileAcquire($root.'/watchdog.lock', true);
            $this->assertTrue(is_resource($handle));
        } finally {
            pmssLockHandleRelease($handle);
            // Stop only this fixture through its own marker, with a hard lifetime as a backstop.
            touch($root.'/stop');
            $deadline = microtime(true) + 15;
            while (!is_file($root.'/done') && microtime(true) < $deadline) usleep(10000);
        }
    }

    public function testWatchdogLockFailurePreservesExportedDescriptorList(): void
    {
        $this->pmssWithEnv([PMSS_UPDATE_LOCK_FDS_ENV => '7,9'], function (): void {
            $this->assertFalse(pmssUserWatchdogLockAcquire("/tmp/watchdog-lock\0invalid"));
            $this->assertSame('7,9', getenv(PMSS_UPDATE_LOCK_FDS_ENV));
        });
    }

    public function testEnsureServicesRefusesInvalidUsernameBeforeCommand(): void
    {
        $marker = $this->pmssMakeTempFile('watchdog-invalid-');
        @unlink($marker);

        list($states,) = $this->pmssCaptureStdout(function () use ($marker): array {
            return pmssUserWatchdogEnsureServices('bad-user', [
                pmssUserWatchdogServiceSpec('demo', 'touch '.escapeshellarg($marker), 'demo start requested', 'Demo'),
            ], ['demo' => false]);
        });

        $this->assertFalse(file_exists($marker));
        $this->assertEquals(['demo' => false], $states);
    }

    public function testTerminateProcessesSeparatesKillallOptionsFromProcessNames(): void
    {
        $log = $this->pmssWriteFile($this->pmssMakeTempFile('watchdog-killall-'), '');
        $binDir = $this->pmssMakeInvocationLogStub('killall', $log, 'watchdog-killall-bin-');

        $this->pmssWithPathPrefix($binDir, function (): void {
            pmssUserWatchdogTerminateProcesses('fixtur01', ['demo', '-TERM', 'php-cgi', "bad\nname"], 15);
        });

        $lines = file($log, FILE_IGNORE_NEW_LINES);
        $this->assertEquals(['-15 -u fixtur01 -- demo', '-15 -u fixtur01 -- php-cgi'], $lines);
    }

    public function testTerminateProcessesWorksAfterIsolatedWatchdogLoad(): void
    {
        $log = $this->pmssWriteFile($this->pmssMakeTempFile('watchdog-isolated-killall-'), '');
        $binDir = $this->pmssMakeInvocationLogStub('killall', $log, 'watchdog-isolated-killall-bin-');
        $watchdog = var_export(dirname(__DIR__, 2).'/user/watchdog.php', true);

        $script = "require_once {$watchdog}; ".
            "pmssUserWatchdogTerminateProcesses('fixtur01', ['php-cgi'], 15); ".
            "echo json_encode(['ok'=>true]);";

        $this->assertSame(
            ['ok' => true],
            $this->pmssRunInlinePhpJson($script, $this->pmssPathPrefixedEnvironment($binDir), '2>&1')
        );
        $this->assertEquals(['-15 -u fixtur01 -- php-cgi'], file($log, FILE_IGNORE_NEW_LINES));
    }

    public function testRunServiceStartsOnlyEnabledStoppedUsers(): void
    {
        $homeRoot = $this->pmssMakeTempDir('watchdog-run-service-');
        foreach (['fixtur01', 'fixtur02', 'fixtur03'] as $user) {
            $this->pmssEnsureUserWebHome($homeRoot, $user);
        }
        touch($homeRoot.'/fixtur01/.demoEnable');
        touch($homeRoot.'/fixtur03/.demoEnable');

        $listUsers = $this->pmssMakeTempDir('watchdog-list-users-').'/listUsers.php';
        $this->pmssWriteExecutablePhpFile($listUsers, "echo \"fixtur01\\nfixtur02\\nfixtur03\\n\";");

        $marker = $this->pmssMakeTempFile('watchdog-run-service-started-');
        @unlink($marker);

        list(, $output) = $this->pmssCaptureStdout(function () use ($homeRoot, $listUsers, $marker): void {
            pmssUserWatchdogRunService(
                '',
                'demoEnable',
                ['demo'],
                'demo stopped due to suspension',
                [
                    pmssUserWatchdogServiceSpec('demo', static function (string $username) use ($marker): string {
                        return 'echo '.escapeshellarg($username).' >> '.escapeshellarg($marker);
                    }, 'demo start requested', 'Demo'),
                ],
                static function (string $username): array {
                    return ['demo' => $username === 'fixtur03'];
                },
                null,
                $homeRoot,
                $listUsers
            );
        });

        $this->assertEquals("fixtur01\n", (string) file_get_contents($marker));
        $this->assertStringContainsAndOmitsStrings(['Start Demo for user: fixtur01'],
            ['Start Demo for user: fixtur02', 'Start Demo for user: fixtur03'], $output);
    }

    public function testRunServiceStopsWhenListUsersCommandFails(): void
    {
        $homeRoot = $this->pmssMakeTempDir('watchdog-run-service-fail-');
        $this->pmssEnsureUserWebHome($homeRoot, 'fixtur01');
        touch($homeRoot.'/fixtur01/.demoEnable');

        $listUsers = $this->pmssMakeTempDir('watchdog-list-users-fail-').'/listUsers.php';
        $this->pmssWriteExecutablePhpFile($listUsers, "echo \"fixtur01\\n\"; exit(1);");

        $marker = $this->pmssMakeTempFile('watchdog-run-service-blocked-');
        @unlink($marker);

        list(, $output) = $this->pmssCaptureStdout(function () use ($homeRoot, $listUsers, $marker): void {
            pmssUserWatchdogRunService(
                '',
                'demoEnable',
                ['demo'],
                'demo stopped due to suspension',
                [
                    pmssUserWatchdogServiceSpec('demo', 'touch '.escapeshellarg($marker), 'demo start requested', 'Demo'),
                ],
                self::pmssMakeCallbacks(['stateReader' => ['demo' => false]])['stateReader'],
                null,
                $homeRoot,
                $listUsers
            );
        });

        $this->assertFalse(file_exists($marker));
        $this->assertEquals('', $output);
    }

    public function testRunServiceReportsMissingMarkersOnlyWhenRequested(): void
    {
        $homeRoot = $this->pmssMakeTempDir('watchdog-missing-marker-');
        $this->pmssEnsureUserWebHome($homeRoot, 'fixtur01');
        $listUsers = $this->pmssMakeTempDir('watchdog-missing-list-').'/listUsers.php';
        $this->pmssWriteExecutablePhpFile($listUsers, "echo \"fixtur01\\n\";");

        list(, $quiet) = $this->pmssCaptureStdout(function () use ($homeRoot, $listUsers): void {
            pmssUserWatchdogRunService('', 'demoEnable', [], '', [], null, null, $homeRoot, $listUsers);
        });
        list(, $reported) = $this->pmssCaptureStdout(function () use ($homeRoot, $listUsers): void {
            pmssUserWatchdogRunService('Demo', 'demoEnable', [], '', [], null, null, $homeRoot, $listUsers, true);
        });

        $this->assertSame('', $quiet);
        $this->assertStringContainsString("Demo: missing enable markers: 1\n", $reported);
    }

    public function testLocalPortReadAcceptsTrimmedNumericPort(): void
    {
        $path = $this->pmssWriteFile($this->pmssMakeTempFile('watchdog-port-'), "1500\n");

        $this->assertSame(1500, pmssReadRegularFileNetworkPort($path));
    }

    public function testLocalPortReadRejectsUnsafeInputs(): void
    {
        $missing = $this->pmssMakeTempPath('watchdog-port-missing-');
        $path = $this->pmssWriteFile($this->pmssMakeTempFile('watchdog-port-bad-'), '1500; touch /tmp/bad');
        $outOfRange = $this->pmssWriteFile($this->pmssMakeTempFile('watchdog-port-high-'), '65536');
        $target = $this->pmssWriteFile($this->pmssMakeTempFile('watchdog-port-target-'), '1500');
        $link = $this->pmssMakeTempPath('watchdog-port-link-');
        symlink($target, $link);

        foreach ([$missing, $path, $outOfRange, $link] as $candidate) {
            $this->assertSame(null, pmssReadRegularFileNetworkPort($candidate));
        }
    }

    public function testPortParsingRejectsNulBeforeNormalization(): void
    {
        $path = $this->pmssMakeTempFile('watchdog-port-nul-');
        foreach (["\0".'1500', "1500\0", "15\0".'00', " \0"."1500\n", "1500\0\r\n", "\0"] as $raw) {
            $this->pmssWriteFile($path, $raw);
            $this->assertSame(null, pmssNetworkPortParseDigits($raw));
            $this->assertSame(null, pmssReadRegularFileNetworkPort($path));
        }
    }

    public function testPortParsingPreservesValidInputsAndBounds(): void
    {
        $path = $this->pmssMakeTempFile('watchdog-port-valid-');
        foreach ([1, 65535, '001500', " \t1500\r\n", "\v1500\v"] as $raw) {
            $this->pmssWriteFile($path, (string) $raw);
            $this->assertSame((int) trim((string) $raw), pmssNetworkPortParseDigits($raw));
            $this->assertSame((int) trim((string) $raw), pmssReadRegularFileNetworkPort($path));
        }
        foreach ([[1500, 1500, 1500], [1500, 1501, 65535], [1500, 1, 1499], [1500, 0, 65535], [1500, 1, 65536], [1500, 2000, 1000]] as $case) {
            list($raw, $min, $max) = $case;
            $this->pmssWriteFile($path, (string) $raw);
            $expected = $min === 1500 && $max === 1500 ? 1500 : null;
            $this->assertSame($expected, pmssNetworkPortParseDigits($raw, $min, $max));
            $this->assertSame($expected, pmssReadRegularFileNetworkPort($path, $min, $max));
        }
    }

    public function testPortParsingPreservesInvalidInputRejection(): void
    {
        foreach ([null, false, true, [], new \stdClass(), 1500.0, '', ' ', '0', '-1', '+1500', '1.5', '15 00', '65536', str_repeat('9', 40)] as $raw) {
            $this->assertSame(null, pmssNetworkPortParseDigits($raw));
        }
    }

    /** The kernel start time wins over a /proc/<pid> inode time that was created later (Refs #1241). */
    public function testProcStartTimeReadsKernelStartNotInodeTime(): void
    {
        $proc = $this->pmssMakeTempDir('watchdog-proc-');
        // A command name with spaces and a ')' must not shift the fields; 12345 ticks = 123 s after boot.
        $tail = 'S 1 1403 1403 0 -1 4194560 100 0 0 0 1 1 0 0 20 0 1 0 12345 1000 50';
        $this->pmssWriteFiles($proc, [
            'stat' => "cpu  1 2 3\nbtime 1794000000\nprocesses 9\n", '1403/stat' => "1403 (light tpd) x) {$tail} 0\n",
        ], 0777);
        touch($proc.'/1403', 1794128578);
        $this->assertSame(1794000123.0, pmssUserWatchdogProcStartTime($proc, '1403'));

        // Unparseable stat keeps the old inode-time reading; a missing process or a non-numeric pid is unknown.
        $this->pmssWriteFile($proc.'/77/stat', 'garbage', 0777);
        touch($proc.'/77', 1794000500);
        $this->assertSame(1794000500.0, pmssUserWatchdogProcStartTime($proc, '77'));
        $this->assertSame(null, pmssUserWatchdogProcStartTime($proc, '999'));
        $this->assertSame(null, pmssUserWatchdogProcStartTime($proc, '../1403'));
    }
}
