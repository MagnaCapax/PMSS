<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UpdateBootstrapFixtureTrait.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';

class UpdateBootstrapDistUpgradeTest extends TestCase
{
    use UpdateBootstrapFixtureTrait;
    use UpdateStep2FlowTrait;

    /** Phase one (bootstrapMain) run with its host work recorded; an obsolete quota cron file may be present. */
    private function runBootstrapMain(bool $obsoleteQuotaCron = false): array
    {
        $data = $this->pmssReadRepoFile('scripts/update.php');
        $start = strpos($data, 'function bootstrapMain');
        $function = substr($data, $start, strpos($data, "\n}\n", $start) + 3 - $start);
        return $this->pmssRunInlinePhpJson('namespace BootstrapMainFixture; $GLOBALS["events"] = array(); $GLOBALS["obsolete"] = '.var_export($obsoleteQuotaCron, true).';'.<<<'FIXTURE'
const JSON_LOG = '/fixture/update.jsonl';
const EXIT_PARSE = 2;
function ev(string $kind, ...$data): void { $GLOBALS['events'][] = array_merge([$kind], $data); }
function ensureRoot() {}
function pmssAcquireUpdateLock() {}
function currentUpdaterHash() { return 'hash'; }
function logmsg($message) {}
function pmssCorrelationId() { return 'id'; }
function parseArguments($argv) { return ['scripts_only' => false, 'dist_upgrade' => false, 'dry_run' => false, 'skip_self_update' => false, 'spec' => 'git/main']; }
function fatal($message, $code) { ev('fatal'); exit($code); }
function pmssEnsureCronServiceActiveBootstrap($context) { ev('cron-service'); }
function normalizeAptSources() { ev('apt-sources'); }
function normaliseSpec($spec) { return $spec; }
function parseSpec($spec) { return ['type' => 'git', 'repo' => 'fixture', 'branch' => 'main', 'pin' => '']; }
function logEvent($name, $data) {}
function file_exists($path) { return $path === '/etc/cron.d/updateQuotas' && $GLOBALS['obsolete']; }
function is_link($path) { return false; }
function pmssRemoveFileFatal($path, $label) { ev('remove', $path); }
function createWorkdir() { return '/fixture/work'; }
function fetchSnapshot($spec, $workdir) { ev('fetch'); return '1.0'; }
function collectCommitHash($workdir) { return 'abc'; }
function pmssFetchedVersionLine($spec, $version, $workdir) { return $version; }
function pmssBuildVersionSpec($spec) { return 'git/main'; }
function pmssGuardSnapshotVersionMove($version, $explicit) {}
function stageSnapshot($workdir, $dry) { ev('stage'); }
function recordVersion($spec, $info, $dry) { ev('record'); }
function cleanup($workdir) {}
function maybeSelfUpdate($argv, $dry, $skip, $hash) { return false; }
function restorePermissionsBestEffort($context) { ev('permissions'); }
function runUpdateStep2($dry) { ev('step2'); }
FIXTURE
            .'eval('.var_export('namespace BootstrapMainFixture;'.$function, true).'); bootstrapMain(array("update.php", "git/main")); echo json_encode($GLOBALS["events"]);');
    }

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

        // Phase one runs with its host work recorded: the root cron stays live through snapshot staging, and the only cron file it removes is the obsolete quota one.
        $phaseOne = $this->runBootstrapMain(true);
        $this->assertSame(['cron-service', 'apt-sources', 'remove', 'fetch', 'stage', 'record', 'permissions', 'step2'], array_column($phaseOne, 0));
        $this->assertSame(['/etc/cron.d/updateQuotas'], array_column(array_filter($phaseOne, static function (array $event): bool { return $event[0] === 'remove'; }), 1));
        $this->assertSame(['cron-service', 'apt-sources', 'fetch', 'stage', 'record', 'permissions', 'step2'], array_column($this->runBootstrapMain(), 0));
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

        // Both scripts that restore the root cron run it first: phase two before its cron refresh, the cron setup script before it deploys the template.
        $flow = $this->pmssRunUpdateStep2Flow();
        $ensure = $this->updateStep2Position($flow, 'callable', 'Ensuring cron service is active before root cron restore');
        $this->assertTrue($ensure >= 0 && $ensure < $this->updateStep2Position($flow, 'step', 'Refreshing root cron configuration'));
        $this->assertSame('pmssEnsureCronServiceActive', $flow['events'][$ensure][2]);
        $source = $this->pmssReadRepoFile('scripts/util/setupRootCron.php');
        $events = $this->pmssRunInlinePhpJson('namespace RootCronSetupFixture; $GLOBALS["events"] = array();'.<<<'FIXTURE'
function ev(string $kind, ...$data): void { $GLOBALS['events'][] = array_merge([$kind], $data); }
function requireRoot() {}
function is_readable($path) { return true; }
function is_file($path) { return false; }
function logmsg($message) {}
function pmssEnsureCronServiceActive($context) { ev('ensure', $context); }
function runStep($label, $command) { ev('step', $label); return 0; }
function pmssRootCronDisabledMarker() { return '/fixture/marker'; }
function unlink($path) { return true; }
function pmssEnsureCronRestartDropin($dir, $file, $systemd, &$changed) { $changed = false; return true; }
function pmssEnsureCronPamSystemdSession() { return true; }
register_shutdown_function(static function () { echo json_encode($GLOBALS['events']); });
FIXTURE
            .'eval('.var_export('namespace RootCronSetupFixture;'.preg_replace('/^\\h*require_once [^\\n]+;\\n/m', '', substr($source, strpos($source, '<?php') + 5)), true).');');
        $this->assertSame(['ensure', 'root cron setup'], $events[0]);
        $this->assertSame(['step', 'Deploying root cron template'], $events[1]);
    }
}
