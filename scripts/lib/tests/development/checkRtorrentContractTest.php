<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

class checkRtorrentContractTest extends LibraryFixtureTestCase
{
    /** The upload cap is sent to rTorrent only when one is configured; a refusal is reported. */
    public function testScgiThrottleCallRequiresConfiguredThrottleAndKeepsHealthyLogOutsideGuard(): void
    {
        $stubs = 'function pmssReadTorrentThrottle($user) { return $GLOBALS["throttle"]; }'
            .' function rtorrentScgiCall($socket, $method, $args, $timeout) { $GLOBALS["calls"][] = [$socket, $method, $args]; return $GLOBALS["accepted"] ? "ok" : false; }'
            .' function pmssUserLog($user, $message) { $GLOBALS["userLog"][] = $message; }';
        $run = '$rows = []; foreach ([[null, true], [250, true], [250, false]] as [$GLOBALS["throttle"], $GLOBALS["accepted"]]) {'
            .' $GLOBALS["calls"] = []; $GLOBALS["userLog"] = []; ob_start(); pmssCheckRtorrentApplyThrottle("fixtur01", "/socket", true);'
            .' $rows[] = [$GLOBALS["calls"], $GLOBALS["userLog"], ob_get_clean()]; } echo json_encode($rows);';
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

    public function testRtorrentDisableMarkerSkipsUserAndStaysStopped(): void
    {
        // GH#470 per-user opt-out: `.rtorrentDisable` marker => stop and stay stopped.
        // The disable check must sit AFTER the suspended-user block (a disabled user is not
        // suspended) and BEFORE the .rtorrent.rc / start logic, and it must `continue`.
        $this->pmssAssertRepoFileContract('scripts/cron/checkRtorrent.php', [
            'required' => [
                "if (is_link(\$home.'/.rtorrentDisable') || is_file(\$home.'/.rtorrentDisable')) {",
                'rtorrent disabled by user (.rtorrentDisable)',
            ],
            'ordered' => [[
                'needles' => [
                    'if (pmssUserServicesParked($user)) {',
                    "if (is_link(\$home.'/.rtorrentDisable') || is_file(\$home.'/.rtorrentDisable')) {",
                    "if (!is_file(\$home.'/.rtorrent.rc')) {",
                ],
                'missingPrefix' => 'checkRtorrent .rtorrentDisable skip misordered: ',
            ]],
        ]);
    }
}
