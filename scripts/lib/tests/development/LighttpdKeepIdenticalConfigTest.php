<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';

/** The main config is skipped only when it already is the exact managed file, and the retry asks the renderer for that (ADR 0407). */
class LighttpdKeepIdenticalConfigTest extends EntrypointFixtureTestCase
{
    /** Real files, owner and group those of this process (a root-owned file cannot exist in an unprivileged suite). */
    public function testPublishedMeansTheExactSingleFileOfTheExpectedOwnerGroupAndMode(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-config-published-');
        $config = "server.port = 31234\n# fixture\n";
        foreach (['exact' => [$config, 0644], 'other' => ["server.port = 31235\n# fixture\n", 0644], 'longer' => [$config.'x', 0644],
            'shorter' => [substr($config, 0, -1), 0644], 'private' => [$config, 0600], 'group-writable' => [$config, 0664],
            'setgid' => [$config, 02644], 'empty' => ['', 0644]] as $name => [$content, $mode]) {
            $this->pmssWriteFile($dir.'/'.$name, $content);
            chmod($dir.'/'.$name, $mode);
        }
        $this->pmssCreateSymlinkOrSkip($dir.'/exact', $dir.'/link');
        $this->assertTrue(link($dir.'/exact', $dir.'/hard'));
        mkdir($dir.'/directory');
        $script = $this->pmssLibraryFixture('PublishedConfigFixture', 'scripts/lib/lighttpd/userConfigApply.php', '')
            .'$dir = '.var_export($dir, true).'; $config = '.var_export($config, true).'; $uid = \posix_getuid(); $gid = \posix_getgid();'
            .\pmssTestingJsonReportSource('foreach (["exact", "other", "longer", "shorter", "private", "group-writable", "setgid", "empty", "link", "hard", "directory", "missing"] as $name) {'
            .' $out[$name] = pmssLighttpdConfigPublished($dir."/".$name, $config, $uid, $gid); }'
            .'$out["foreign owner"] = pmssLighttpdConfigPublished($dir."/exact", $config, $uid + 1, $gid);'
            .'$out["foreign group"] = pmssLighttpdConfigPublished($dir."/exact", $config, $uid, $gid + 1);'
            .'$out["relative"] = pmssLighttpdConfigPublished("exact", $config, $uid, $gid);', '$out', '$out = [];');
        // After the hard link is made the exact file has two links, so it is refused as well: drop it to test the plain case.
        $this->assertSame(false, $this->pmssRunInlinePhpJson($script)['exact'], 'a file with a second hard link is never the managed file');
        unlink($dir.'/hard');
        $result = $this->pmssRunInlinePhpJson($script);
        $expected = array_fill_keys(array_keys($result), false);
        $expected['exact'] = true;
        $this->assertSame($expected, $result);
    }

    /** The watchdog flag reaches the renderer's command line only when asked for, and the two flags combine. */
    public function testRefreshCommandCarriesKeepIdenticalOnlyWhenAsked(): void
    {
        $this->assertSame(["/scripts/util/userConfigLighttpd.php 'fixtur01'", "/scripts/util/userConfigLighttpd.php '--strict' 'fixtur01'",
            "/scripts/util/userConfigLighttpd.php '--keep-identical' 'fixtur01'", "/scripts/util/userConfigLighttpd.php '--strict' '--keep-identical' 'fixtur01'"],
            $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('KeepIdenticalCommandFixture', 'scripts/lib/lighttpd/watchdogConfig.php',
            'function pmssUserWatchdogCommandRun($command, $seconds, $user, $service) { return ["rc" => 0, "timed_out" => false, "command" => $command, "seconds" => $seconds]; }'
            .'function pmssBuildCommand($script, array $arguments) { return $script." ".implode(" ", array_map("escapeshellarg", $arguments)); }')
            .'echo json_encode([pmssLighttpdWatchdogConfigRefresh("fixtur01")["command"], pmssLighttpdWatchdogConfigRefresh("fixtur01", true)["command"],'
            .' pmssLighttpdWatchdogConfigRefresh("fixtur01", false, true)["command"], pmssLighttpdWatchdogConfigRefresh("fixtur01", true, true)["command"]]);'));
    }

    /** Exercise the toggle stage's default callback and the real bounded refresh command, without launching a renderer. */
    public function testToggleStageDefaultRefreshCarriesBothStrictAndKeepIdentical(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-toggle-render-');
        $setup = <<<'PHP'
function pmssLighttpdPanelSessionMagnetModuleLoadable($paths) { return true; }
function pmssUserWatchdogCommandRun($command, $seconds, $user, $service) {
    $GLOBALS['commands'][] = [$command, $seconds, $user, $service];
    return ['rc' => $GLOBALS['rc'], 'timed_out' => false];
}
PHP;
        $script = $this->pmssLibraryFixture('ToggleRenderCommandFixture',
            ['scripts/lib/user/toggleApp.php', 'scripts/lib/lighttpd/watchdogConfig.php'], $setup);
        $script .= '$store = new \\UserConfigStore('.var_export($dir.'/config', true).');'
            .'$store->set("fixtur01", ["ramMiB" => 512, "rtorrentPort" => 5000, "quota" => 5, "quotaBurst" => 6]);'
            .'$GLOBALS["commands"] = []; $out = [];'
            .'foreach ([0, 1] as $rc) { $GLOBALS["rc"] = $rc; $store->setValue("fixtur01", "panelSessionLogin", false);'
            .' $out[] = [pmssToggleAppSessionLoginEnsure("fixtur01", ["bearerAuthorization" => true], $store),'
            .' \\pmssUserPanelSessionLoginEnabled("fixtur01", $store)]; }'
            .'echo json_encode([$out, $GLOBALS["commands"]]);';
        $command = ["/scripts/util/userConfigLighttpd.php '--strict' '--keep-identical' 'fixtur01'", 60, 'fixtur01', 'lighttpd'];
        $this->assertSame([[[true, true], [false, false]], [$command, $command]],
            $this->pmssRunInlinePhpJson($script, ['PMSS_RUNTIME_LOCK_DIR' => $dir.'/locks']));
    }
}
