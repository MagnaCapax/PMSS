<?php
/** Verify version-gated Recreate files behavior and guarded, repeatable account delivery. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/RutorrentMaintenanceTestCase.php';
require_once __DIR__.'/../fixtures/NodeBrowserTrait.php';

class RutorrentRecreateDeliveryTest extends RutorrentMaintenanceTestCase
{
    use NodeBrowserTrait;

    public function testAccountWebuiGetsOneReplacementAndStaysStableOnRerun(): void
    {
        $this->maintainedScript();
    }

    public function testRecreateUsesRecheckOnlyFromVersion016(): void
    {
        $this->assertSame(['createqueued', 'createqueued', 'recheck', 'recheck', 'recheck'],
            $this->pmssNodeRunJson($this->pmssNodeJqueryStandIn()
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
        ));
    }

    public function testMissingSymlinkedAndAnchorlessCopiesAreUntouched(): void
    {
        $original = $this->pmssReadRepoFile('etc/skel/www/rutorrent/js/webui.js');
        // An account copy of the complete WebUI without the exact anchor remains its owner's choice.
        $custom = str_replace('this.perform("createqueued");', 'this.perform("recheck");', $original);
        $this->pmssAssertRutorrentFileMutationGuards('pmss-recreate-', 'www/rutorrent/js/webui.js', $original, $custom);
    }

    /** Apply the production writer twice to the skeleton and check the complete output and metadata. */
    private function maintainedScript(): string
    {
        $source = $this->pmssReadRepoFile('etc/skel/www/rutorrent/js/webui.js');
        $replacement = 'this.perform(theWebUI.systemInfo.rTorrent.iVersion >= 0x1000 ? "recheck" : "createqueued");';
        $expected = str_replace('this.perform("createqueued");', $replacement, $source);
        $first = $this->pmssRutorrentMaintainedScript('pmss-recreate-home-', 'www/rutorrent/js/webui.js', $source, $expected);
        $this->assertSame(1, substr_count($first, $replacement));
        return $first;
    }
}
