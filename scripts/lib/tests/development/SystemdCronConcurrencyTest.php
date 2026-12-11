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

    public function testGuardLocksAfterTheIsolationRecheckAndBeforeAnySystemctlCall(): void
    {
        $this->assertOrderedStrings([
            'pmssIsolationStateRecheck();',
            "\$systemdServicesGuardLock = pmssCronLockAcquire('systemdServicesGuard');",
            'pmssSystemdRuntimeAvailable()',
            'pmssSystemdUnitExists($unit)',
            'pmssRecoverRequiredSystemdServices();',
        ], $this->pmssReadRepoFile(self::GUARD));
    }

    public function testBonusCpuCronLocksAndGivesEverySystemctlCallADeadline(): void
    {
        $source = $this->pmssReadRepoFile('scripts/cron/cgroupBonusCpuWeightApply.php');
        $this->assertOrderedStrings([
            'posix_geteuid() !== 0',
            "\$cgroupBonusCpuWeightApplyLock = pmssCronLockAcquire('cgroupBonusCpuWeightApply');",
            'pmssCgroupDirectPlannedUsers(',
            "pmssCommandCapture(pmssBuildCommand('systemctl', ['show', \$slice, '-p', 'ActiveState', '-p', 'CPUWeight']).' 2>&1', 15)",
            "pmssCommandCapture(pmssBuildCommand('systemctl', ['set-property', \$slice, 'CPUWeight='.\$want]).' 2>&1', 45)",
        ], $source);
        // An expired deadline (rc 124 or 137) ends the run at both calls: the next account would wait just as long.
        $this->assertSame(2, substr_count($source, 'if ($rc === 124 || $rc === 137) {'));
        $this->assertStringContainsAndOmitsStrings([], ['exec('], $source, 'An exec() has no deadline, so a hung systemctl would hold the cron: ');
    }
}
