<?php
/**
 * Tests for rTorrent process management helpers.
 *
 * @author    Aleksi Ursin <123067457+MagnaCapax@users.noreply.github.com>
 * @copyright 2010-2025 Magna Capax Finland Oy
 */

namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

require_once dirname(__DIR__, 2).'/rtorrent/process.php';

class RtorrentProcessTest extends TestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-rtorrent-process-']; }

    private function sessionResetTestUser(): string
    {
        $user = $this->pmssCurrentOwner();
        if ($user === '') throw new SkipTest('POSIX account lookup unavailable');
        return $user;
    }

    /**
     * Test stale state: first detection records timestamp.
     */
    public function testStaleStateRecordsFirstSeen(): void
    {
        $result = $this->staleStateFixture();

        $this->assertEquals('record', $result['action']);
        $this->assertEquals(0, $result['age']);
        $this->assertTrue(file_exists($this->tempDir.'/test-state.ts'), 'State file should be created');
    }

    /**
     * Test stale state: within grace period returns wait.
     */
    public function testStaleStateWaitsWithinGrace(): void
    {
        $result = $this->staleStateFixture((string)(time() - 30));

        $this->assertEquals('wait', $result['action']);
        $this->assertTrue($result['age'] >= 29 && $result['age'] <= 32);
    }

    /**
     * Test stale state: exceeding grace period returns stale.
     */
    public function testStaleStateExceedsGrace(): void
    {
        $result = $this->staleStateFixture((string)(time() - 120));

        $this->assertEquals('stale', $result['action']);
        $this->assertTrue($result['age'] >= 119 && $result['age'] <= 122);
    }

    /**
     * Test clear stale state removes file.
     */
    public function testClearStaleStateRemovesFile(): void
    {
        $this->assertStaleStateClears((string)time());
    }

    /**
     * Test clear stale state handles missing file gracefully.
     */
    public function testClearStaleStateMissingFileNoError(): void
    {
        $this->assertStaleStateClears();
    }

    public function testStaleStateMalformedValuesRecordFirstSeen(): void
    {
        foreach (['invalid', '', '0'] as $value) {
            $result = $this->staleStateFixture($value);

            $this->assertEquals('record', $result['action'], 'Invalid timestamp should reset: '.var_export($value, true));
        }
    }

    /** Seed only supplied timestamps; each scenario keeps its own result assertions. */
    private function staleStateFixture(?string $value = null): array
    {
        $stateFile = $this->tempDir.'/test-state.ts';
        if ($value !== null) $this->pmssWriteFile($stateFile, $value);
        return rtorrentProcessCheckStaleState($stateFile, 60);
    }

    /** Both present and absent markers must be absent after a successful clear. */
    private function assertStaleStateClears(?string $value = null): void
    {
        $stateFile = $this->tempDir.'/test-state.ts';
        if ($value !== null) {
            $this->pmssWriteFile($stateFile, $value);
            $this->assertTrue(file_exists($stateFile));
        }
        rtorrentProcessClearStaleState($stateFile);
        $this->assertTrue(!file_exists($stateFile), 'State file should be removed');
    }

    public function testFailureCountStateTransitions(): void
    {
        foreach ([
            'first attempt' => [null, 4, 'record', 1],
            'before threshold' => ['2', 4, 'wait', 3],
            'at threshold' => ['3', 4, 'stale', 4],
            'zero threshold' => [null, 0, 'stale', 1],
        ] as $label => $case) {
            list($initial, $threshold, $action, $count) = $case;
            $stateFile = $this->tempDir.'/test-failure-'.md5($label).'.count';
            if ($initial !== null) {
                $this->pmssWriteFile($stateFile, $initial);
            }

            $result = rtorrentProcessCheckFailureCountState($stateFile, $threshold);

            $this->assertEquals($action, $result['action'], $label);
            $this->assertEquals($count, $result['count'], $label);
            $this->assertEquals((string) $count, trim((string) file_get_contents($stateFile)), $label);
        }
    }

    public function testFailureCountStateInvalidContentsResetCount(): void
    {
        foreach (['invalid', '-3'] as $value) {
            $stateFile = $this->tempDir.'/test-failure-'.md5($value).'.count';
            $this->pmssWriteFile($stateFile, $value);

            $result = rtorrentProcessCheckFailureCountState($stateFile, 4);

            $this->assertEquals('record', $result['action']);
            $this->assertEquals(1, $result['count']);
        }
    }

    public function testFailureCountStateCapsRepresentableCounter(): void
    {
        $stateFile = $this->tempDir.'/max-failure.count';
        $this->pmssWriteFile($stateFile, (string) PHP_INT_MAX);

        $this->assertSame(['action' => 'stale', 'count' => PHP_INT_MAX],
            rtorrentProcessCheckFailureCountState($stateFile, 4));
        $this->assertSame((string) PHP_INT_MAX, file_get_contents($stateFile));
    }

    public function testStateFilePathSafetyAcceptsNormalTempFile(): void
    {
        $this->assertTrue(rtorrentProcessStateFilePathIsSafe($this->tempDir.'/state.ts'));
    }

    public function testStateFilePathSafetyRejectsRelativeAndTraversalPaths(): void
    {
        $this->assertFalse(rtorrentProcessStateFilePathIsSafe('state.ts'));
        $this->assertFalse(rtorrentProcessStateFilePathIsSafe($this->tempDir.'/../state.ts'));
        $this->assertFalse(rtorrentProcessStateFilePathIsSafe($this->tempDir."/state\0.ts"));
    }

    public function testStaleStateRefusesSymlinkParentWithoutWriting(): void
    {
        [$targetDir, $linkDir] = $this->pmssCreateSymlinkedDirectoryOrSkip(
            $this->tempDir.'/target', $this->tempDir.'/link');

        $result = rtorrentProcessCheckStaleState($linkDir.'/state.ts', 60);

        $this->assertEquals('record', $result['action']);
        $this->assertFalse(file_exists($targetDir.'/state.ts'), 'State marker must not be written through symlink parent');
    }

    public function testFailureCountStateRefusesDirectoryTarget(): void
    {
        $stateFile = $this->pmssEnsureDir($this->tempDir.'/state.count');

        $result = rtorrentProcessCheckFailureCountState($stateFile, 4);

        $this->assertSame(['action' => 'wait', 'count' => 0], $result);
        $this->assertTrue(is_dir($stateFile), 'Directory target should remain untouched');
    }

    public function testFailureCountStateRequiresCompleteWrite(): void
    {
        $stateFile = $this->tempDir.'/failed-write.count';
        $script = <<<'PHP'
namespace WatchdogCountWriteFixture;
function pmssFileWriteComplete($path, $data, $flags = 0) {
    $GLOBALS['writes'][] = [$data, $flags];
    return false;
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/rtorrent/watchdogState.php', 'WatchdogCountWriteFixture');
        $script .= '$stateFile = '.var_export($stateFile, true).';'.<<<'PHP'
$GLOBALS['writes'] = [];
$result = rtorrentProcessCheckFailureCountState($stateFile, 1);
echo json_encode([$result, $GLOBALS['writes']]);
PHP;
        $this->assertSame([['action' => 'wait', 'count' => 0], [['1', LOCK_EX]]],
            $this->pmssRunInlinePhpJson($script));
        $this->assertFalse(file_exists($stateFile));
    }

    public function testClearStaleStateRefusesSymlinkLeaf(): void
    {
        [$target, $link] = $this->pmssCreateSymlinkedFileOrSkip(
            $this->tempDir.'/target-state.ts', $this->tempDir.'/linked-state.ts', '123');

        rtorrentProcessClearStaleState($link);

        $this->assertTrue(is_link($link), 'Symlink marker should remain untouched');
        $this->assertTrue(is_file($target), 'Symlink target should remain untouched');
    }

    /**
     * Test executor PIDs returns empty for nonexistent user.
     */
    public function testExecutorPidsNonexistentUser(): void
    {
        $result = rtorrentProcessExecutorPids('nonexistent_user_12345');
        $this->assertEquals(['php' => [], 'screen' => [], 'all' => []], $result);
    }

    public function testProcessLookupsExposeCommandDetailsByReference(): void
    {
        $rc = null;
        $output = null;

        $this->assertEquals([], pmssUserWatchdogProcessPids('nonexistent_user_12345', '^rtorrent', [], $rc, $output));
        $this->assertTrue(is_int($rc), 'Expected integer exit code reference');
        $this->assertTrue(is_array($output), 'Expected raw output reference array');

        $result = rtorrentProcessExecutorPids('nonexistent_user_12345', $rc, $output);
        $this->assertEquals(['php' => [], 'screen' => [], 'all' => []], $result);
        $this->assertTrue(is_int($rc), 'Expected integer exit code reference');
        $this->assertTrue(is_array($output), 'Expected raw output reference array');
    }

    public function testWatchdogPidsRejectZeroAndOverflowWithoutChangingProbeOutput(): void
    {
        $lines = ['0', '000', '0017', '17', (string) PHP_INT_MAX, '000'.PHP_INT_MAX, PHP_INT_MAX.'0', '000'.PHP_INT_MAX.'0', 'invalid', '-1', '+1', '1.0', '1e3', ' 9 '];
        $binDir = $this->pmssMakeLineOutputStub('pgrep', $lines, 'watchdog-pids-');

        $this->pmssWithPathPrefix($binDir, function () use ($lines): void {
            $rc = null;
            $output = null;
            $this->assertSame([17, PHP_INT_MAX, 9], pmssUserWatchdogProcessPids('fixtur01', '^rtorrent', [], $rc, $output));
            $this->assertSame(0, $rc);
            $this->assertSame(array_map('rtrim', $lines), $output);
        });
    }

    public function testPidParserPreservesPositiveIntegersAndDecimalStrings(): void
    {
        foreach ([1, 17, '17', '0017', " \t17\r\n", PHP_INT_MAX, '000'.PHP_INT_MAX] as $pid) {
            $this->assertSame((int) $pid, rtorrentProcessPidParse($pid));
        }
    }

    public function testPidParserRejectsMalformedAndUnrepresentableValues(): void
    {
        foreach ([null, false, true, [], [17], new \stdClass(), 17.0, INF, NAN,
            '', ' ', 0, '000', -1, '-17', '+17', '17suffix', '1e2', '17.0',
            "\017", "17\0", "1\07", (string) PHP_INT_MAX.'0', '000'.PHP_INT_MAX.'0'] as $pid) {
            $this->assertSame(null, rtorrentProcessPidParse($pid));
        }
    }

    public function testPidNormalizationRetainsOrderAndUniqueness(): void
    {
        $this->assertSame([17, 9, PHP_INT_MAX], rtorrentProcessNormalizePids([
            '0017', 9, '17', " 9\n", true, '9suffix', (string) PHP_INT_MAX.'0', PHP_INT_MAX,
        ]));
        foreach ([null, false, 17, '17', new \stdClass()] as $pids) {
            $this->assertSame([], rtorrentProcessNormalizePids($pids));
        }
    }

    public function testProcessStateParserRejectsOverflowAndKeepsValidBoundaries(): void
    {
        foreach (['0', '000', (string) PHP_INT_MAX.'0', '000'.PHP_INT_MAX.'0', '-17', '17x'] as $pid) {
            $this->assertSame(null, rtorrentProcessStateFromPsLine($pid.' Sl+ futex_wait_queue'));
        }
        foreach (['0017' => 17, (string) PHP_INT_MAX => PHP_INT_MAX] as $raw => $pid) {
            $this->assertSame(['pid' => $pid, 'stat' => 'Sl+', 'wchan' => ''],
                rtorrentProcessStateFromPsLine($raw.' Sl+'));
        }
    }

    public function testExecutorPidsSkipOverflowAndPreserveProbeDetails(): void
    {
        $lines = ['0 php .rtorrentExecute.php', PHP_INT_MAX.'0 php .rtorrentExecute.php',
            '0017 php .rtorrentExecute.php', '9 screen .rtorrentExecute.php',
            PHP_INT_MAX.' screen .rtorrentExecute.php'];
        $binDir = $this->pmssMakeLineOutputStub('ps', $lines, 'executor-pids-');
        $this->pmssWithPathPrefix($binDir, function () use ($lines): void {
            $rc = null;
            $output = null;
            $this->assertSame(['php' => [17], 'screen' => [9, PHP_INT_MAX], 'all' => [17, 9, PHP_INT_MAX]],
                rtorrentProcessExecutorPids('fixtur01', $rc, $output));
            $this->assertSame(0, $rc);
            $this->assertSame($lines, $output);
        });
    }

    public function testSignalBoundariesRejectMalformedPidsWithoutRealSignals(): void
    {
        $script = <<<'PHP'
namespace RtorrentSignalFixture;
function function_exists($name) { return $name === 'posix_kill' && $GLOBALS['posix']; }
function posix_kill($pid, $signal) { $GLOBALS['calls'][] = [$pid, $signal]; return true; }
function exec($command) { $GLOBALS['calls'][] = $command; }
PHP;
        $script .= 'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/rtorrent/processRows.php', 'RtorrentSignalFixture', ['processLifecycle.php']);
        $script .= FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([true, false] as $posix) {
    $GLOBALS['posix'] = $posix;
    $GLOBALS['calls'] = [];
    rtorrentProcessKillPids([null, true, false, [], [17], new \stdClass(), 17.9,
        0, -1, '', '+17', '17tail', '1e2', "\00017", "17\0", PHP_INT_MAX.'0',
        17, '0017', " 9\n"], 15);
    $rows[] = $GLOBALS['calls'];
}
PHP);
        $this->assertSame([[[17, 15], [17, 15], [9, 15]], ['kill -15 17', 'kill -15 17', 'kill -15 9']],
            $this->pmssRunInlinePhpJson($script));
    }

    /**
     * Test process snapshot returns array for nonexistent user.
     */
    public function testProcessSnapshotNonexistentUser(): void
    {
        $result = rtorrentProcessSnapshot('nonexistent_user_12345');
        $this->assertTrue(is_array($result));
    }

    public function testProcessSnapshotLogPreservesHeadingAndRowCallbacks(): void
    {
        $user = 'nonexistent_user_12345';
        $expected = [['Process snapshot BEFORE ('.$user.')', true]];
        foreach (rtorrentProcessSnapshot($user) as $row) $expected[] = [$row, true];

        $messages = [];
        rtorrentProcessLogSnapshot($user, 'BEFORE', static function (string $message, bool $force) use (&$messages): void {
            $messages[] = [$message, $force];
        });
        $this->assertSame($expected, $messages);
    }

    public function testProcessStateParserCapturesPidStatAndOptionalWchan(): void
    {
        foreach ([
            '1234 Sl+ futex_wait_queue' => ['pid' => 1234, 'stat' => 'Sl+', 'wchan' => 'futex_wait_queue'],
            '1234 Sl+' => ['pid' => 1234, 'stat' => 'Sl+', 'wchan' => ''],
        ] as $line => $expected) {
            $this->assertSame($expected, rtorrentProcessStateFromPsLine($line));
        }
    }

    public function testProcessStateParserRejectsMalformedRows(): void
    {
        $this->assertSame(null, rtorrentProcessStateFromPsLine(''));
        $this->assertSame(null, rtorrentProcessStateFromPsLine('pid Sl+ futex_wait_queue'));
    }

    public function testProcessStatesFromPsLinesArePidKeyed(): void
    {
        $states = rtorrentProcessStatesFromPsLines([
            '1234 Sl+ futex_wait_queue',
            '2345 Dl+ wait_transaction_locked',
        ]);

        $this->assertSame('Sl+', $states[1234]['stat']);
        $this->assertSame('wait_transaction_locked', $states[2345]['wchan']);
    }

    public function testProcessStatesHaveUninterruptibleIoDetectsDState(): void
    {
        $safe = rtorrentProcessStatesFromPsLines(['1234 Sl+ futex_wait_queue']);
        $unsafe = rtorrentProcessStatesFromPsLines(['2345 Dl+ wait_transaction_locked']);

        $this->assertFalse(rtorrentProcessStatesHaveUninterruptibleIo($safe));
        $this->assertTrue(rtorrentProcessStatesHaveUninterruptibleIo($unsafe));
    }

    public function testProcessKillManagedPidsRejectsInvalidUsername(): void
    {
        $this->assertSame(0, rtorrentProcessKillManagedPids('bad;name', SIGTERM));
    }

    public function testWatchdogCleanupUsesManagedPidsAndPreservesSignals(): void
    {
        // Two accounts each run an rTorrent; fixtur01 also has an executor. Cleaning fixtur01 never signals fixtur02's process.
        $sleepers = ['rtorrent' => $this->startSleeper(true), 'executor' => $this->startSleeper(false), 'other' => $this->startSleeper(false)];
        try {
            $dir = $this->pmssMakeTempDir('rtorrent-cleanup-');
            $this->pmssWriteExecutableFile($dir.'/pgrep', "#!/bin/sh\ncat ".escapeshellarg($dir)."/pgrep-\"\$2\" 2>/dev/null\n");
            $this->pmssWriteExecutableFile($dir.'/ps', "#!/bin/sh\ncat ".escapeshellarg($dir)."/ps-\"\$2\" 2>/dev/null\n");
            $this->pmssWriteFiles($dir, [
                'pgrep-fixtur01' => $sleepers['rtorrent']['pid']."\n", 'ps-fixtur01' => $sleepers['executor']['pid']." php php /home/fixtur01/.rtorrentExecute.php\n",
                'pgrep-fixtur02' => $sleepers['other']['pid']."\n", 'ps-fixtur02' => '',
            ]);
            $this->pmssWithPathPrefix($dir, function () use ($sleepers, $dir): void {
                // SIGTERM reaches the executor; the rTorrent process ignores it, which shows the signal is passed on unchanged.
                $this->assertSame(2, rtorrentProcessKillManagedPids('fixtur01', SIGTERM));
                $this->assertSame([false, true, true], [$this->stillRunning($sleepers['executor']), $this->stillRunning($sleepers['rtorrent']), $this->stillRunning($sleepers['other'])]);
                $this->pmssWriteFile($dir.'/ps-fixtur01', '');
                $this->assertSame(1, rtorrentProcessKillManagedPids('fixtur01', SIGKILL));
                $this->assertSame([false, true], [$this->stillRunning($sleepers['rtorrent']), $this->stillRunning($sleepers['other'])]);
                $this->assertSame(1, rtorrentProcessKillManagedPids('fixtur02', SIGKILL));
                $this->assertFalse($this->stillRunning($sleepers['other']));
            });
        } finally {
            foreach ($sleepers as $sleeper) {
                proc_terminate($sleeper['process'], 9);
                proc_close($sleeper['process']);
            }
        }
    }

    /** @return array{process:resource,pid:int} A sleeping child process; with $ignoreTerm it survives SIGTERM. */
    private function startSleeper(bool $ignoreTerm): array
    {
        $process = proc_open(['sh', '-c', ($ignoreTerm ? 'trap "" TERM; ' : '').'echo ready; exec sleep 60'], [1 => ['pipe', 'w']], $pipes);
        $this->assertTrue(is_resource($process), 'Sleeper started');
        fgets($pipes[1]);
        return ['process' => $process, 'pid' => (int) proc_get_status($process)['pid']];
    }

    /** True while the sleeper still runs after a short wait for a signal to take effect. */
    private function stillRunning(array $sleeper): bool
    {
        for ($try = 0; $try < 10; $try++) {
            usleep(50000);
            if (!proc_get_status($sleeper['process'])['running']) return false;
        }
        return true;
    }


    public function testRestartMarkerLivesWithRootOwnedWatchdogState(): void
    {
        $path = \rtorrentProcessRestartMarkerPath('fixtur01');
        $this->assertSame(0, strpos($path, '/run/pmss/'), 'The marker lives in the root-owned run directory');
        $this->assertStringContainsString('fixtur01', $path);
        $this->pmssAssertStringNotContainsString('/tmp/', $path);
    }

    public function testStartRtorrentLoginLaunchTimeoutLeavesCustomRcCounterAlone(): void
    {
        $root = $this->pmssMakeTempDir('pmss-rtorrent-launch-timeout-');
        $user = 'fixtur01';
        $home = $root.'/homes/'.$user;
        $runtime = $root.'/runtime';
        $this->pmssEnsureDir($home.'/session', 0755);
        $this->pmssWriteFiles($home, ['.rtorrent.rc' => 'fixture', '.rtorrentExecute.php' => '.rtorrentExecute.lock flock(']);
        $counter = $runtime.'/startRtorrent-customrc-fail-'.$user.'.count';
        $launchMarker = $root.'/login-launch';
        $this->pmssWriteFile($counter, 'kept', 0700);
        $this->pmssWriteExecutableFiles($root, [
            'pgrep' => "#!/bin/sh\nexit 1\n",
            'ps' => "#!/bin/sh\nexit 0\n",
            'id' => "#!/bin/sh\necho 2002\n",
            'systemctl' => "#!/bin/sh\nexit 0\n",
            'systemd-run' => "#!/bin/sh\nwhile [ \"\$1\" != '--' ]; do shift; done\nshift\n\"\$@\"\n",
            'su' => "#!/bin/sh\n[ \"\$1\" = '-' ] || exit 0\nprintf launch > ".escapeshellarg($launchMarker)."\nsleep 30\n",
        ]);
        $env = $this->pmssPathPrefixedEnvironment($root, [
            'PMSS_HOME_DIR' => $root.'/homes',
            'PMSS_RUNTIME_DIR' => $runtime,
            'PMSS_RUNTIME_LOCK_DIR' => $runtime,
            'PMSS_TEST_MODE' => '1',
            'PMSS_WATCHDOG_TIMEOUT_TEST_SECONDS' => '1',
        ]);
        $command = 'timeout --kill-after=2s 8s '.escapeshellarg(PHP_BINARY).' '.escapeshellarg($this->pmssRepoPath('scripts/startRtorrent')).' '.escapeshellarg($user);
        $result = $this->pmssExecShellCommand($command, $env);
        $this->assertSame(1, $result['rc']);
        $this->assertTrue(file_exists($launchMarker));
        $this->assertSame('kept', file_get_contents($counter));
        $this->assertTrue(file_exists($runtime.'/watchdog-timeout-'.$user.'-rtorrent.ts'));
    }

    public function testProcessStartRejectsInvalidUsernameBeforeLaunch(): void
    {
        $marker = $this->tempDir.'/start-marker.ts';
        $messages = [];
        $logger = $this->pmssMakeArrayLogger($messages);

        $result = rtorrentProcessStart('bad;name', $logger, $marker);

        $this->assertEquals(1, $result);
        $this->assertFalse(file_exists($marker), 'Invalid start must not write the supplied marker');
        $this->pmssAssertMessagesContain($messages, 'Refusing to start rTorrent for invalid username');
    }

    public function testProcessRestartRejectsInvalidUsernameBeforeSnapshot(): void
    {
        $messages = [];
        $logger = $this->pmssMakeArrayLogger($messages);

        $result = rtorrentProcessRestart('bad;name', [1], [2], $logger);

        $this->assertEquals(1, $result);
        $this->assertEquals(['Refusing to restart rTorrent for invalid username'], $messages);
    }

    public function testResetSessionDirectoryQuarantinesAndRecreatesDirectory(): void
    {
        $user = $this->sessionResetTestUser();
        $home = $this->tempDir.'/'.$user;
        $sessionDir = $home.'/session';
        $this->pmssWriteFile($sessionDir.'/resume.dat', 'state');
        [$result, $messages] = $this->pmssArrayLoggerCapture(function (callable $logger) use ($home, $user): bool {
            return rtorrentProcessResetSessionDirectory($home, $user, $logger);
        });

        $this->assertTrue($result, 'Session reset should succeed for a normal directory');
        $this->assertTrue(is_dir($sessionDir), 'Session directory should exist after reset');
        $this->assertTrue(!file_exists($sessionDir.'/resume.dat'), 'Old session files should not remain in the new directory');
        $this->assertTrue(count(glob($home.'/session.broken-*')) === 1, 'Original directory should be quarantined once');
        $this->pmssAssertMessagesContain($messages, 'Quarantined broken session directory');
    }

    public function testResetSessionDirectoryCreatesMissingDirectory(): void
    {
        $user = $this->sessionResetTestUser();
        $home = $this->pmssEnsureDir($this->tempDir.'/'.$user);

        $result = rtorrentProcessResetSessionDirectory($home, $user, function (): void {
        });

        $this->assertTrue($result, 'Missing session directory should be created');
        $this->assertTrue(is_dir($home.'/session'));
    }

    public function testResetSessionDirectoryRejectsUnexpectedPath(): void
    {
        [$result, $messages] = $this->pmssArrayLoggerCapture(function (callable $logger): bool {
            return rtorrentProcessResetSessionDirectory($this->tempDir.'/fixtur01', 'fixtur02', $logger);
        });

        $this->assertTrue(!$result, 'Unexpected home path should be rejected');
        $this->pmssAssertMessagesContain($messages, 'Refusing to reset unexpected session directory');
    }

    public function testResetSessionDirectoryRejectsSymlink(): void
    {
        if (!function_exists('symlink')) {
            throw new SkipTest('symlink unavailable');
        }

        $user = $this->sessionResetTestUser();
        $home = $this->tempDir.'/'.$user;
        $this->pmssEnsureDir($home);
        $this->pmssEnsureDir($this->tempDir.'/target');
        @symlink($this->tempDir.'/target', $home.'/session');
        [$result, $messages] = $this->pmssArrayLoggerCapture(function (callable $logger) use ($home, $user): bool {
            return rtorrentProcessResetSessionDirectory($home, $user, $logger);
        });

        $this->assertTrue(!$result, 'Symlinked session directory should be rejected');
        $this->pmssAssertMessagesContain($messages, 'Refusing to reset symlinked session directory');
    }

    public function testResetSessionDirectoryRejectsSymlinkedHome(): void
    {
        $user = $this->sessionResetTestUser();
        $home = $this->tempDir.'/'.$user;
        $targetHome = $this->tempDir.'/target-home';
        $this->pmssWriteFile($targetHome.'/session/resume.dat', 'state');
        $this->pmssCreateSymlinkOrSkip($targetHome, $home);

        [$result, $messages] = $this->pmssArrayLoggerCapture(function (callable $logger) use ($home, $user): bool {
            return rtorrentProcessResetSessionDirectory($home, $user, $logger);
        });

        $this->assertTrue(!$result, 'Symlinked user home should be rejected');
        $this->assertTrue(is_link($home), 'Home symlink should remain untouched');
        $this->assertTrue(is_file($targetHome.'/session/resume.dat'), 'Session data behind symlinked home should remain untouched');
        $this->pmssAssertMessagesContain($messages, 'Refusing to reset unsafe session directory');
    }

    public function testResetSessionDirectoryCanRunTwice(): void
    {
        $user = $this->sessionResetTestUser();
        $home = $this->tempDir.'/'.$user;
        $sessionDir = $this->pmssEnsureDir($home.'/session');

        $first = rtorrentProcessResetSessionDirectory($home, $user, function (): void {
        });
        $second = rtorrentProcessResetSessionDirectory($home, $user, function (): void {
        });

        $this->assertTrue($first);
        $this->assertTrue($second);
        $this->assertTrue(is_dir($sessionDir));
        $this->assertTrue(count(glob($home.'/session.broken-*')) >= 1, 'At least one quarantine directory should exist');
    }

    public function testResetSessionDirectoryReportsOwnershipFailure(): void
    {
        $user = 'pmss-missing-account-'.getmypid();
        $home = $this->pmssEnsureDir($this->tempDir.'/'.$user);

        [$result, $messages] = $this->pmssArrayLoggerCapture(function (callable $logger) use ($home, $user): bool {
            return rtorrentProcessResetSessionDirectory($home, $user, $logger);
        });

        $this->assertFalse($result, 'Ownership failure must not report a completed reset');
        $this->assertTrue(is_dir($home.'/session'), 'The recreated directory remains available for later repair');
        $this->pmssAssertMessagesContain($messages, 'Failed to restore session directory owner');
    }

    public function testResetSessionDirectoryUsesLinkAwareMetadataCalls(): void
    {
        // A link swapped in for the session directory just before its owner is restored must receive no ownership change.
        $user = $this->sessionResetTestUser();
        $home = $this->pmssEnsureDir($this->tempDir.'/'.$user);
        $outside = $this->pmssEnsureDir($this->tempDir.'/outside');
        $script = <<<'PHP'
namespace RecoveryFixture;
function swap($path) { if (!is_link($path)) { rename($path, $path.'.swapped'); symlink($GLOBALS['outside'], $path); } }
function lchown($path, $user) { swap($path); $GLOBALS['calls'][] = ['lchown', is_link($path)]; return true; }
function lchgrp($path, $group) { $GLOBALS['calls'][] = ['lchgrp', is_link($path)]; return true; }
function chown($path, $user) { swap($path); $GLOBALS['calls'][] = ['followed', realpath($path)]; return true; }
function chgrp($path, $group) { $GLOBALS['calls'][] = ['followed', realpath($path)]; return true; }
PHP;
        $script .= '$GLOBALS["outside"] = '.var_export($outside, true).'; $GLOBALS["calls"] = [];'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/rtorrent/process.php'), true).';'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/rtorrent/recovery.php', 'RecoveryFixture')
            .'echo json_encode([rtorrentProcessResetSessionDirectory('.var_export($home, true).', '.var_export($user, true).', function () {}), $GLOBALS["calls"]]);';
        [$result, $calls] = $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_MODE' => '1']);
        $this->assertFalse($result, 'A directory swapped for a link is not reported as reset');
        $this->assertSame([['lchown', true], ['lchgrp', true]], $calls, 'Owner and group are set without following the link');
    }
}
