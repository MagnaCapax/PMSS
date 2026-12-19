<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

class checkRtorrentContractTest extends LibraryFixtureTestCase
{
    /** The upload cap is sent to rTorrent only when one is configured; a refusal is reported. */
    public function testScgiThrottleCallRequiresConfiguredThrottleAndKeepsHealthyLogOutsideGuard(): void
    {
        $stubs = 'function pmssReadTorrentThrottle($user) { return $GLOBALS["throttle"]; }'
            .' function rtorrentScgiCall($socket, $method, $args, $timeout) { $GLOBALS["calls"][] = [$socket, $method, $args]; return $GLOBALS["accepted"] ? "ok" : false; }'
            .' function pmssUserLog($user, $message) { $GLOBALS["userLog"][] = $message; }';
        $run = FunctionObservationTestCase::pmssObservationRowsSource('foreach ([[null, true], [250, true], [250, false]] as [$GLOBALS["throttle"], $GLOBALS["accepted"]]) {'
            .' $GLOBALS["calls"] = []; $GLOBALS["userLog"] = []; ob_start(); pmssCheckRtorrentApplyThrottle("fixtur01", "/socket", true);'
            .' $rows[] = [$GLOBALS["calls"], $GLOBALS["userLog"], ob_get_clean()]; }');
        $rows = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('RtorrentThrottleFixture', 'scripts/lib/rtorrent/watchdog.php', $stubs).$run);

        $this->assertSame([[], [], ''], $rows[0]);
        $send = [['/socket', 'throttle.global_up.max_rate.set_kb', ['', 250]]];
        $this->assertSame([$send, []], [$rows[1][0], $rows[1][1]]);
        $this->assertStringContainsString('Applied upload throttle (up=250 KiB/s) for fixtur01', $rows[1][2]);
        $this->assertSame([$send, ['checkRtorrent: failed to apply upload throttle']], [$rows[2][0], $rows[2][1]]);
        $this->assertStringContainsString('failed to apply upload throttle', $rows[2][2]);
    }

    /** The executor script is refreshed from the skeleton in the account's own regular file; a link or second name is left alone. */
    public function testExecutorRefreshReplacesOnlyAnAccountsOwnRegularFile(): void
    {
        $user = $this->pmssCurrentOwner();
        $base = $this->pmssMakeTempDir('pmss-executor-refresh-');
        $this->pmssWriteFile($base.'/skel/.rtorrentExecute.php', "<?php // new\n");
        $outside = $this->pmssWriteFile($base.'/outside', "<?php // outside\n");
        $homes = array('stale' => $base.'/stale', 'symlink' => $base.'/symlink', 'second name' => $base.'/second');
        $this->pmssWriteFile($homes['stale'].'/.rtorrentExecute.php', "<?php // old\n");
        chmod($homes['stale'].'/.rtorrentExecute.php', 0750);
        $this->pmssEnsureDir($homes['symlink']);
        $this->pmssEnsureDir($homes['second name']);
        $this->assertTrue(symlink($outside, $homes['symlink'].'/.rtorrentExecute.php'));
        $this->assertTrue(link($outside, $homes['second name'].'/.rtorrentExecute.php'));

        $this->pmssRunInlinePhp('require_once '.var_export($this->pmssRepoPath('scripts/lib/rtorrent/watchdog.php'), true).';'
            .' foreach (json_decode(getenv("HOMES"), true) as $home) pmssCheckRtorrentRefreshExecutorFromSkel(getenv("ACCOUNT"), $home, false);',
            array('PMSS_SKEL_DIR' => $base.'/skel', 'PMSS_HOME_DIR' => $base, 'ACCOUNT' => $user, 'HOMES' => json_encode(array_values($homes))), '2>&1');

        $this->assertSame("<?php // new\n", file_get_contents($homes['stale'].'/.rtorrentExecute.php'));
        $this->assertSame(0750, fileperms($homes['stale'].'/.rtorrentExecute.php') & 0777);
        $this->assertSame("<?php // outside\n", file_get_contents($outside));
        $this->assertTrue(is_link($homes['symlink'].'/.rtorrentExecute.php'));
        $this->assertSame(2, stat($outside)['nlink']);
    }

    /** A parked account is killed hard first; an account that opted out is stopped gently, repaired and never started. */
    public function testRtorrentDisableMarkerSkipsUserAndStaysStopped(): void
    {
        // GH#470 per-user opt-out: `.rtorrentDisable` marker (a file or a link) => stop and stay stopped.
        $source = $this->pmssReadRepoFile('scripts/cron/checkRtorrent.php');
        $source = str_replace('__DIR__', var_export($this->pmssRepoPath('scripts/cron'), true), substr($source, strpos($source, '<?php') + 5));
        $script = <<<'PHP'
namespace RtorrentWatchdogFixture;
if (!defined('SIGKILL')) define('SIGKILL', 9);
if (!defined('SIGTERM')) define('SIGTERM', 15);
$GLOBALS['events'] = []; $GLOBALS['states'] = json_decode(getenv('FIXTURE_STATES'), true);
function pmssCliArgvDebugSplit($argv) { return [false]; }
function pmssCronLockAcquire(...$a) { return true; }
function pmssListManagedUsersResult($script) { return ['exitCode' => 0, 'users' => array_keys($GLOBALS['states'])]; }
function pmssDirEnsureExists(...$a) { return true; }
function pmssCheckRtorrentLog(...$a) {}
function pmssCheckRtorrentLogBoth(...$a) {}
function pmssCheckRtorrentPublishChangedConfigReport(...$a) {}
function is_dir($path) { return isset($GLOBALS['states'][basename($path)]); }
function is_link($path) { return basename($path) === '.rtorrentDisable' && ($GLOBALS['states'][basename(dirname($path))]['disable'] ?? '') === 'link'; }
function is_file($path) {
    $state = $GLOBALS['states'][basename(dirname($path))] ?? [];
    return basename($path) === '.rtorrentDisable' ? ($state['disable'] ?? '') === 'file' : (bool) ($state['rc'] ?? false);
}
function pmssUserServicesParked($user) { return !empty($GLOBALS['states'][$user]['parked']); }
function rtorrentProcessKillManagedPids($user, $signal) { $GLOBALS['events'][] = [$user, $signal === SIGKILL ? 'kill' : 'term']; return 0; }
function pmssCheckRtorrentOptOutRepair($user, ...$a) { $GLOBALS['events'][] = [$user, 'opt-out repair']; return 'healthy'; }
function pmssUserWatchdogBackoffActive($user, $service) { $GLOBALS['events'][] = [$user, 'start logic']; return true; }
function pmssCheckRtorrentRecoverMissingConfig($user, ...$a) { $GLOBALS['events'][] = [$user, 'start logic']; return false; }
PHP;
        $script .= 'eval('.var_export('namespace RtorrentWatchdogFixture;'.$source, true).'); echo json_encode($GLOBALS["events"]);';
        $states = ['parked' => ['parked' => true, 'disable' => 'file'], 'filemark' => ['disable' => 'file', 'rc' => true], 'linkmark' => ['disable' => 'link'],
            'norc' => ['rc' => false], 'plain' => ['rc' => true]];
        $events = $this->pmssRunInlinePhpJson($script, ['FIXTURE_STATES' => json_encode($states)]);
        $this->assertSame([['parked', 'kill'], ['filemark', 'term'], ['filemark', 'opt-out repair'], ['linkmark', 'term'], ['linkmark', 'opt-out repair'],
            ['norc', 'start logic'], ['plain', 'start logic']], $events,
            'a parked account is killed whatever else it holds, an opted-out one is stopped and repaired only, the rest reach the start logic');
    }
}
