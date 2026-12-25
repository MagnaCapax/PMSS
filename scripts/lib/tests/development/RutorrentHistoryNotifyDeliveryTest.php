<?php
/** Exercise maintained Pushbullet menus and stubs, including repeatable guarded account delivery. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/update/users.php';
require_once __DIR__.'/../fixtures/NodeBrowserTrait.php';

class RutorrentHistoryNotifyDeliveryTest extends TestCase
{
    use NodeBrowserTrait;

    public function testMenusPostTheLabelledValueToEveryHashOnBothVersions(): void
    {
        $rows = $this->browser($this->maintainedScript());
        $this->assertSame(8, count($rows));
        foreach ($rows as $row) {
            $this->assertSame([], $row['commands']);
            $this->assertSame('../rutorrentHistoryNotify.php', $row['mountPoint']);
            $this->assertSame('POST', $row['method']);
            $this->assertSame('application/x-www-form-urlencoded', $row['contentType']);
            $this->assertSame('json', $row['dataType']);
            parse_str($row['content'], $fields);
            $hashes = array_slice([str_repeat('a', 40), str_repeat('b', 40), str_repeat('c', 40)], 0, $row['size']);
            $this->assertSame(['v' => $row['label'] === 'on' ? '' : '1', 'hashes' => implode(',', $hashes)], $fields);
            if ($row['size'] === 1) $this->assertSame([true, true], $row['menuAfterReadback']);
        }
    }

    public function testHandEditedMissingAndSymlinkedStubsAreUntouched(): void
    {
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-history-safe-', 'fixtur01', 'www/rutorrent/plugins/history');
        $path = $home.'/www/rutorrent/plugins/history/init.js';
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertFalse(file_exists($path));
        $custom = "rTorrentStub.prototype.setpushbullet = function() { /* account customization */ };\n";
        $outside = $this->pmssWriteRelativeFile($this->pmssMakeTempDir('pmss-history-outside-'), 'init.js', $custom);
        symlink($outside, $path);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertTrue(is_link($path));
        $this->assertSame($custom, file_get_contents($outside));
        unlink($path);
        $this->pmssWriteFile($path, $custom);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertSame($custom, file_get_contents($path));
    }

    /** The production writer preserves metadata and leaves the second run's inode unchanged. */
    private function maintainedScript(): string
    {
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-history-home-', 'fixtur01', 'www/rutorrent/plugins/history');
        $path = $this->pmssWriteRelativeFile($home, 'www/rutorrent/plugins/history/init.js',
            $this->pmssReadRepoFile('etc/skel/www/rutorrent/plugins/history/init.js'));
        chmod($path, 0640);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $first = file_get_contents($path);
        clearstatcache(true, $path);
        $metadata = stat($path);
        $this->assertSame(0640, $metadata['mode'] & 0777);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        clearstatcache(true, $path);
        $this->assertSame($first, file_get_contents($path));
        $this->assertSame($metadata['ino'], stat($path)['ino']);
        return $first;
    }

    /** Run the shipped RPC constructor and complete plugin, then invoke the actual menu actions. */
    private function browser(string $script): array
    {
        return $this->pmssNodeRunJson($this->pmssNodeJqueryStandIn()
            .'global.$ = $; global.document = {}; global.$type = function (v) {return typeof v;};'
            .'global.theURLs = {XMLRPCMountPoint: "RPC2"};'
            .'vm.runInThisContext('.json_encode($this->pmssReadRepoFile('etc/skel/www/rutorrent/js/rtorrent.js')).');'
            .'global.historyScript = '.json_encode($script).';'.<<<'JS'
global.theUILang = {turnNotifyOn: 'on', turnNotifyOff: 'off', peerAdd: 'peer'};
global.CMENU_CHILD = 1;
let menu, hashes, last;
global.theContextMenu = {get: function () {return {};}, add: function (parent, entry) {menu = entry[2];}};
const rows = [];
[0x908, 0x1010].forEach(function (version) {
    [1, 3].forEach(function (size) {
        ['on', 'off'].forEach(function (label) {
            hashes = ['a'.repeat(40), 'b'.repeat(40), 'c'.repeat(40)].slice(0, size);
            global.theWebUI = {
                systemInfo: {rTorrent: {iVersion: version}}, torrents: {}, history: {pushbullet_enabled: true},
                createMenu: function () {}, getTable: function () {return {selCount: size};},
                perform: function (action) {
                    last = new rTorrentStub('?action=' + action + hashes.map(function (hash) {return '&hash=' + hash;}).join(''));
                }
            };
            global.plugin = {
                enabled: true, allStuffLoaded: true, loadLang: function () {},
                canChangeMenu: function () {return true;}, canChangeOptions: function () {return false;},
                canChangeTabs: function () {return false;}, canChangeColumns: function () {return false;}
            };
            hashes.forEach(function (hash) {theWebUI.torrents[hash] = {pushbullet: label === 'on' ? '1' : ''};});
            vm.runInThisContext(historyScript);
            theWebUI.createMenu({}, hashes[0]);
            vm.runInThisContext(menu.filter(function (entry) {return entry[0] === label;})[0][1]);
            const fields = new URLSearchParams(last.content);
            hashes.forEach(function (hash) {theWebUI.torrents[hash].pushbullet = fields.get('v');});
            theWebUI.createMenu({}, hashes[0]);
            const after = menu.map(function (entry) {return label === entry[0] ? entry[1] === null : typeof entry[1] === 'string';});
            rows.push(Object.assign({size: size, label: label, menuAfterReadback: after}, last));
        });
    });
});
console.log(JSON.stringify(rows));
JS
        );
    }
}
