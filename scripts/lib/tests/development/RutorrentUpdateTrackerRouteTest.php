<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/users.php';

/** "Update tracker" reaches rTorrent 0.16 through a fixed trusted handler, never a client-named method. */
class RutorrentUpdateTrackerRouteTest extends TestCase
{
    private const ACTION = 'etc/skel/www/rutorrent/plugins/httprpc/action.php';
    private const INIT = 'etc/skel/www/rutorrent/plugins/httprpc/init.js';

    /** The two delivery edits for existing accounts, keyed by the file they change. */
    private function trackerPatches(): array
    {
        $found = [];
        foreach (\pmssUserRutorrentRpcUpdateTrackerPatches() as [$path, $legacy, $patched]) {
            $found[$path] = [$legacy, $patched];
        }
        return $found;
    }

    /**
     * Run the real handler against a recording stand-in for the XML-RPC layer.
     *
     * @return array{sent: array, trusted: array, output: string}
     */
    private function runUpdateTrackerHandler(string $post): array
    {
        $fixture = $this->pmssMakeTempDir('pmss-httprpc-action-');
        $this->pmssWriteFile($fixture.'/plugins/httprpc/action.php', $this->pmssReadRepoFile(self::ACTION));
        $this->pmssWriteFile($fixture.'/plugins/httprpc/rpccache.php', '<?php');
        $this->pmssWriteFile($fixture.'/php/xmlrpc.php', <<<'PHP'
<?php
$sent = [];
$trustedFlags = [];
class rXMLRPCCommand { public $name; public $params; function __construct($name, $params = null) { $this->name = $name; $this->params = $params; }
    function addParameters($p) {} function addParameter($p) {} }
class rXMLRPCRequest { public $val = ['done']; public $fault = false;
    function __construct($commands = null) {}
    function addCommand($command) { $GLOBALS['sent'][] = [$command->name, $command->params]; }
    function getCommandsCount() { return count($GLOBALS['sent']); }
    function success($trusted) { $GLOBALS['trustedFlags'][] = $trusted; return true; }
    static function send($data, $trusted) { $GLOBALS['sent'][] = ['raw', $data, $trusted]; return ''; } }
class rTorrentSettings { public $iVersion = 0x1000; public $apiVersion = 4; static function get() { static $s; return $s ?: $s = new self(); } }
function getCmd($c) { return $c; }
function cachedEcho($content, $type) { echo $content; }
function safe_json_encode($value) { return json_encode($value); }
PHP);
        $script = 'chdir('.var_export($fixture.'/plugins/httprpc', true).'); $HTTP_RAW_POST_DATA = '.var_export($post, true).';'
            .' ob_start(); include "action.php"; $output = ob_get_clean();'
            .' echo json_encode(["sent" => $sent, "trusted" => $trustedFlags, "output" => $output]);';
        return $this->pmssRunInlinePhpJson($script);
    }

    /** The mode sends the one fixed command for each submitted torrent, on the trusted connection, whatever else the request carries. */
    public function testHandlerSendsOnlyTheFixedCommandThroughTheTrustedCall(): void
    {
        foreach (['mode=updatetracker&hash=H1', 'mode=updatetracker&hash=H1&cmd=system.shell&v=x&s=y'] as $post) {
            $run = $this->runUpdateTrackerHandler($post);
            $this->assertSame([['d.tracker_announce', 'H1']], $run['sent'], $post);
            $this->assertSame([true], $run['trusted'], $post);
            $this->assertSame('["done"]', $run['output'], $post);
        }
    }

    public function testBrowserStubUsesTheModeAndKeepsTheFallbackNameEqual(): void
    {
        $init = $this->pmssReadRepoFile(self::INIT);
        $this->assertOrderedStrings([
            'plugin.origupdatetracker = rTorrentStub.prototype.updateTracker;',
            'rTorrentStub.prototype.updateTracker = function()',
            'this.getCommon("updatetracker");',
        ], $init);
        // getCommon() falls back to plugin["orig"+cmd]: the stored name must be exactly orig + mode.
        $this->assertStringContainsString('plugin["orig"+cmd].call(this);', $init);
        $this->assertStringNotContainsString('origupdateTracker', $init);
    }

    /** One account's upgrade must leave another account's customised copy alone and name no second trusted tracker command. */
    public function testUpgradeTouchesOnlyTheAccountBeingUpdated(): void
    {
        $updated = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-tracker-', 'dummy', 'www/rutorrent/plugins/httprpc');
        // Both accounts live under the one tracked home root, as on a host.
        $other = dirname($updated).'/other';
        $this->pmssEnsureDir($other.'/www/rutorrent/plugins/httprpc', 0755);
        [$legacy, $patched] = $this->trackerPatches()['plugins/httprpc/action.php'];
        $legacyFile = str_replace($patched, $legacy, $this->pmssReadRepoFile(self::ACTION));
        $this->pmssWriteRelativeFile($updated, 'www/rutorrent/plugins/httprpc/action.php', $legacyFile);
        $custom = "<?php // customised copy without the Remove handler anchor\n";
        $this->pmssWriteRelativeFile($other, 'www/rutorrent/plugins/httprpc/action.php', $custom);

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $updated]);

        $this->assertStringContainsString('case "updatetracker"', file_get_contents($updated.'/www/rutorrent/plugins/httprpc/action.php'));
        $this->assertSame($custom, file_get_contents($other.'/www/rutorrent/plugins/httprpc/action.php'));
    }

    /** The mode string is matched exactly: a differently cased or client-extended mode reaches only the untrusted raw branch; every hash is announced. */
    public function testOnlyTheExactModeIsTrustedAndSendsEveryHashThroughTheSharedHelper(): void
    {
        $run = $this->runUpdateTrackerHandler('mode=updatetracker&hash=H1&hash=H2&hash=H3');
        $this->assertSame([['d.tracker_announce', 'H1'], ['d.tracker_announce', 'H2'], ['d.tracker_announce', 'H3']], $run['sent']);
        $this->assertSame([['d.tracker_announce', 'H1']], $this->runUpdateTrackerHandler('mode=updatetracker&hash=H1')['sent']);
        // With no hash submitted nothing is sent: the handler holds no hash of its own.
        $this->assertSame([], $this->runUpdateTrackerHandler('mode=updatetracker')['sent']);
        foreach (['updateTracker', 'updatetracker%20', 'updatetrackers', 'UPDATETRACKER', 'xupdatetracker'] as $mode) {
            $post = 'mode='.$mode.'&hash=H1';
            $run = $this->runUpdateTrackerHandler($post);
            $this->assertSame([['raw', $post, false]], $run['sent'], $mode);
            $this->assertSame([], $run['trusted'], $mode);
        }
    }

    public function testExistingAccountFilesAreHealedOnceAndRepeatRunsChangeNothing(): void
    {
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-tracker-', 'dummy', 'www/rutorrent/plugins/httprpc');
        $expected = [];
        foreach ($this->trackerPatches() as $path => [$legacy, $patched]) {
            $skeleton = $this->pmssReadRepoFile($path === 'plugins/httprpc/action.php' ? self::ACTION : self::INIT);
            $this->assertSame(1, substr_count($skeleton, $patched), $path);
            $expected[$path] = $skeleton;
            // A legacy account copy is the skeleton without this change.
            $this->pmssWriteRelativeFile($home, 'www/rutorrent/'.$path, str_replace($patched, $legacy, $skeleton));
        }

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        foreach ($expected as $path => $skeleton) {
            $this->assertSame($skeleton, file_get_contents($home.'/www/rutorrent/'.$path), $path);
        }
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        foreach ($expected as $path => $skeleton) {
            $this->assertSame($skeleton, file_get_contents($home.'/www/rutorrent/'.$path), 'second run '.$path);
        }
    }
}
