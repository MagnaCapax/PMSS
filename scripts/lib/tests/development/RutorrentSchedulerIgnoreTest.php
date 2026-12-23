<?php
/** Exercise scheduler exemptions through the delivered page with an account-local RPC recorder. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RutorrentSchedulerIgnoreTest extends TestCase
{
    public function testMethodAndHeaderRefusalsSendNoRpc(): void
    {
        foreach (['GET', 'HEAD', 'PUT', 'DELETE', ''] as $method) {
            $this->pmssAssertArraySubsetSame(['status' => 405, 'calls' => []], $this->request([], [], $method));
        }
        foreach (['', 'not-xhr'] as $header) {
            $this->pmssAssertArraySubsetSame(['status' => 403, 'calls' => []], $this->request([], [], 'POST', $header));
        }
    }

    public function testBothFieldsAreValidatedBeforeAnyRpc(): void
    {
        $good = str_repeat('a', 40);
        foreach ([null, [], 1, true, 'bad', str_repeat('a', 39), str_repeat('a', 41), str_repeat('g', 40),
            $good."\n", $good."\0", $good.',', ','.$good, $good.',bad', ' '.$good] as $bad) {
            foreach (['on', 'off'] as $field) {
                $this->pmssAssertArraySubsetSame(['status' => 400, 'calls' => []],
                    $this->request([$field => $bad, $field === 'on' ? 'off' : 'on' => $good]));
            }
        }
        foreach ([[], ['on' => '', 'off' => '']] as $empty) {
            $this->pmssAssertArraySubsetSame(['status' => 400, 'calls' => []], $this->request($empty));
        }
    }

    public function testMissingRpcBootstrapFailsWithoutCalls(): void
    {
        $this->pmssAssertArraySubsetSame(['status' => 503, 'calls' => []],
            $this->request(['on' => str_repeat('a', 40)], ['missing' => true]));
    }

    public function testNumberedAndMixedSelectionsUseFixedTrustedCommands(): void
    {
        $on = '0123456789012345678901234567890123456789';
        $off = str_repeat('aB', 20);
        $result = $this->request(['on' => $on, 'off' => $off, 'command' => 'execute'], ['active' => '0']);
        $this->pmssAssertArraySubsetSame(['status' => 200, 'body' => '{"error":null}',
            'calls' => array_merge($this->commands($on, 1, false), $this->commands(strtoupper($off), '', false)),
            'abort' => 1, 'limit' => '0', 'cwd' => true, 'ready' => true], $result);
    }

    public function testAllSixHundredTorrentsAreProcessed(): void
    {
        $on = $off = $expected = [];
        foreach (range(1, 600) as $number) {
            $hash = sprintf('%040x', $number);
            if ($number <= 300) $on[] = $hash;
            else $off[] = $hash;
            $expected = array_merge($expected, $this->commands(strtoupper($hash), $number <= 300 ? 1 : ''));
        }
        $result = $this->request(['on' => implode(',', $on), 'off' => implode(',', $off)]);
        $this->assertSame(200, $result['status']);
        $this->assertSame($expected, $result['calls']);
    }

    public function testNameFaultRestartsSkipsFlagAndContinues(): void
    {
        $hash = str_repeat('A', 40);
        $next = str_repeat('B', 40);
        $this->pmssAssertArraySubsetSame(['status' => 502, 'body' => 'Scheduler ignore failed for 1 torrent(s)',
            'calls' => array_merge(array_slice($this->commands($hash), 0, 4), $this->commands($next))],
            $this->request(['on' => $hash.','.$next], ['failAt' => 2]));
    }

    public function testStopStartAndFlagFailuresStillFinishAndCountEachTorrentOnce(): void
    {
        $hash = str_repeat('A', 40);
        foreach ([['failCommand' => 'd.stop'], ['failCommand' => 'd.stop', 'emptyReply' => true],
            ['failCommand' => 'd.start'], ['failCommand' => 'd.custom.set']] as $fault) {
            $this->pmssAssertArraySubsetSame(['status' => 502, 'body' => 'Scheduler ignore failed for 2 torrent(s)',
                'calls' => array_merge($this->commands($hash), $this->commands($hash))],
                $this->request(['on' => $hash.','.$hash], $fault));
        }
    }

    public function testUnknownActiveStateOrFailedReadSendsNothingElseForThatHash(): void
    {
        $hash = str_repeat('A', 40);
        foreach ([['failAt' => 0], ['active' => null], ['active' => ''], ['active' => '2'], ['active' => '01'],
            ['active' => true], ['active' => []]] as $fault) {
            $this->pmssAssertArraySubsetSame(['status' => 502, 'calls' => [['d.is_active', [$hash], true]]],
                $this->request(['off' => $hash], $fault));
        }
    }

    public function testFailedReadDoesNotBlockTheNextTorrent(): void
    {
        $hash = str_repeat('A', 40);
        $this->pmssAssertArraySubsetSame(['status' => 502, 'calls' => array_merge(
            [['d.is_active', [$hash], true]], $this->commands($hash))],
            $this->request(['on' => $hash.','.$hash], ['failAt' => 0]));
    }

    /** Expected per-torrent protocol; only active torrents have a stop/start pair. */
    private function commands(string $hash, $flag = 1, bool $active = true): array
    {
        return array_merge([['d.is_active', [$hash], true]], $active ? [['d.stop', [$hash], true]] : [],
            [['d.throttle_name.set', [$hash, $flag === 1 ? 'NULL' : ''], true]],
            $active ? [['d.start', [$hash], true]] : [], [['d.custom.set', [$hash, 'sch_ignore', $flag], true]]);
    }

    /** Copy only customer-local bootstraps; the child records calls instead of opening any socket. */
    private function request(array $post, array $fault = [], string $method = 'POST', string $header = 'XMLHttpRequest'): array
    {
        $dir = $this->pmssMakeTempDir('pmss-scheduler-');
        foreach (['rutorrentSchedulerIgnore.php', 'scriptsInc.php', 'scriptsIncFrontend.php'] as $file) {
            $this->pmssWriteRelativeFile($dir, $file, $this->pmssReadRepoFile('etc/skel/www/'.$file));
        }
        if (empty($fault['missing'])) $this->pmssWriteRelativeFile($dir, 'rutorrent/php/xmlrpc.php', <<<'PHP'
<?php
$rpcCwd = getcwd() === __DIR__;
$GLOBALS['readyBeforeRpc'] = ignore_user_abort() === 1 && ini_get('max_execution_time') === '0';
class rXMLRPCCommand {
    public $command, $parameters;
    public function __construct($command, $parameters) { $this->command = $command; $this->parameters = $parameters; }
}
class rXMLRPCRequest {
    public $val = [];
    private $command;
    public function __construct($command) { $this->command = $command; }
    public function success($trusted) {
        $index = count($GLOBALS['calls']);
        $GLOBALS['calls'][] = [$this->command->command, $this->command->parameters, $trusted];
        $this->val = [array_key_exists('active', $GLOBALS['fault']) ? $GLOBALS['fault']['active'] : '1'];
        $ok = $index !== ($GLOBALS['fault']['failAt'] ?? -1)
            && $this->command->command !== ($GLOBALS['fault']['failCommand'] ?? '');
        if (!$ok && !empty($GLOBALS['fault']['emptyReply'])) $this->val = [];
        return $ok;
    }
}
PHP
        );
        return $this->pmssRunInlinePhpJson('$fault = '.var_export($fault, true).'; $calls = [];'
            .'$_POST = '.var_export($post, true).'; $_SERVER = ["REQUEST_METHOD" => '.var_export($method, true)
            .', "HTTP_X_REQUESTED_WITH" => '.var_export($header, true).']; ob_start();'
            .'register_shutdown_function(function () { $body = ob_get_clean(); echo json_encode(['
            .'"status" => http_response_code(), "body" => $body, "calls" => $GLOBALS["calls"],'
            .'"abort" => ignore_user_abort(), "limit" => ini_get("max_execution_time"), "cwd" => $GLOBALS["rpcCwd"] ?? false,'
            .'"ready" => $GLOBALS["readyBeforeRpc"] ?? false]); });'
            .'require '.var_export($dir.'/rutorrentSchedulerIgnore.php', true).';');
    }
}
