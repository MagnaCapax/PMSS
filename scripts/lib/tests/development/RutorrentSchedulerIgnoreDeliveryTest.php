<?php
/** Run the scheduler's maintained browser stub and verify guarded, repeatable account delivery. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/RutorrentMaintenanceTestCase.php';
require_once __DIR__.'/../fixtures/NodeBrowserTrait.php';

class RutorrentSchedulerIgnoreDeliveryTest extends RutorrentMaintenanceTestCase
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
        $custom = "rTorrentStub.prototype.schignore = function() { /* account customization */ };\n";
        $this->pmssAssertRutorrentFileMutationGuards('pmss-scheduler-', 'www/rutorrent/plugins/scheduler/init.js', $custom, $custom);
    }

    /** Apply the production writer to the shipped stub, preserving permissions and the second-run inode. */
    private function maintainedScript(): string
    {
        return $this->pmssRutorrentMaintainedScript('pmss-scheduler-home-', 'www/rutorrent/plugins/scheduler/init.js');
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
