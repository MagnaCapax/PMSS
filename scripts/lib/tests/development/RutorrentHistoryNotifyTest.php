<?php
/** Exercise Pushbullet flag requests through the delivered page with an account-local RPC recorder. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RutorrentHistoryNotifyTest extends TestCase
{
    public function testMethodAndHeaderRefusalsSendNoRpc(): void
    {
        foreach (['GET', 'HEAD', 'PUT', 'DELETE', ''] as $method) {
            $this->refused(405, $this->request([], [], $method));
        }
        foreach (['', 'not-xhr'] as $header) {
            $this->refused(403, $this->request([], [], 'POST', $header));
        }
    }

    public function testOnlyTheTwoStringFlagsAreAccepted(): void
    {
        foreach ([null, [], 1, 0, true, false, '0', '01', 'true', ' ', "1\n", "1\0"] as $bad) {
            $this->refused(400, $this->request(['v' => $bad, 'hashes' => str_repeat('a', 40)]));
        }
        $this->refused(400, $this->request(['hashes' => str_repeat('a', 40)]));
    }

    public function testEveryHashIsValidatedBeforeLoadingRpc(): void
    {
        $good = str_repeat('a', 40);
        foreach ([null, [], 1, true, '', 'bad', str_repeat('a', 39), str_repeat('a', 41), str_repeat('g', 40),
            $good."\n", $good."\0", $good.',', ','.$good, $good.',bad', ' '.$good] as $bad) {
            $this->refused(400, $this->request(['v' => '', 'hashes' => $bad]));
        }
        foreach ([[], ['v' => ''], ['v' => '', 'hashes' => '']] as $empty) {
            $this->refused(400, $this->request($empty));
        }
    }

    public function testOneAndManyHashesUseOneTrustedFixedCommandBatch(): void
    {
        foreach (['', '1'] as $value) {
            foreach ([['0123456789012345678901234567890123456789'],
                [str_repeat('aB', 20), str_repeat('c', 40), str_repeat('D', 40)]] as $hashes) {
                $expected = [];
                foreach ($hashes as $hash) $expected[] = ['d.custom.set', [strtoupper($hash), 'x-pushbullet', $value]];
                $this->assertSame(['status' => 200, 'body' => '{"error":null}', 'calls' => [[$expected, true]],
                    'loaded' => true, 'cwd' => true], $this->request(['v' => $value, 'hashes' => implode(',', $hashes),
                        'command' => 'system.method', 'key' => 'another-key'], [], 'POST', 'xmlhttprequest'));
            }
        }
    }

    public function testLargeJoinedSelectionKeepsEveryHash(): void
    {
        $hashes = $expected = [];
        foreach (range(1, 1500) as $number) {
            $hashes[] = $hash = sprintf('%040X', $number);
            $expected[] = ['d.custom.set', [$hash, 'x-pushbullet', '']];
        }
        $result = $this->request(['v' => '', 'hashes' => implode(',', $hashes)]);
        $this->assertSame(200, $result['status']);
        $this->assertSame([[$expected, true]], $result['calls']);
    }

    public function testMissingRpcBootstrapFailsWithoutCalls(): void
    {
        $this->refused(503, $this->request(['v' => '1', 'hashes' => str_repeat('a', 40)], ['missing' => true]));
    }

    public function testRpcFaultReturnsAGenericGatewayFailure(): void
    {
        $hash = str_repeat('A', 40);
        $result = $this->request(['v' => '1', 'hashes' => $hash], ['failed' => true]);
        $this->assertSame(502, $result['status']);
        $this->assertSame('Notification update failed', $result['body']);
        $this->assertSame([[[['d.custom.set', [$hash, 'x-pushbullet', '1']]], true]], $result['calls']);
    }

    /** Refusals must happen before the RPC bootstrap is loaded, even for a valid-looking first hash. */
    private function refused(int $status, array $result): void
    {
        $this->pmssAssertArraySubsetSame(['status' => $status, 'calls' => [], 'loaded' => false], $result);
    }

    /** Copy customer-local bootstraps; the recorder never opens a daemon socket. */
    private function request(array $post, array $fault = [], string $method = 'POST', string $header = 'XMLHttpRequest'): array
    {
        $dir = $this->pmssMakeTempDir('pmss-history-notify-');
        foreach (['rutorrentHistoryNotify.php', 'scriptsInc.php', 'scriptsIncFrontend.php'] as $file) {
            $this->pmssWriteRelativeFile($dir, $file, $this->pmssReadRepoFile('etc/skel/www/'.$file));
        }
        if (empty($fault['missing'])) $this->pmssWriteRelativeFile($dir, 'rutorrent/php/xmlrpc.php', <<<'PHP'
<?php
$rpcCwd = getcwd() === __DIR__;
class rXMLRPCCommand {
    public $command, $parameters;
    public function __construct($command, $parameters) { $this->command = $command; $this->parameters = $parameters; }
}
class rXMLRPCRequest {
    private $commands = [];
    public function addCommand($command) { $this->commands[] = [$command->command, $command->parameters]; }
    public function success($trusted) {
        $GLOBALS['calls'][] = [$this->commands, $trusted];
        return empty($GLOBALS['fault']['failed']);
    }
}
PHP
        );
        return $this->pmssRunInlinePhpJson('$fault = '.var_export($fault, true).'; $calls = [];'
            .'$_POST = '.var_export($post, true).'; $_SERVER = ["REQUEST_METHOD" => '.var_export($method, true)
            .', "HTTP_X_REQUESTED_WITH" => '.var_export($header, true).']; ob_start();'
            .'register_shutdown_function(function () { $body = ob_get_clean(); echo json_encode(['
            .'"status" => http_response_code(), "body" => $body, "calls" => $GLOBALS["calls"],'
            .'"loaded" => isset($GLOBALS["rpcCwd"]), "cwd" => $GLOBALS["rpcCwd"] ?? false]); });'
            .'require '.var_export($dir.'/rutorrentHistoryNotify.php', true).';');
    }
}
