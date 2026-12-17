<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * Systemd-calling root crons must not pile up behind a slow manager: the service guard and the bonus
 * CPU weight cron take a lock (ADR 0049), and the bonus cron gives each systemctl call a deadline.
 * Hermetic: the test holds the lock, systemctl is a PATH stub and the lock directory is private.
 */
class SystemdCronConcurrencyTest extends TestCase
{
    private const GUARD = 'scripts/cron/systemdServicesGuard.php';

    /**
     * Run the real guard script with a logging systemctl stub first on PATH.
     *
     * @return array{0:array{rc:int,output:string,lines:array<int,string>},1:string} result and the stub's call log
     */
    private function runGuard(string $lockDir): array
    {
        $calls = $this->pmssMakeTempDir('pmss-guard-calls-').'/systemctl.log';
        $bin = $this->pmssMakeInvocationLogStub('systemctl', $calls, 'pmss-guard-bin-');
        // PMSS_DRY_RUN keeps the isolation re-check and every runStep() from changing the host.
        $env = $this->pmssPathPrefixedEnvironment($bin, ['PMSS_RUNTIME_LOCK_DIR' => $lockDir, 'PMSS_DRY_RUN' => '1']);
        return [$this->pmssRunRepoPhpScriptCommand(self::GUARD, [], $env), $calls];
    }

    public function testRunSkipsWithoutCallingSystemctlWhileAnotherRunHoldsTheLock(): void
    {
        $lockDir = $this->pmssMakeTempDir('pmss-guard-lock-', 0700);
        $held = fopen($lockDir.'/pmss-systemdServicesGuard.lock', 'c');
        $this->assertTrue(is_resource($held) && flock($held, LOCK_EX | LOCK_NB), 'The fixture must hold the guard lock');
        try {
            [$result, $calls] = $this->runGuard($lockDir);
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertSame(1, substr_count($result['output'], 'systemdServicesGuard already running; skipping'), $result['output']);
        $this->assertFalse(is_file($calls), 'A skipped run must not call systemctl');
    }

    public function testRunsInTurnEachGetPastTheLockAndReachSystemctl(): void
    {
        if (!is_dir('/run/systemd/system')) {
            throw new SkipTest('Without a systemd runtime the guard exits before its first systemctl call');
        }
        $lockDir = $this->pmssMakeTempDir('pmss-guard-free-', 0700);
        // A run that left its lock held would make every later run skip (the #850 failure class).
        foreach ([1, 2] as $run) {
            [$result, $calls] = $this->runGuard($lockDir);
            $this->assertSame(0, $result['rc'], 'run '.$run.': '.$result['output']);
            $this->assertStringNotContainsString('already running', $result['output'], 'run '.$run);
            $this->assertTrue(is_file($calls), 'run '.$run.' must reach systemctl');
        }
    }

    /**
     * Run the bonus CPU weight cron as root over three planned accounts, with systemctl as a PATH stub. The deadlines the cron
     * asks for are recorded, and run for one second instead, so a hung stub ends the call the way a hung manager would.
     *
     * @return array{0:int,1:string,2:array<int,string>,3:array<int,array>} exit status, stderr, the stub's calls, the deadlines asked for
     */
    private function runBonusCron(string $systemctlBody, string $lockDir): array
    {
        $calls = $this->pmssMakeTempDir('pmss-bonus-calls-').'/systemctl.log';
        $bin = $this->pmssMakeExecutableStub('systemctl', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >>".escapeshellarg($calls)."\n".$systemctlBody."\n", 'pmss-bonus-bin-');
        $path = $this->pmssRepoPath('scripts/cron/cgroupBonusCpuWeightApply.php');
        // The script has a shebang line and a strict_types declaration, so it is evaluated inside the fixture namespace.
        $load = 'eval("namespace BonusCronFixture;".str_replace("__DIR__", '.var_export(var_export(dirname($path), true), true)
            .', substr(preg_replace("/\A#![^\n]*\n|^declare\(strict_types=1\);\n/m", "", file_get_contents('.var_export($path, true).')), 5)));';
        $script = 'namespace BonusCronFixture;'.<<<'PHP'
function posix_geteuid() { return 0; }
function openlog($ident, $flags, $facility) { return true; }
function syslog($priority, $message) { return true; }
function pmssCgroupDirectPlannedUsers($dir, &$total, &$errors, $plan) { $total = 3; return [['fixtur01', 1001, 200], ['fixtur02', 1002, 200], ['fixtur03', 1003, 200]]; }
function pmssCommandCapture($command, $deadline = 0) { $GLOBALS['deadlines'][] = [$command, $deadline]; return \pmssCommandCapture($command, 1); }
$GLOBALS['deadlines'] = [];
register_shutdown_function(static function () { fwrite(STDOUT, "\nDEADLINES ".json_encode($GLOBALS['deadlines'])); });
PHP
            .$load;
        $run = $this->pmssExecInlinePhpWithTempStderr($script, $this->pmssPathPrefixedEnvironment($bin, ['PMSS_RUNTIME_LOCK_DIR' => $lockDir]));
        $deadlines = preg_match('/\nDEADLINES (.*)\z/s', $run['result']['output'], $m) === 1 ? json_decode($m[1], true) : [];
        return [$run['result']['rc'], (string) file_get_contents($run['stderrPath']),
            is_file($calls) ? array_map('trim', file($calls)) : [], $deadlines];
    }

    /** One run at a time, and every systemctl call has a deadline whose expiry ends the run (ADR 0049). */
    public function testBonusCpuCronLocksAndGivesEverySystemctlCallADeadline(): void
    {
        $show = 'show user-1001.slice -p ActiveState -p CPUWeight';
        $ok = 'case "$1" in show) printf "ActiveState=active\nCPUWeight=100\n";; esac';
        $lockDir = $this->pmssMakeTempDir('pmss-bonus-lock-', 0700);

        // A healthy manager: each account is read with a 15 s deadline and changed with a 45 s deadline.
        [$rc, , $calls, $deadlines] = $this->runBonusCron($ok, $lockDir);
        $this->assertSame(0, $rc);
        $this->assertSame(array_merge(...array_map(static function ($uid) {
            return ["show user-$uid.slice -p ActiveState -p CPUWeight", "set-property user-$uid.slice CPUWeight=200"];
        }, [1001, 1002, 1003])), $calls);
        $this->assertSame([15, 45, 15, 45, 15, 45], array_column($deadlines, 1));

        // A manager that never answers: the first call hits its deadline and the run ends, instead of waiting on each account.
        [, , $calls, $deadlines] = $this->runBonusCron('exec sleep 30', $lockDir);
        $this->assertSame([$show], $calls);
        $this->assertSame([15], array_column($deadlines, 1));
        // The same when only the change hangs.
        [, , $calls, $deadlines] = $this->runBonusCron($ok."\n".'case "$1" in set-property) exec sleep 30;; esac', $lockDir);
        $this->assertSame([$show, 'set-property user-1001.slice CPUWeight=200'], $calls);
        $this->assertSame([15, 45], array_column($deadlines, 1));

        // While another run holds the lock, nothing is asked of systemctl.
        $held = fopen($lockDir.'/pmss-cgroupBonusCpuWeightApply.lock', 'c');
        $this->assertTrue(is_resource($held) && flock($held, LOCK_EX | LOCK_NB), 'The fixture must hold the cron lock');
        try {
            [$rc, $stderr, $calls, $deadlines] = $this->runBonusCron($ok, $lockDir);
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
        }
        $this->assertSame([0, [], []], [$rc, $calls, $deadlines]);
        $this->assertStringContainsString('cgroupBonusCpuWeightApply already running; skipping', $stderr);
    }
}
