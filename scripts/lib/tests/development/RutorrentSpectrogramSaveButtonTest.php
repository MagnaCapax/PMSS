<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/update/users.php';
require_once __DIR__.'/../fixtures/NodeBrowserTrait.php';

/**
 * The spectrogram plugin prepends its own Save button to the shared task console. The task plugin only
 * notifies the requesting plugin, so a spectrogram button left visible shows up as a second, inert Save
 * in every other console. The button must start hidden, in the skeleton and in existing accounts' copies.
 */
class RutorrentSpectrogramSaveButtonTest extends TestCase
{
    use NodeBrowserTrait;

    private const HIDE = "\$('.soxplay').hide();";

    /** The plugin script as shipped before the fix, ending in the init sequence of onLangLoaded. */
    private const LEGACY_INIT = "plugin.onLangLoaded = function()\n{\n\t\t\$(\"#soxsave\").click( function()\n\t\t{\n\t\t\t\$('#soxgetimg').submit();\n\t\t});\n\t\tplugin.markLoaded();\n\t}\n}\n";

    /** The plugin script, run in node against a page stand-in: its start-up creates the Save button, hides it, and only then reports itself loaded. */
    public function testSkeletonHidesTheSaveButtonBeforeMarkingTheSpectrogramPluginLoaded(): void
    {
        $script = $this->pmssReadRepoFile('etc/skel/www/rutorrent/plugins/spectrogram/init.js');
        $events = $this->pmssNodeRunJson($this->pmssNodeJqueryStandIn().'const SCRIPT = '.json_encode($script).';'.<<<'JS'

global.document = { body: {} };
global.window = {};
global.theUILang = { exSave: 'Save' };
global.thePlugins = { get: function () { return { allStuffLoaded: true }; } };
global.plugin = { enabled: true, loadMainCSS: function () {}, loadLang: function () {}, canChangeMenu: function () { return false; },
    markLoaded: function () { events.push('plugin.markLoaded()'); } };
global.$ = $;
vm.runInThisContext(SCRIPT);
plugin.langLoaded();
console.log(JSON.stringify(events));
JS
        );
        $created = array_keys(array_filter($events, static function (string $event): bool { return strpos($event, "id='soxsave'") !== false; }));
        $hidden = array_keys($events, '$(.soxplay).hide()', true);
        $loaded = array_keys($events, 'plugin.markLoaded()', true);
        $this->assertSame(1, count($created), implode("\n", $events));
        $this->assertSame(1, count($hidden), implode("\n", $events));
        $this->assertSame(1, count($loaded), implode("\n", $events));
        $this->assertTrue($created[0] < $hidden[0] && $hidden[0] < $loaded[0], 'the button is created, then hidden, then the plugin reports itself loaded: '.implode("\n", $events));
    }

    public function testExistingAccountCopyGetsTheHideOnceAndStaysStableOnRerun(): void
    {
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-root-', 'dummy', 'www/rutorrent/plugins/spectrogram');
        $path = $this->pmssWriteRelativeFile($home, 'www/rutorrent/plugins/spectrogram/init.js', self::LEGACY_INIT);

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $first = (string) file_get_contents($path);
        $this->assertEquals(1, substr_count($first, self::HIDE));
        $this->assertTrue(strpos($first, self::HIDE) < strpos($first, 'plugin.markLoaded();'));

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertSame($first, (string) file_get_contents($path), 'A second run must not change a patched copy');
    }

    public function testAccountCopyWithoutTheAnchorIsLeftAlone(): void
    {
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-root-', 'dummy', 'www/rutorrent/plugins/spectrogram');
        $custom = "// customer edited\nplugin.loaded();\n";
        $path = $this->pmssWriteRelativeFile($home, 'www/rutorrent/plugins/spectrogram/init.js', $custom);

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertSame($custom, (string) file_get_contents($path));
    }
}
