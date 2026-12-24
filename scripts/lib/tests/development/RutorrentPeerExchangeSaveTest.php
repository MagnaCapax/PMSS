<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/users.php';

/** The Settings dialog's Peer exchange box saves through one fixed trusted request on rTorrent 0.16; every other field stays untrusted. */
class RutorrentPeerExchangeSaveTest extends TestCase
{
    private const ACTION = 'etc/skel/www/rutorrent/plugins/httprpc/action.php';

    /** @return array<int, array{0:string,1:string}> The two delivery edits (legacy text, patched text). */
    private function peerExchangePatches(): array
    {
        $rows = [];
        foreach (\pmssUserRutorrentRpcPeerExchangePatches() as [$path, $legacy, $patched]) {
            $this->assertSame('plugins/httprpc/action.php', $path);
            $rows[] = [$legacy, $patched];
        }
        return $rows;
    }

    /**
     * Run the real action against a recording stand-in for the XML-RPC layer.
     *
     * @param int[] $failing Indexes (in send order) of the requests the stand-in answers with a fault.
     * @return array{sent: array, output: string}
     */
    private function runSave(string $post, int $version = 0x1019, array $failing = []): array
    {
        $fixture = $this->pmssMakeTempDir('pmss-httprpc-pex-');
        $this->pmssWriteFile($fixture.'/plugins/httprpc/action.php', $this->pmssReadRepoFile(self::ACTION));
        $this->pmssWriteFile($fixture.'/plugins/httprpc/rpccache.php', '<?php');
        $this->pmssWriteFile($fixture.'/php/xmlrpc.php', <<<'PHP'
<?php
$rpcLog = [];
class rXMLRPCCommand { public $name; public $params; function __construct($name, $params = null) { $this->name = $name; $this->params = $params; } }
class rXMLRPCRequest { public $cmds = []; public $val = ['done']; public $fault = false;
    function __construct($command = null) { if ($command) $this->cmds[] = [$command->name, $command->params]; }
    function addCommand($command) { $this->cmds[] = [$command->name, $command->params]; }
    function getCommandsCount() { return count($this->cmds); }
    function success($trusted) {
        $index = count($GLOBALS['rpcLog']);
        $GLOBALS['rpcLog'][] = [$this->cmds, $trusted];
        if (in_array($index, $GLOBALS['failing'], true)) { $this->fault = true; return false; }
        return true;
    }
    static function send($data, $trusted) { $GLOBALS['rpcLog'][] = [['raw', $data], $trusted]; return ''; } }
class rTorrentSettings { public $iVersion; public $apiVersion = 4;
    static function get() { static $s; if (!$s) { $s = new self(); $s->iVersion = $GLOBALS['version']; } return $s; }
    function correctDirectory($v) { return true; } }
function getCmd($c) { return $c; }
function cachedEcho($content, $type) { echo $content; }
function safe_json_encode($value) { return json_encode($value); }
PHP);
        return $this->pmssRunInlinePhpJson('chdir('.var_export($fixture.'/plugins/httprpc', true).'); $HTTP_RAW_POST_DATA = '.var_export($post, true).';'
            .' $version = '.$version.'; $failing = '.var_export($failing, true).';'
            .' ob_start(); include "action.php"; $output = ob_get_clean();'
            .' echo json_encode(["sent" => $rpcLog, "output" => $output]);');
    }

    /** Peer exchange alone: one request, trusted, literal name, a 0 or 1 formed on the server whatever the client sent. */
    public function testPeerExchangeAloneGoesOutTrustedWithAServerFormedValue(): void
    {
        foreach (['0' => 0, '1' => 1, '5' => 1, '0.0' => 0, '-1' => 1, 'junk' => 0, '1e3' => 1, '' => 0] as $value => $expected) {
            $run = $this->runSave('mode=setsettings&s=npeer_exchange&v='.rawurlencode((string) $value));
            $this->assertSame([[[['set_peer_exchange', $expected]], true]], $run['sent'], 'value '.$value);
            $this->assertSame('[]', $run['output'], 'value '.$value);
        }
    }

    /** One other field in the same save: it keeps its own untrusted request, sent first; Peer exchange follows alone. */
    public function testMixedSaveSplitsPeerExchangeFromTheUntrustedFields(): void
    {
        $run = $this->runSave('mode=setsettings&s=nmax_downloads_global&v=5&s=npeer_exchange&v=0&s=nmax_peers&v=7');
        $this->assertEquals([
            [[['set_max_downloads_global', 5], ['set_max_peers', 7]], false],
            [[['set_peer_exchange', 0]], true],
        ], $run['sent']);
        $this->assertSame([false, true], array_column($run['sent'], 1));
        $this->assertSame('["done"]', $run['output']);
    }

    public function testOtherFieldsOnlyAndAnEmptySaveStayAsTheyWere(): void
    {
        $run = $this->runSave('mode=setsettings&s=nmax_peers&v=7');
        $this->assertEquals([[[['set_max_peers', 7]], false]], $run['sent']);
        $this->assertSame([false], array_column($run['sent'], 1));
        $this->assertSame('["done"]', $run['output']);
        $run = $this->runSave('mode=setsettings');
        $this->assertSame([], $run['sent']);
        $this->assertSame('[]', $run['output']);
    }

    /** Only the exact key npeer_exchange is promoted: near misses keep the client-derived name on the untrusted request. */
    public function testNearMissKeysStayOnTheUntrustedRequest(): void
    {
        foreach (['speer_exchange', 'npeer_exchange%20', 'Npeer_exchange', 'npeer_exchange2', 'nPeer_exchange'] as $key) {
            $run = $this->runSave('mode=setsettings&s='.$key.'&v=1');
            $this->assertSame(1, count($run['sent']), $key);
            $this->assertFalse($run['sent'][0][1], $key.' stays untrusted');
        }
    }

    /** Below rTorrent 0.16 nothing changes: one untrusted request carrying every field, Peer exchange included. */
    public function testOldBuildsKeepOneUntrustedRequest(): void
    {
        $run = $this->runSave('mode=setsettings&s=nmax_peers&v=7&s=npeer_exchange&v=1', 0x908);
        $this->assertEquals([[[['set_max_peers', 7], ['set_peer_exchange', 1]], false]], $run['sent']);
        $this->assertSame([false], array_column($run['sent'], 1));
        $this->assertSame('["done"]', $run['output']);
    }

    /** A faulted first request does not stop the Peer exchange request, and the save still reports the failure. */
    public function testPeerExchangeIsSentEvenWhenTheFirstRequestFaults(): void
    {
        $run = $this->runSave('mode=setsettings&s=nmax_peers&v=7&s=npeer_exchange&v=0', 0x1019, [0]);
        $this->assertSame(2, count($run['sent']));
        $this->assertSame([[['set_peer_exchange', 0]], true], $run['sent'][1]);
        $this->assertSame('Warning: XMLRPC call is failed.', $run['output']);
    }

    /** A refused Peer exchange request reports as a failed call, not as "rTorrent is down", and no success result is returned. */
    public function testRefusedPeerExchangeRequestIsReportedAsAFailedCall(): void
    {
        $run = $this->runSave('mode=setsettings&s=nmax_peers&v=7&s=npeer_exchange&v=0', 0x1019, [1]);
        $this->assertSame(2, count($run['sent']));
        $this->assertSame('Warning: XMLRPC call is failed.', $run['output']);
        $run = $this->runSave('mode=setsettings&s=npeer_exchange&v=0', 0x1019, [0]);
        $this->assertSame('Warning: XMLRPC call is failed.', $run['output']);
    }

    /** An existing account's copy is healed once, to the skeleton's exact text, and a repeat run changes nothing. */
    public function testExistingAccountCopyIsHealedOnceAndRepeatRunsChangeNothing(): void
    {
        $skeleton = $this->pmssReadRepoFile(self::ACTION);
        $legacy = $skeleton;
        foreach ($this->peerExchangePatches() as [$legacyText, $patchedText]) {
            $this->assertSame(1, substr_count($skeleton, $patchedText));
            $legacy = str_replace($patchedText, $legacyText, $legacy);
        }
        $this->assertStringNotContainsString("npeer_exchange", $legacy);
        $home = $this->pmssMakeTrackedUserHomeTree('pmss-rutorrent-pex-', 'dummy', 'www/rutorrent/plugins/httprpc');
        $path = $this->pmssWriteRelativeFile($home, 'www/rutorrent/plugins/httprpc/action.php', $legacy);

        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $healed = file_get_contents($path);
        $this->assertSame($skeleton, $healed);
        foreach ($this->peerExchangePatches() as [, $patchedText]) {
            $this->assertSame(1, substr_count($healed, $patchedText));
        }
        \pmssUserMaintainRutorrentPhpCompatibility(['home' => $home]);
        $this->assertSame($healed, file_get_contents($path));
    }
}
