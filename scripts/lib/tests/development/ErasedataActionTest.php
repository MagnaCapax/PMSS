<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Exercise the real endpoint with a plugin-local bootstrap and recorded RPC requests. */
class ErasedataActionTest extends TestCase
{
    public function testOnlyPostCanDelete(): void
    {
        foreach (['GET', 'HEAD', 'PUT', 'DELETE', ''] as $method) {
            $result = $this->request(['hash' => [str_repeat('a', 40)], 'mode' => '1'], false, -1, $method);
            $this->pmssAssertArraySubsetSame(['status' => 405, 'calls' => []], $result);
        }
    }

    public function testCrossSiteFormPostWithoutXhrHeaderIsRefused(): void
    {
        $result = $this->request(['hash' => [str_repeat('a', 40)], 'mode' => '1'], false, -1, 'POST', false);
        $this->pmssAssertArraySubsetSame(['status' => 403, 'calls' => []], $result);
    }

    public function testEntireHashListIsValidatedBeforeRpc(): void
    {
        $good = str_repeat('a', 40);
        foreach ([null, [], $good, [null], [[]], [123], [''], [str_repeat('a', 39)],
            [str_repeat('a', 41)], [str_repeat('g', 40)], [$good."\n"], [$good."\0"],
            [$good, 'bad'], ['bad', $good], ['execute=touch /tmp/unwanted']] as $hashes) {
            $result = $this->request(['hash' => $hashes, 'mode' => '1']);
            $this->pmssAssertArraySubsetSame(['status' => 400, 'calls' => []], $result);
        }
    }

    public function testDeleteModesMustBeExplicit(): void
    {
        foreach ([null, '', '0', '3', '-1', '2 ', [], true] as $mode) {
            $result = $this->request(['hash' => [str_repeat('a', 40)], 'mode' => $mode]);
            $this->pmssAssertArraySubsetSame(['status' => 400, 'calls' => []], $result);
        }
    }

    public function testFixedTrustedCommandsAndServerForcePolicy(): void
    {
        $hash = str_repeat('aB', 20);
        foreach ([false, true] as $allowed) {
            foreach (['1', '2'] as $mode) {
                $result = $this->request(['hash' => [$hash], 'mode' => $mode,
                    'cmd' => 'execute', 'filename' => "$(touch unwanted);\n"], $allowed);
                $this->pmssAssertArraySubsetSame(['status' => 200, 'body' => ['error' => null],
                    'type' => 'application/json', 'conf' => ['erasedata'],
                    'calls' => $this->commands(strtoupper($hash), $allowed ? $mode : '1')], $result);
            }
        }
    }

    public function testMultipleHashesKeepCommandOrdering(): void
    {
        $hashes = [str_repeat('a', 40), str_repeat('b', 40)];
        $result = $this->request(['hash' => $hashes, 'mode' => '1']);
        $this->pmssAssertArraySubsetSame(['status' => 200, 'calls' => array_merge(
            $this->commands(strtoupper($hashes[0])), $this->commands(strtoupper($hashes[1])))], $result);
    }

    public function testAnyFailedStepStopsBeforeLaterCommands(): void
    {
        $hashes = [str_repeat('a', 40), str_repeat('b', 40)];
        $commands = array_merge($this->commands(strtoupper($hashes[0])), $this->commands(strtoupper($hashes[1])));
        // Includes a failed flag for either torrent, tied-file failure and erase failure.
        foreach (range(0, 5) as $failAt) {
            $result = $this->request(['hash' => $hashes, 'mode' => '1'], false, $failAt);
            $this->pmssAssertArraySubsetSame(['status' => 502, 'body' => ['error' => 'Remove with data failed'],
                'calls' => array_slice($commands, 0, $failAt + 1)], $result);
        }
    }

    /** Expected RPC parameters contain only a normalized hash and the selected flag. */
    private function commands(string $hash, string $flag = '1'): array
    {
        return [['d.custom5.set', [$hash, $flag], true], ['d.delete_tied', [$hash], true], ['d.erase', [$hash], true]];
    }

    /** Use the neighboring ruTorrent tests' child-process/bootstrap stub seam, never a real socket. */
    private function request(array $post, bool $allowed = false, int $failAt = -1, string $method = 'POST', bool $xhr = true): array
    {
        $dir = $this->pmssMakeTempDir('pmss-erasedata-');
        $this->pmssWriteRelativeFile($dir, 'php/xmlrpc.php', <<<'PHP'
<?php
$GLOBALS['calls'] = $GLOBALS['conf'] = [];
function getPluginConf($name) {
    $GLOBALS['conf'][] = $name;
    return '$enableForceDeletion = '.var_export($GLOBALS['allowed'], true).';';
}
function safe_json_encode($value) { return json_encode($value); }
function cachedEcho($body, $type) {
    echo json_encode(['status' => http_response_code(), 'body' => json_decode($body, true),
        'type' => $type, 'calls' => $GLOBALS['calls'], 'conf' => $GLOBALS['conf']]);
}
class rXMLRPCCommand {
    public $command;
    public $parameters;
    public function __construct($command, $parameters) { $this->command = $command; $this->parameters = $parameters; }
}
class rXMLRPCRequest {
    private $command;
    public function __construct($command) { $this->command = $command; }
    public function success($trusted = true) {
        $index = count($GLOBALS['calls']);
        $GLOBALS['calls'][] = [$this->command->command, $this->command->parameters, $trusted];
        return $index !== $GLOBALS['failAt'];
    }
}
PHP
        );
        $action = $this->pmssWriteRelativeFile($dir, 'plugins/erasedata/action.php',
            $this->pmssReadRepoFile('etc/skel/www/rutorrent/plugins/erasedata/action.php'));
        return $this->pmssRunInlinePhpJson('$allowed = '.var_export($allowed, true).'; $failAt = '.$failAt.';'
            .($xhr ? '$_SERVER["HTTP_X_REQUESTED_WITH"] = "XMLHttpRequest";' : '')
            .'$_SERVER["REQUEST_METHOD"] = '.var_export($method, true).'; $_POST = '.var_export($post, true).';'
            .'require '.var_export($action, true).';');
    }
}
