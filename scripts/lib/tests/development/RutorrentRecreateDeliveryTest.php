<?php
/** Verify version-gated Recreate files behavior and guarded, repeatable account delivery. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/update/users.php';
require_once __DIR__.'/../fixtures/NodeBrowserTrait.php';

class RutorrentRecreateDeliveryTest extends TestCase
{
    use NodeBrowserTrait;

    public function testAccountWebuiGetsOneReplacementAndStaysStableOnRerun(): void
    {
        $this->maintainedScript();
    }

    public function testRecreateUsesRecheckOnlyFromVersion016(): void
    {
        $actions = $this->pmssNodeRunJson($this->pmssNodeJqueryStandIn()
            .'const script = '.json_encode($this->maintainedScript()).';'.<<<'JS'
global.$ = $;
global.document = {};
global.window = {location: {href: '/rutorrent/'}};
global.theUILang = {};
global.theFormatter = {};
global.dxSTable = function () {};
global.rSpeedGraph = function () {};
global.Timer = function () {};
['TYPE_STRING', 'TYPE_NUMBER', 'TYPE_PROGRESS', 'TYPE_PEERS', 'TYPE_SEEDS', 'ALIGN_RIGHT'].forEach(function (name) {
    global[name] = 0;
});
// Load the full maintained WebUI, leaving document.ready dormant in the page stand-in.
vm.runInThisContext(script);
const calls = [];
theWebUI.perform = function (command) {calls.push(command);};
[0x908, 0xfff, 0x1000, 0x1019, 0x1100].forEach(function (version) {
    theWebUI.systemInfo = {rTorrent: {iVersion: version}};
    theWebUI.recreate();
});
console.log(JSON.stringify(calls));
JS
        );
        $this->assertSame(['createqueued', 'createqueued', 'recheck', 'recheck', 'recheck'], $actions);
    }

    public function testMissingSymlinkedAndAnchorlessCopiesAreUntouched(): void
    {
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-recreate-safe-', 'fixtur01', 'www/rutorrent/js');
        $path = $home.'/www/rutorrent/js/webui.js';
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertFalse(file_exists($path));
        $outside = $this->pmssWriteRelativeFile($this->pmssMakeTempDir('pmss-recreate-outside-'), 'webui.js',
            $this->pmssReadRepoFile('etc/skel/www/rutorrent/js/webui.js'));
        $original = file_get_contents($outside);
        symlink($outside, $path);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertTrue(is_link($path));
        $this->assertSame($original, file_get_contents($outside));
        unlink($path);
        // An account copy of the complete WebUI without the exact anchor remains its owner's choice.
        $custom = str_replace('this.perform("createqueued");', 'this.perform("recheck");', $original);
        $this->pmssWriteFile($path, $custom);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertSame($custom, file_get_contents($path));
    }

    /** Apply the production writer twice to the skeleton and check the complete output and metadata. */
    private function maintainedScript(): string
    {
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-recreate-home-', 'fixtur01', 'www/rutorrent/js');
        $source = $this->pmssReadRepoFile('etc/skel/www/rutorrent/js/webui.js');
        $path = $this->pmssWriteRelativeFile($home, 'www/rutorrent/js/webui.js', $source);
        chmod($path, 0640);
        $replacement = 'this.perform(theWebUI.systemInfo.rTorrent.iVersion >= 0x1000 ? "recheck" : "createqueued");';
        $expected = str_replace('this.perform("createqueued");', $replacement, $source);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $first = file_get_contents($path);
        $this->assertSame($expected, $first);
        $this->assertSame(1, substr_count($first, $replacement));
        clearstatcache(true, $path);
        $metadata = stat($path);
        $this->assertSame(0640, $metadata['mode'] & 0777);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        clearstatcache(true, $path);
        $this->assertSame($expected, file_get_contents($path));
        $this->assertSame($metadata['ino'], stat($path)['ino']);
        return $first;
    }
}
