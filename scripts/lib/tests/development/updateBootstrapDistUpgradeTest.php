<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UpdateBootstrapFixtureTrait.php';

class UpdateBootstrapDistUpgradeTest extends TestCase
{
    use UpdateBootstrapFixtureTrait;

    /** A finished dist-upgrade restores the root cron at once, unless phase two follows; a failed one restores it before stopping. */
    public function testBootstrapRestoresCronAfterDistUpgrade(): void
    {
        // The upgrade leaves the cron file absent, so every restore shows as the file coming back.
        $done = $this->pmssRunUpdateBootstrapScenario('maybeRunDistUpgrade("11");', [], false);
        $this->assertSame([0, ['dist-upgrade', 'root-cron-setup', 'motd'], "# cron template\n"], [$done['rc'], $done['events'], $done['cron']], $done['output']);

        $deferred = $this->pmssRunUpdateBootstrapScenario('maybeRunDistUpgrade("11", true);', [], false);
        $this->assertSame([0, ['dist-upgrade', 'motd'], null], [$deferred['rc'], $deferred['events'], $deferred['cron']], 'phase two restores it later');

        $failed = $this->pmssRunUpdateBootstrapScenario('maybeRunDistUpgrade("11");', ['FIXTURE_DIST_RC' => '1'], false);
        $this->assertSame([14, ['dist-upgrade', 'root-cron-setup'], "# cron template\n"], [$failed['rc'], $failed['events'], $failed['cron']], $failed['output']);
    }

    /** A failed, killed or interrupted phase two never leaves the root cron disabled. */
    public function testBootstrapRestoresCronAfterUpdateStep2FailurePath(): void
    {
        foreach (['1' => 1, '3' => 3, '137' => 137] as $status => $expectedRc) {
            $run = $this->pmssRunUpdateBootstrapScenario('runUpdateStep2(false);', ['FIXTURE_STEP2_RC' => (string) $status]);
            $this->assertSame($expectedRc, $run['rc'], 'update stops with the status of phase two: '.$run['output']);
            $this->assertSame(['step2 cron=absent hold=yes', 'root-cron-setup', 'permissions'], $run['events'], 'status '.$status);
            $this->assertSame([false, "# cron template\n"], [$run['hold'], $run['cron']], 'status '.$status);
        }

        // The update ends while phase two holds the cron file off: the shutdown guard puts it back.
        $hold = 'file_put_contents(getenv("FIXTURE_EVENTS"), "held cron=".(file_exists(getenv("FIXTURE_CRON")) ? "present" : "absent")."\n", FILE_APPEND); ';
        $stopped = $this->pmssRunUpdateBootstrapScenario('pmssDisableRootCronForUpdateStep2(); '.$hold.'exit(5);');
        $this->assertSame([5, ['held cron=absent', 'root-cron-setup'], false, "# cron template\n"], [$stopped['rc'], $stopped['events'], $stopped['hold'], $stopped['cron']], $stopped['output']);

        // So does a termination signal, which also ends the update with 128 + the signal number.
        $this->pmssSkipUnlessFunctionExists('pcntl_signal');
        $signalled = $this->pmssRunUpdateBootstrapScenario('pmssDisableRootCronForUpdateStep2(); '.$hold.'posix_kill(posix_getpid(), SIGTERM); sleep(5);');
        $this->assertSame([143, ['held cron=absent', 'root-cron-setup'], false, "# cron template\n"], [$signalled['rc'], $signalled['events'], $signalled['hold'], $signalled['cron']], $signalled['output']);
    }

    /** The root cron stays live until the moment phase two is started; nothing earlier removes it. */
    public function testBootstrapDelaysRootCronDisableUntilStep2Handoff(): void
    {
        $dryRun = $this->pmssRunUpdateBootstrapScenario('runUpdateStep2(true);');
        $this->assertSame([0, [], false, "# running cron\n"], [$dryRun['rc'], $dryRun['events'], $dryRun['hold'], $dryRun['cron']], $dryRun['output']);

        $missing = $this->pmssRunUpdateBootstrapScenario('runUpdateStep2(false);', ['FIXTURE_NO_STEP2' => '1']);
        $this->assertSame([0, [], false, "# running cron\n"], [$missing['rc'], $missing['events'], $missing['hold'], $missing['cron']], $missing['output']);

        // Only the real handoff holds the cron file off, and a successful phase two ends with it restored.
        $run = $this->pmssRunUpdateBootstrapScenario('runUpdateStep2(false);');
        $this->assertSame([0, ['step2 cron=absent hold=yes', 'root-cron-setup'], false, "# cron template\n"], [$run['rc'], $run['events'], $run['hold'], $run['cron']], $run['output']);

        // Phase one itself (bootstrapMain) needs a root host with a network source, so only its text is checked.
        $data = $this->pmssReadRepoFile('scripts/update.php');
        $bootstrapMain = substr($data, (int) strpos($data, 'function bootstrapMain'));
        $this->pmssAssertStringNotContainsString("pmssRemoveFileFatal(\$rootCron", $bootstrapMain, 'bootstrapMain must not remove root cron during phase-1 staging');
        $this->pmssAssertStringNotContainsString('Disabled /etc/cron.d/pmss during update', $bootstrapMain, 'root cron should stay live through snapshot staging');
    }

    /** A masked cron.service is unmasked and started by the bootstrap and by phase two; an unmasked one is only started. */
    public function testCronServiceSelfHealRunsInBootstrapAndStep2(): void
    {
        $repair = ['masked' => ['unmask cron.service', 'enable --now cron.service'], 'enabled' => ['enable --now cron.service']];
        $only = static function (array $calls): array {
            return array_values(array_filter($calls, static function (string $call): bool { return strpos($call, 'is-enabled') !== 0; }));
        };
        foreach ($repair as $state => $expected) {
            $run = $this->pmssRunUpdateBootstrapScenario('pmssEnsureCronServiceActiveBootstrap("update.php start");', ['FIXTURE_CRON_STATE' => $state]);
            $this->assertSame($expected, $only($run['systemctl']), 'bootstrap with cron.service '.$state.': '.$run['output']);
        }

        // Phase two runs the same repair through its own library, here with a recording systemctl on PATH.
        foreach ($repair as $state => $expected) {
            $log = $this->pmssMakeTempPath('pmss-systemctl-calls-');
            $bin = $this->pmssMakeExecutableStub('systemctl', "#!/bin/sh\necho \"\$*\" >> ".escapeshellarg($log)."\n[ \"\$1\" = is-enabled ] && echo ".$state."\nexit 0\n", 'pmss-systemctl-bin-');
            $run = $this->pmssExecInlinePhp('require '.var_export($this->pmssRepoPath('scripts/lib/update/services/systemd.php'), true).'; pmssEnsureCronServiceActive("update-step2 root cron restore");',
                $this->pmssPathPrefixedEnvironment($bin));
            $calls = array_values(array_filter(explode("\n", $this->pmssReadFileOrEmpty($log))));
            $this->assertSame($expected, $only(array_values(array_filter($calls, static function (string $call): bool { return strpos($call, 'list-unit-files') !== 0 && strpos($call, 'cat ') !== 0; }))), 'phase two with cron.service '.$state.': '.$run['output']);
        }

        // The two scripts that call it run only as root on a host, so their call lines are checked as text.
        $this->pmssAssertRepoFileContainsString('scripts/util/update-step2.php', "pmssRunProfiledCallable('Ensuring cron service is active before root cron restore'");
        $this->pmssAssertRepoFileContainsString('scripts/util/setupRootCron.php', "pmssEnsureCronServiceActive('root cron setup')");
    }
}
