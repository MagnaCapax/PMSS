<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/pmssStats.php';
require_once dirname(__DIR__, 2).'/traffic/reportModel.php';
require_once dirname(__DIR__, 2).'/resources/show.php';
require_once dirname(__DIR__, 2).'/user/traffic.php';

/** A serialized object placed in a state file: any code that builds it leaves the marker. */
class TrafficStateWakeupProbe
{
    public $marker;

    public function __wakeup(): void
    {
        @file_put_contents($this->marker, 'woken');
    }
}

final class trafficLimitConsumerCharacterizationTest extends LibraryFixtureTestCase
{
    /** Write a stats payload that carries the probe, and return [path, marker]. */
    private function hostileState(string $name = 'fixtur01'): array
    {
        $dir = $this->pmssMakeTempDir('pmss-traffic-hostile-');
        $probe = new TrafficStateWakeupProbe();
        $probe->marker = $dir.'/marker';
        $raw = ['month' => 2048.0, 'week' => 512.0, 'day' => 64.0, 'hour' => 8.0];
        $this->pmssWriteSerializedFixture($dir.'/'.$name, ['raw' => $raw, 'probe' => $probe]);
        return [$dir, $dir.'/marker'];
    }

    public function testTrafficStateReadersAvoidInlineParsing(): void
    {
        [$dir, $marker] = $this->hostileState();
        $this->pmssWriteFile($dir.'/home/.trafficData', file_get_contents($dir.'/fixtur01'));
        $this->pmssWriteFile($dir.'/config/users/fixtur01.json', '{}');
        $stats = \pmssStatsCollect(['user' => 'fixtur01', 'home' => $dir.'/home', 'config_dir' => $dir.'/config', 'cgroup_dir' => $dir.'/cgroup'],
            static function () { return false; });
        $this->assertTrue(is_array($stats), 'the stats collector survives a planted object');
        $this->assertFalse(file_exists($marker), 'the stats collector must not build objects from the state file');
        // The customer pages read the same files through their own loader; run it in a clean process.
        $www = $this->pmssRepoPath('etc/skel/www');
        $script = 'namespace PMSS\Tests; class TrafficStateWakeupProbe { public $marker; public function __wakeup() { file_put_contents($this->marker, "woken"); } }'
            .'require '.var_export($www.'/scriptsIncFormat.php', true).'; require '.var_export($www.'/scriptsIncFiles.php', true).';'
            .'echo json_encode([\pmssCustomerSerializedArrayFileRead('.var_export($dir.'/fixtur01', true).', 1048576)]);';
        $this->assertSame([null], $this->pmssRunInlinePhpJson($script), 'a state file holding an object is refused by the customer pages');
        $this->assertFalse(file_exists($marker), 'the customer pages must not build objects from the state file');
    }

    /** Run the traffic-limits cron body with its host-facing steps recorded; returns the recorded events. */
    private function runCron(array $scenario): array
    {
        $scripts = $this->pmssRepoPath('scripts');
        $source = $this->pmssReadRepoFile('scripts/cron/trafficLimits.php');
        $source = str_replace(['__DIR__', "'/scripts/"], [var_export($scripts.'/cron', true), "'".$scripts.'/'], substr($source, strpos($source, '<?php') + 5));
        $script = '$GLOBALS["scenario"] = '.var_export($scenario, true).';'
            .'require '.var_export($this->pmssRepoPath('scripts/lib/tests/fixtures/trafficLimitsCronFlow.php'), true).';'
            .'eval('.var_export('namespace TrafficLimitsCronFixture;'.$source, true).');';
        $result = $this->pmssExecShellCommand('timeout --kill-after=5 60 '.$this->pmssBuildInlinePhpCommand($script).' </dev/null');
        $parts = explode('@@EVENTS@@', $result['output']);
        $events = json_decode((string) end($parts), true);
        $this->assertTrue(is_array($events) && $result['rc'] === 0, 'cron run failed: '.$result['output']);
        return $events;
    }

    public function testTrafficLimitCronUsesSharedSafeHelpers(): void
    {
        $root = realpath($this->pmssMakeTempDir('pmss-traffic-throttle-'));
        $this->pmssEnsureDir($root.'/fixtur01');
        $this->pmssEnsureDir($root.'/real/fixtur02');
        symlink($root.'/real/fixtur02', $root.'/fixtur02');
        $this->assertSame($root.'/fixtur01/.throttle', \pmssTrafficLimitThrottleFilePath('fixtur01', $root));
        foreach (['fixtur02' => 'a linked home', 'fixtur03' => 'a missing home', '../fixtur01' => 'a path in place of a name', '' => 'no name'] as $user => $why) {
            $this->assertSame(null, \pmssTrafficLimitThrottleFilePath((string) $user, $root), $why);
        }
        $this->assertTrue(\pmssTrafficLimitThrottleApply('fixtur01', 25, true, $root));
        $this->assertSame('25', trim((string) file_get_contents($root.'/fixtur01/.throttle')));
        $this->assertFalse(\pmssTrafficLimitThrottleApply('fixtur02', 25, true, $root), 'nothing is written through a linked home');
        $this->assertFalse(file_exists($root.'/real/fixtur02/.throttle'));
        // The cron over its limit marks the account and applies the cap the same decision produced.
        $over = $this->runCron(['limit' => 2, 'usage' => 3072.0, 'marker' => null]);
        $this->assertSame(['usage_read', 'marker_touch', 'throttle_apply', 'user_log', 'fireqos_reconcile'], array_column($over, 0));
        $this->assertTrue($over[1][2] > 0 && $over[1][2] === $over[2][2], 'the marker and the throttle carry the same cap');
        // Under its limit the throttle is lifted only after the cooldown, else left alone, and an orphan is reconciled.
        $this->assertSame('lift_after_cooldown', $this->runCron(['limit' => 2, 'usage' => 1024.0, 'marker' => 4 * 86400])[1][0]);
        $this->assertSame(['usage_read', 'fireqos_reconcile'], array_column($this->runCron(['limit' => 2, 'usage' => 1024.0, 'marker' => 3600]), 0));
        $this->assertSame('orphan_reconcile', $this->runCron(['limit' => 2, 'usage' => 1024.0, 'marker' => null])[1][0]);
    }

    public function testTrafficLimitCronClearsUnlimitedBeforeReadingUsage(): void
    {
        $events = $this->runCron(['limit' => 0, 'usage' => 5000.0, 'marker' => 60]);
        $this->assertSame(['clear_unlimited', 'fireqos_reconcile'], array_column($events, 0), 'an account without a limit is cleared and its usage never read');
        $kept = $this->runCron(['limit' => -1, 'usage' => 5000.0, 'marker' => 60]);
        $this->assertSame(['fireqos_reconcile'], array_column($kept, 0), 'an unreadable limit changes nothing');
    }

    public function testTrafficLimitCronReconcilesThrottleWhenUsageDataUnavailable(): void
    {
        $missing = $this->runCron(['limit' => 2, 'usage' => null, 'marker' => 60]);
        $this->assertSame(['reconcile_without_usage', 'fireqos_reconcile'], array_column($missing, 0));
        $this->assertSame(3 * 86400, $missing[0][2], 'a throttle is lifted only when nothing reasserted it for the whole cooldown');
        $invalid = $this->runCron(['limit' => 2, 'usage' => false, 'marker' => 60]);
        $this->assertSame(['usage_read', 'reconcile_without_usage', 'fireqos_reconcile'], array_column($invalid, 0));
    }

    public function testUserResourcesTrafficStateReadingDelegatesToSharedHelpers(): void
    {
        [$dir, $marker] = $this->hostileState();
        $this->assertSame(2048, \pmssReadUserTrafficMonth($dir.'/fixtur01'), 'the monthly total is still read');
        $this->assertFalse(file_exists($marker), 'the resource list must not build objects from the state file');
    }

    public function testTrafficScriptsUseSharedSerializedPayloadReader(): void
    {
        [$dir, $marker] = $this->hostileState();
        $this->assertTrue(is_array(\pmssShowTrafficReportBuild(['fixtur01'], $dir)));
        $this->assertTrue(is_array(\pmssResourceBuildReport($dir, ['fixtur01'])));
        $this->assertFalse(file_exists($marker), 'the report scripts must not build objects from the state file');
        // The cron reads usage as root: a file the account itself owns (and groups) is refused, a root-owned one is read.
        $rows = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('TrafficOwnerFixture', 'scripts/lib/traffic/storage.php', 'require_once '
            .var_export($this->pmssRepoPath('scripts/lib/traffic/storage.php'), true).';'.<<<'PHP'
function stat($path) { return ['uid' => $GLOBALS['owner'], 'gid' => 1000, 'mode' => 0100600]; }
function posix_getgrgid($gid) { return ['name' => 'fixtur01']; }
PHP
            ).'$rows = []; foreach ([0, 1000] as $GLOBALS["owner"]) $rows[] = pmssTrafficReadRootOwnedStatsPayload('
            .var_export($dir.'/fixtur01', true).', "fixtur01") !== null; echo json_encode($rows);');
        $this->assertSame([true, false], $rows, 'only a root-owned payload is trusted');
        $this->assertFalse(file_exists($marker));
    }
}
