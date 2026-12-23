<?php
/** Run the scheduler's maintained browser stub and verify guarded, repeatable account delivery. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/update/users.php';
require_once __DIR__.'/../fixtures/NodeBrowserTrait.php';

class RutorrentSchedulerIgnoreDeliveryTest extends TestCase
{
    use NodeBrowserTrait;

    public function testModernBrowserPostsBothJoinedFieldsWithoutBuildingRpc(): void
    {
        foreach ([0x1000, 0x1010] as $version) {
            $stub = $this->browser($this->maintainedScript(), $version);
            $this->assertSame([], $stub['commands']);
            $this->assertSame('../rutorrentSchedulerIgnore.php', $stub['mountPoint']);
            $this->assertSame('application/x-www-form-urlencoded', $stub['contentType']);
            $this->assertSame('json', $stub['dataType']);
            parse_str($stub['content'], $fields);
            $this->assertSame(['on' => str_repeat('a', 40).','.str_repeat('c', 40), 'off' => str_repeat('b', 40)], $fields);
        }
    }

    public function testLegacyBrowserStillBuildsTodaysCommands(): void
    {
        $script = $this->maintainedScript();
        $expected = [];
        foreach (['a' => '1', 'b' => '', 'c' => '1'] as $letter => $flag) {
            $hash = str_repeat($letter, 40);
            if ($letter !== 'b') $expected[] = ['d.stop', [['string', $hash]]];
            $expected[] = ['d.set_throttle_name', [['string', $hash], ['string', $flag === '' ? '' : 'NULL']]];
            if ($letter !== 'b') $expected[] = ['d.start', [['string', $hash]]];
            $expected[] = ['d.set_custom', [['string', $hash], ['string', 'sch_ignore'], ['string', $flag]]];
        }
        $this->assertSame($expected, $this->browser($script, 0x908)['commands']);
    }

    public function testHandEditedMissingAndSymlinkedStubsAreUntouched(): void
    {
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-scheduler-safe-', 'fixtur01', 'www/rutorrent/plugins/scheduler');
        $path = $home.'/www/rutorrent/plugins/scheduler/init.js';
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertFalse(file_exists($path));
        $custom = "rTorrentStub.prototype.schignore = function() { /* account customization */ };\n";
        $outside = $this->pmssWriteRelativeFile($this->pmssMakeTempDir('pmss-scheduler-outside-'), 'init.js', $custom);
        symlink($outside, $path);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertTrue(is_link($path));
        $this->assertSame($custom, file_get_contents($outside));
        unlink($path);
        $this->pmssWriteFile($path, $custom);
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertSame($custom, file_get_contents($path));
    }

    /** Apply the production writer to the shipped stub, preserving permissions and the second-run inode. */
    private function maintainedScript(): string
    {
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-scheduler-home-', 'fixtur01', 'www/rutorrent/plugins/scheduler');
        $path = $this->pmssWriteRelativeFile($home, 'www/rutorrent/plugins/scheduler/init.js',
            $this->pmssReadRepoFile('etc/skel/www/rutorrent/plugins/scheduler/init.js'));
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

    /** Execute the complete shipped plugin script; spies record only the RPC commands it builds. */
    private function browser(string $script, int $version): array
    {
        return $this->pmssNodeRunJson('const vm = require("vm"); const script = '.json_encode($script).';'
            .'global.theWebUI = { systemInfo: {rTorrent: {iVersion: '.$version.'}}, torrents: {} };'.<<<'JS'
global.theUILang = {Seeding: 'seeding', Downloading: 'downloading'};
global.plugin = {loadLang: function () {}, canChangeMenu: function () {return true;}, canChangeOptions: function () {return false;}};
global.rTorrentStub = function () {this.commands = [];};
global.rXMLRPCCommand = function (command) {
    this.command = command; this.parameters = [];
    this.addParameter = function (type, value) {this.parameters.push([type, value]);};
};
vm.runInThisContext(script);
const stub = new rTorrentStub();
stub.hashes = ['a'.repeat(40), 'b'.repeat(40), 'c'.repeat(40)];
stub.ss = ['1', '', '1'];
stub.hashes.forEach(function (hash, i) {theWebUI.torrents[hash] = {status: ['seeding', 'paused', 'downloading'][i]};});
stub.schignore();
stub.commands = stub.commands.map(function (command) {return [command.command, command.parameters];});
console.log(JSON.stringify(stub));
JS
        );
    }
}
