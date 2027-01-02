<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/quotaSnapshot.php';
require_once dirname(__DIR__, 2).'/quota/snapshotRefresh.php';

class UpdateQuotasGuardTest extends TestCase
{
    public function testCronJobsRetainSharedNonBlockingLocks(): void
    {
        // ADR 0049: a cron job that must not overlap takes the shared acquire-or-skip lock, keeps the returned stream
        // for its whole run (a dropped stream releases the lock at once) and owns its lock name (a shared name
        // would make two jobs skip each other).
        $locks = [];
        foreach (glob($this->pmssRepoPath('scripts/cron/*.php')) ?: [] as $file) {
            preg_match_all('/^[ \t]*(\$\w+[ \t]*=[ \t]*)?pmssCronLockAcquire\(\s*\'([A-Za-z0-9]+)\'/m', (string) file_get_contents($file), $calls, PREG_SET_ORDER);
            foreach ($calls as $call) {
                $this->assertTrue($call[1] !== '', basename($file).' must keep the lock stream for its whole run');
                $this->assertFalse(isset($locks[$call[2]]), 'lock name '.$call[2].' is used by '.basename($file).' and '.($locks[$call[2]] ?? ''));
                $locks[$call[2]] = basename($file);
            }
        }
        $this->assertTrue($locks !== [], 'the cron jobs must use the shared lock');
    }

    public function testUpdateQuotasSkipsEmptyAndInvalidUsers(): void
    {
        $root = realpath($this->pmssMakeTempDir('pmss-quota-refresh-'));
        $argvLog = $root.'/quota-argv.log';
        $this->pmssEnsureDir($root.'/outside');
        $this->pmssEnsureDir($root.'/home/fixtur01');
        $this->assertTrue(symlink($root.'/outside', $root.'/home/fixtur02'));
        $this->pmssEnsureDir($root.'/home/fixtur03');
        $this->pmssEnsureDir($root.'/home/fixtur04');
        $this->pmssEnsureDir($root.'/home/fixtur05;id');
        $this->pmssWriteFile($root.'/outside/victim', "VICTIM\n");
        $this->pmssWriteFile($root.'/outside/victim2', "VICTIM2\n");
        $this->assertTrue(symlink($root.'/outside/victim', $root.'/home/fixtur03/.quota'));
        $this->assertTrue(link($root.'/outside/victim2', $root.'/home/fixtur04/.quota'));
        $this->pmssWriteExecutableFiles($root.'/bin', ['quota' => "#!/bin/sh\nprintf '%s\\n' \"\$@\" >> ".escapeshellarg($argvLog)
            ."\nprintf 'Disk quotas for user fixtur01 (uid 4242):\\n'\n"]);
        $env = ['PMSS_HOME_DIR' => $root.'/home', 'PMSS_QUOTA_RUNTIME_DIR' => $root.'/run', 'PMSS_QUOTA_REFRESH_DIR' => $root.'/refresh'];
        $this->pmssWithPathPrefixedEnv($root.'/bin', $env, function () use ($root, $argvLog): void {
            $logs = [];
            $log = $this->pmssMakeArrayLogger($logs);

            // A name that is not an account name never reaches a shell, even when a directory of that name exists.
            $this->assertTrue(pmssQuotaSnapshotRefreshUser('fixtur05;id', $log));
            $this->assertFalse(file_exists($argvLog), 'quota must not run for a malformed account name');
            // A home that is a link elsewhere is refused before quota runs or anything is written.
            $this->assertTrue(pmssQuotaSnapshotRefreshUser('fixtur02', $log));
            $this->assertFalse(file_exists($argvLog), 'quota must not run for a home that is a link');
            $this->assertSame(['victim', 'victim2'], array_values(array_diff(scandir($root.'/outside') ?: [], ['.', '..'])));
            $this->assertStringContainsString('invalid username', $logs[0]);
            $this->assertStringContainsString('unexpected home path', $logs[1]);

            // quota runs once with the account name as one argument, and no snapshot is written through a link.
            foreach (['fixtur03' => 'victim', 'fixtur04' => 'victim2'] as $user => $victim) {
                $this->assertTrue(pmssQuotaSnapshotRefreshUser($user, $log));
                $this->assertSame($victim === 'victim' ? "VICTIM\n" : "VICTIM2\n", file_get_contents($root.'/outside/'.$victim), $user.' ~/.quota must not be written through');
            }
            $this->assertSame(['-u', 'fixtur03', '-v', '-s', '-u', 'fixtur04', '-v', '-s'], array_map('trim', file($argvLog)));
        });
    }
    public function testQuotaCallsRunUnderTheSharedDeadline(): void
    {
        // testQuotaReportCaptureKillsACallThatExceedsItsDeadline runs the bounded runner with a hung call.
        $this->assertTrue(PMSS_QUOTA_REPORT_TIMEOUT_SECONDS + PMSS_COMMAND_TIMEOUT_KILL_AFTER_DEFAULT < 60, 'A hung call must end well inside the one-minute cron cadence');
    }

    public function testQuotaReportCaptureKillsACallThatExceedsItsDeadline(): void
    {
        $binDir = $this->pmssMakeTempDir('pmss-quota-hang-');
        $fireLog = $binDir.'/timeout-fires.jsonl';
        $this->pmssWriteExecutableFiles($binDir, ['quota' => "#!/bin/sh\nprintf 'Disk quotas for user demo (uid 1000):\\n'\nexec sleep 30\n"]);
        $this->pmssWithPathPrefixedEnv($binDir, ['PMSS_TIMEOUT_FIRE_LOG' => $fireLog], function () use ($fireLog): void {
            $started = microtime(true);
            $result = pmssQuotaReportCapture('quota -u '.escapeshellarg('demo-user').' -v -s 2>&1', 1);
            $elapsed = microtime(true) - $started;

            $this->assertTrue($result['timed_out']);
            $this->assertTrue(in_array($result['rc'], [124, 137], true));
            $this->assertSame([], $result['lines'], 'Partial output of a killed call is not a snapshot');
            // The stub sleeps 30 s: a caller that honours the deadline returns long before, with slack for a loaded host.
            $this->assertTrue($elapsed >= 1 && $elapsed < 25, 'The caller must stop waiting at its deadline, not when the call ends');
            $this->assertStringContainsAllStrings(['"intended_seconds":1', 'demo-user'], (string) file_get_contents($fireLog));
        });
    }

    public function testQuotaReportCapturePreservesNormalOutputAndExitCode(): void
    {
        $binDir = $this->pmssMakeTempDir('pmss-quota-ok-');
        $this->pmssWriteExecutableFiles($binDir, ['quota' => "#!/bin/sh\nprintf 'Disk quotas for user demo (uid 1000):  \\n  /dev/sda1  10G*  9G  10G\\n'\nexit 1\n"]);
        $this->pmssWithPathPrefix($binDir, function (): void {
            $result = pmssQuotaReportCapture('quota -u demo -v -s 2>&1', 5);
            $this->assertSame(['rc' => 1, 'lines' => ['Disk quotas for user demo (uid 1000):', '  /dev/sda1  10G*  9G  10G'], 'timed_out' => false], $result);
        });
    }

    public function testQuotaReportCaptureKeepsTheCronLockFromItsChild(): void
    {
        $binDir = $this->pmssMakeTempDir('pmss-quota-lockfd-');
        $lockPath = $binDir.'/pmss-updateQuotas.lock';
        $this->pmssWriteExecutableFiles($binDir, ['quota' => "#!/bin/sh\nls -l /proc/\$\$/fd/\n"]);
        $handle = pmssLockFileAcquire($lockPath, true);
        $this->assertTrue(is_resource($handle));
        $this->assertTrue(pmssLockHandleFdList($handle) !== [], 'The lock must hold a descriptor the child could inherit');
        try {
            $this->pmssWithPathPrefixedEnv($binDir, [PMSS_UPDATE_LOCK_FDS_ENV => null], function () use ($handle, $lockPath): void {
                pmssLockHandleExportChildCloseFds($handle);
                $result = pmssQuotaReportCapture('quota', 5);
                $this->assertFalse($result['timed_out']);
                $this->assertTrue($result['lines'] !== []);
                $this->assertStringNotContainsString($lockPath, implode("\n", $result['lines']), 'A stuck quota child must not hold the cron lock');
            });
        } finally {
            pmssLockHandleRelease($handle);
        }
    }

    public function testQuotaSweepStopsAtTheFirstTimedOutAccountAndSaysSo(): void
    {
        $visited = $logs = [];
        $log = $this->pmssMakeArrayLogger($logs);
        $refresh = static function (string $user) use (&$visited): bool {
            $visited[] = $user;
            return $user !== 'fixtur02';
        };

        $this->assertSame(2, pmssQuotaSweepRun(['fixtur01', 'fixtur02', 'fixtur03', 'fixtur04'], $refresh, $log));
        $this->assertSame(['fixtur01', 'fixtur02'], $visited, 'No further quota call may start after a hung one');
        $this->assertSame(['Quota sweep stopped after a hung quota call for fixtur02; 2 remaining account(s) keep their previous snapshot until the next run'], $logs);

        $visited = $logs = [];
        $this->assertSame(0, pmssQuotaSweepRun(['fixtur01', 'fixtur03'], $refresh, $log));
        $this->assertSame(['fixtur01', 'fixtur03'], $visited);
        $this->assertSame([], $logs);
    }

    public function testPreviousSnapshotReadRejectsSpecialFilesAndPreservesBytes(): void
    {
        $directory = $this->pmssMakeTempDir('pmss-quota-read-');
        $content = "Disk quotas for user sample (uid 1000):\r\n  /dev/example 1K 2K 3K\n";
        file_put_contents($directory.'/regular', $content);
        file_put_contents($directory.'/empty', '');
        $this->assertTrue(symlink($directory.'/regular', $directory.'/link'));
        $this->assertTrue(symlink($directory.'/missing', $directory.'/dangling'));
        $this->assertTrue(posix_mkfifo($directory.'/fifo', 0600));

        // Execute only the actual snapshot read/recognition block, never cron
        // setup or quota commands. Bound the child so a FIFO regression fails.
        $source = file_get_contents($this->pmssRepoPath('scripts/lib/quota/snapshotRefresh.php'));
        $this->assertSame(1, preg_match('/    \$existingQuotaContent = .*?;\n    \$hasExistingSnapshot = .*?;/s', $source, $matches));
        $paths = [$directory.'/regular', $directory.'/empty', $directory.'/missing',
            $directory, $directory.'/link', $directory.'/dangling', $directory.'/fifo'];
        $script = 'require '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .FunctionObservationTestCase::pmssObservationRowsSource('foreach ('.var_export($paths, true).' as $quotaFile) {'
            .$matches[0].'$rows[] = [$existingQuotaContent, $hasExistingSnapshot]; }');
        $result = $this->pmssExecShellCommand('timeout --kill-after=2s 5s '.$this->pmssBuildInlinePhpCommand($script));

        $this->assertSame(0, $result['rc'], 'Snapshot reads must finish without opening the FIFO');
        $this->assertSame(array_merge([[$content, true]], array_fill(0, 6, ['', false])), $this->pmssDecodeJsonArray($result['output']));
        $this->assertSame($content, file_get_contents($directory.'/regular'));
        $this->assertSame('fifo', filetype($directory.'/fifo'));
    }
}
