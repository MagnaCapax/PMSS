<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pikkumiesHermesUi.php';
require_once dirname(__DIR__, 2).'/nginxUserHosts.php';
require_once dirname(__DIR__, 2).'/nginxConfig/userConfigsGenerate.php';
require_once dirname(__DIR__, 2).'/lighttpd/pikkumiesUi.php';
if (!defined('PMSS_TEST_MODE')) define('PMSS_TEST_MODE', true);
require_once dirname(__DIR__, 2).'/update/apps/pikkumiesAgentboard.php';

final class PikkumiesHermesUiTest extends TestCase
{
    public function testPrivateCredentialsAndRotation(): void
    {
        $home = $this->pmssMakeTempDir('pmss-pikkumies-hermes-', 0700);
        $paths = \pmssPikkumiesHermesPaths($home);
        $this->assertTrue(\pmssPikkumiesHermesWrite($paths, str_repeat('a', 64), str_repeat('b', 64)));
        $this->assertSame(0600, fileperms($paths['credentials']) & 0777);
        $this->assertSame([str_repeat('a', 64), str_repeat('b', 64)], \pmssPikkumiesHermesCredentials($paths));
        $this->assertTrue(\pmssPikkumiesHermesRotate($paths));
        $rotated = \pmssPikkumiesHermesCredentials($paths);
        $this->assertFalse($rotated[0] === str_repeat('a', 64));
        $this->assertFalse($rotated[1] === str_repeat('b', 64));
        chmod($paths['credentials'], 0644);
        $this->assertSame(null, \pmssPikkumiesHermesCredentials($paths));
    }

    public function testChildCommandHasCleanEnvironmentAndNoSecretArgv(): void
    {
        $home = $this->pmssMakeTempDir('pmss-pikkumies-hermes-', 0700);
        $paths = \pmssPikkumiesHermesPaths($home);
        $this->assertTrue(\pmssPikkumiesHermesWrite($paths, str_repeat('a', 64), str_repeat('b', 64)));
        $command = \pmssPikkumiesHermesCommand($paths, 'https://node.example.com/user-fixtur01/pikkumies-hermes/', 24000);
        $this->assertStringContainsAllStrings(['/usr/bin/env -i', 'HERMES_DASHBOARD_PUBLIC_URL=',
            'run dashboard --host 127.0.0.1', $paths['credentials']], $command);
        // Its own session: php-cgi signals its whole process group when it recycles (live QA 2026-10-21).
        $this->assertSame(0, strpos($command, '/usr/bin/setsid nohup '), $command);
        $this->assertFalse(strpos($command, str_repeat('a', 64)) !== false);
        $this->assertFalse(strpos($command, str_repeat('b', 64)) !== false);
        $this->assertFalse(\pmssPikkumiesHermesStart($paths, 'http://node.example.com/user-fixtur01/pikkumies-hermes/'));
    }

    public function testPikkumiesHermesUsesThePanelAndAccountRelay(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user');
        $this->assertStringContainsAllStrings(['location ^~ /user-##username/pikkumies-hermes/',
            'if ($uri = /user-##username/pikkumies-hermes/api/cron/fire) { return 404; }'], $template);
        $lighttpd = \pmssLighttpdPikkumiesHermesBlock('uitester');
        $this->assertStringContainsAllStrings(['^/user-uitester/pikkumies-hermes/',
            '"socket" => "/home/uitester/.mcxPikkumies/pikkumies/local/ui/hermes/ui.sock"',
            '"Authorization" => ""', 'setenv.set-request-header += ( "X-Forwarded-Prefix" => "/user-uitester/pikkumies-hermes" )'], $lighttpd);
        $this->assertStringNotContainsString('auth.require', $lighttpd);
        $this->assertSame('', \pmssLighttpdPikkumiesHermesBlock('../uitester'));
    }

    public function testDashboardStartAcceptsOnlyThisAccountsExactPanelUrl(): void
    {
        $script = <<<'FIXTURE'
namespace PikkumiesPanelUrlFixture;
function shell_exec($command) { return "node.example.com\n"; }
function is_file($path) { return true; }
function is_link($path) { return false; }
function is_executable($path) { return true; }
function pmssAgentReservedPort($path) { $GLOBALS['portReads']++; return null; }
FIXTURE;
        $script .= \pmssTestingFunctionExport('pmssPikkumiesHermesStart', 'PikkumiesPanelUrlFixture');
        $observe = <<<'FIXTURE'
$answers = [];
foreach ($urls as $url) {
    $GLOBALS['portReads'] = 0;
    $answers[] = [pmssPikkumiesHermesStart(['home' => '/home/fixtur01', 'binary' => '/fixture/pikkumies', 'port' => '/fixture/port'], $url), $GLOBALS['portReads']];
}
echo json_encode($answers);
FIXTURE;
        $urls = ['https://node.example.com/user-fixtur01/pikkumies-hermes/',
            'http://node.example.com/user-fixtur01/pikkumies-hermes/',
            'https://other.example.com/user-fixtur01/pikkumies-hermes/',
            'https://node.example.com/user-fixtur02/pikkumies-hermes/',
            'https://node.example.com/user-fixtur01/hermes/',
            'https://node.example.com/user-fixtur01/pikkumies-hermes',
            'https://node.example.com:845/user-fixtur01/pikkumies-hermes/',
            'https://node.example.com/user-fixtur01/pikkumies-hermes/?next=/'];
        // Only the exact panel URL proceeds to the reservation lookup.
        $this->assertSame(array_merge([[false, 1]], array_fill(0, count($urls) - 1, [false, 0])),
            $this->pmssRunInlinePhpJson($script.'$urls = '.var_export($urls, true).';'.$observe));
    }
    public function testRotationStopsRecordedChildBeforeReadingInvalidCredentials(): void
    {
        $home = $this->pmssMakeTempDir('pmss-b-rotation-', 0700);
        $paths = \pmssPikkumiesHermesPaths($home);
        $this->assertTrue(\pmssPikkumiesHermesWrite($paths, str_repeat('a', 64), str_repeat('b', 64)));
        $process = proc_open('exec '.$this->pmssBuildInlinePhpCommand('sleep(30);')
            .' dashboard hermes', [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertTrue(is_resource($process));
        $pid = proc_get_status($process)['pid'];
        fclose($pipes[0]); fclose($pipes[1]); fclose($pipes[2]);
        $this->pmssWriteFile($paths['pid'], $pid."\n");
        usleep(100000);
        chmod($paths['credentials'], 0644);
        try {
            $this->assertFalse(\pmssPikkumiesHermesRotate($paths));
            usleep(100000);
            $this->assertFalse(strpos((string) @file_get_contents('/proc/'.$pid.'/cmdline'), 'dashboard') !== false);
        } finally {
            @posix_kill($pid, SIGKILL);
            proc_close($process);
        }
    }

    public function testRelayRefusesUnownedListener(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertTrue($server !== false);
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        try {
            $foreign = static function (): bool { return false; };
            $owned = static function (): bool { return true; };
            $this->assertFalse(\pmssHermesRelayListenerOwned($port, $foreign));
            $this->assertFalse(\pmssHermesRelayConnect($port, $foreign));
            $peer = \pmssHermesRelayConnect($port, $owned);
            $this->assertTrue($peer !== false);
            fclose($peer);
        } finally { fclose($server); }
    }

    public function testRelayForwardsLargeResponseToSlowReader(): void
    {
        $socket = $this->pmssMakeTempDir('pmss-relay-', 0700).'/hermes.sock';
        $size = 3 * 1024 * 1024;
        $body = '';
        for ($i = 0; strlen($body) < $size; $i++) $body .= sprintf('%08d|', $i);
        $body = substr($body, 0, $size);
        $backend = proc_open('exec '.$this->pmssBuildInlinePhpCommand(
            '$s = stream_socket_server("tcp://127.0.0.1:0"); echo substr(strrchr(stream_socket_get_name($s, false), ":"), 1), "\n";'
            .' fflush(STDOUT); $c = stream_socket_accept($s, 20); while (($l = fgets($c)) !== false && $l !== "\r\n");'
            .' $b = ""; for ($i = 0; strlen($b) < '.$size.'; $i++) $b .= sprintf("%08d|", $i);'
            .' $out = "HTTP/1.1 200 OK\r\nContent-Length: '.$size.'\r\n\r\n".substr($b, 0, '.$size.');'
            .' while ($out !== "") { $n = fwrite($c, $out); if (!$n) break; $out = (string) substr($out, $n); } fclose($c);'),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $backendPipes);
        $this->assertTrue(is_resource($backend));
        $port = (int) trim((string) fgets($backendPipes[1]));
        $relay = proc_open('exec '.$this->pmssBuildInlinePhpCommand(
            'require '.var_export(dirname(__DIR__, 4).'/etc/skel/bin/pmssHermesRelay.php', true).';'
            .' exit(pmssHermesRelayServe('.var_export($socket, true).', '.$port.', static function (): bool { return true; }));'),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $relayPipes);
        $this->assertTrue(is_resource($relay));
        try {
            for ($i = 0; $i < 50 && @filetype($socket) !== 'socket'; ++$i) usleep(100000);
            $peer = stream_socket_client('unix://'.$socket, $error, $message, 5);
            $this->assertTrue($peer !== false, 'relay socket did not accept');
            stream_set_timeout($peer, 20);
            fwrite($peer, "GET /big HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
            usleep(500000); // let both socket buffers fill before reading
            $received = '';
            while (!feof($peer)) {
                $chunk = fread($peer, 8192);
                if ($chunk === false || ($chunk === '' && stream_get_meta_data($peer)['timed_out'])) break;
                $received .= $chunk;
            }
            fclose($peer);
            $split = strpos($received, "\r\n\r\n");
            $this->assertTrue($split !== false, 'no response headers');
            $received = (string) substr($received, $split + 4);
            $this->assertSame($size, strlen($received));
            $this->assertSame(sha1($body), sha1($received));
        } finally {
            proc_terminate($relay); proc_terminate($backend);
            foreach (array_merge($relayPipes, $backendPipes) as $pipe) fclose($pipe);
            proc_close($relay); proc_close($backend);
        }
    }

    /** One private launcher token as pikkumiesOpen.php writes it. */
    private function loginToken(string $directory, int $age = 0): string
    {
        $token = bin2hex(random_bytes(32));
        $this->pmssWriteFile($directory.'/'.$token, $token."\n", 0700);
        chmod($directory.'/'.$token, 0600);
        if ($age > 0) touch($directory.'/'.$token, time() - $age);
        clearstatcache();
        return $token;
    }

    /** A loopback Hermes stand-in: logs each request and answers the password login with $status. */
    private function fakeHermes(string $log, int $status, string $prefix = ''): array
    {
        $cookies = $status === 200 ? '"set-cookie: __Host-hermes_session_at=\"at=\"; HttpOnly; Max-Age=43200; Path=/; SameSite=lax; Secure\r\n'
            .'set-cookie: __Host-hermes_session_rt=rt; HttpOnly; Max-Age=2592000; Path=/; SameSite=lax; Secure\r\n"' : '""';
        if ($prefix !== '') $cookies = str_replace(['__Host-', 'Path=/;'], ['__Secure-', 'Path='.$prefix.';'], $cookies);
        $script = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo substr(strrchr(stream_socket_get_name($s, false), ":"), 1), "\n"; fflush(STDOUT);'
            .' while ($c = @stream_socket_accept($s, 30)) { $r = "";'
            .' while (($l = fgets($c)) !== false) { $r .= $l; if ($l === "\r\n") break; }'
            .' $n = preg_match("/^content-length: *([0-9]+)/mi", $r, $m) ? (int) $m[1] : 0;'
            .' $b = ""; while (strlen($b) < $n && !feof($c)) $b .= fread($c, $n - strlen($b));'
            .' file_put_contents('.var_export($log, true).', $r.$b."\n--END--\n", FILE_APPEND);'
            .' $out = strpos($r, "POST /auth/password-login ") === 0'
            .' ? "HTTP/1.1 '.$status.' X\r\n".'.$cookies.'."Content-Length: 11\r\nConnection: close\r\n\r\n{\"ok\":true}"'
            .' : "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nplain";'
            .' fwrite($c, $out); fclose($c); }';
        $process = proc_open('exec '.$this->pmssBuildInlinePhpCommand($script),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertTrue(is_resource($process));
        return [$process, $pipes, (int) trim((string) fgets($pipes[1]))];
    }

    private function startRelay(string $socket, int $port, string $credentials): array
    {
        $process = proc_open('exec '.$this->pmssBuildInlinePhpCommand(
            'require '.var_export(dirname(__DIR__, 4).'/etc/skel/bin/pmssHermesRelay.php', true).';'
            .' exit(pmssHermesRelayServe('.var_export($socket, true).', '.$port.', static function (): bool { return true; }, '
            .var_export($credentials, true).', "exampleuser"));'),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertTrue(is_resource($process));
        for ($i = 0; $i < 50 && @filetype($socket) !== 'socket'; ++$i) usleep(100000);
        return [$process, $pipes];
    }

    private function relayRequest(string $socket, string $request): string
    {
        $peer = stream_socket_client('unix://'.$socket, $error, $message, 5);
        $this->assertTrue($peer !== false, 'relay socket did not accept');
        stream_set_timeout($peer, 10);
        fwrite($peer, $request);
        $received = '';
        while (!feof($peer)) {
            $chunk = fread($peer, 8192);
            if ($chunk === false || ($chunk === '' && stream_get_meta_data($peer)['timed_out'])) break;
            $received .= $chunk;
        }
        fclose($peer);
        return $received;
    }

    private static function signInRequest(string $body): string
    {
        return "POST /__pmss-session HTTP/1.0\r\nHost: node.example.com\r\nContent-Type: text/plain\r\n"
            ."Content-Length: ".strlen($body)."\r\n\r\n".$body;
    }

    private function stopAll(array $processes): void
    {
        foreach ($processes as [$process, $pipes]) {
            proc_terminate($process);
            foreach ($pipes as $pipe) fclose($pipe);
            proc_close($process);
        }
    }

    public function testRelaySignInSpendsOneTokenAndForwardsEverythingElseUnchanged(): void
    {
        $home = $this->pmssMakeTempDir('pmss-relay-login-', 0700);
        // Short paths: a Unix socket path is limited to 108 bytes wherever the test temp root is.
        $paths = ['base' => $home.'/h', 'credentials' => $home.'/h/credentials', 'socket' => $home.'/h/ui.sock'];
        $this->assertTrue(\pmssPikkumiesHermesWrite($paths, str_repeat('a', 64), str_repeat('b', 64)));
        $log = $home.'/hermes.log';
        [$backend, $backendPipes, $port] = $this->fakeHermes($log, 200, '/user-exampleuser/pikkumies-hermes');
        [$relay, $relayPipes] = $this->startRelay($paths['socket'], $port, $paths['credentials']);
        try {
            $token = $this->loginToken($paths['base'].'/login-tokens');
            $answer = $this->relayRequest($paths['socket'], self::signInRequest($token));
            $this->assertSame(0, strpos($answer, "HTTP/1.1 204 No Content\r\n"), $answer);
            $this->assertStringContainsAllStrings([
                "\r\nSet-Cookie: __Secure-hermes_session_at=\"at=\"; HttpOnly; Max-Age=43200; Path=/; SameSite=lax; Secure\r\n",
                "\r\nSet-Cookie: __Secure-hermes_session_rt=rt; HttpOnly; Max-Age=2592000; Path=/; SameSite=lax; Secure\r\n",
                "\r\nCache-Control: no-store\r\n"], $answer);
            $this->assertFalse(strpos($answer, str_repeat('a', 64)) !== false, 'the password never reaches the browser');
            $this->assertFalse(file_exists($paths['base'].'/login-tokens/'.$token), 'the token is spent');
            $this->assertStringContainsAllStrings(["POST /auth/password-login HTTP/1.1\r\n", "\r\nHost: 127.0.0.1\r\n",
                "\r\nX-Forwarded-Proto: https\r\n", "\r\nContent-Type: application/json\r\n",
                '{"provider":"basic","username":"exampleuser","password":"'.str_repeat('a', 64).'","next":"\/user-exampleuser\/pikkumies-hermes\/"}'],
                (string) file_get_contents($log));
            // The same token again, malformed bodies, and a body that is not a token: nothing reaches Hermes.
            foreach ([$token, strtoupper($token), substr($token, 1), '', str_repeat('g', 64)] as $body) {
                $this->assertSame(0, strpos($this->relayRequest($paths['socket'], self::signInRequest($body)),
                    "HTTP/1.1 403 Forbidden\r\n"), $body);
            }
            $chunked = "POST /__pmss-session HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n40\r\n".$this->loginToken($paths['base'].'/login-tokens')."\r\n0\r\n\r\n";
            $this->assertSame(0, strpos($this->relayRequest($paths['socket'], $chunked), "HTTP/1.1 403 Forbidden\r\n"));
            $this->assertSame(1, substr_count((string) file_get_contents($log), '/auth/password-login'));
            $this->assertFalse(strpos((string) file_get_contents($log), '__pmss-session') !== false);
            // Any other request is forwarded byte for byte, including look-alike paths.
            foreach (["GET /api/status?x=1 HTTP/1.1\r\nHost: 127.0.0.1\r\nX-Custom: kept\r\n\r\n",
                "POST /__pmss-session?next=/ HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 2\r\n\r\nab"] as $request) {
                $answer = $this->relayRequest($paths['socket'], $request);
                $this->assertSame("HTTP/1.1 200 OK\r\nContent-Length: 5\r\nConnection: close\r\n\r\nplain", $answer);
                $this->assertSame(1, substr_count((string) file_get_contents($log), $request."\n--END--\n"), $request);
            }
        } finally {
            $this->stopAll([[$relay, $relayPipes], [$backend, $backendPipes]]);
        }
    }

    public function testNativeHermesHandoffUsesThePanelPrefixAndPrivateCookies(): void
    {
        $home = $this->pmssMakeTempDir('hermes-login-', 0700);
        $paths = ['base' => $home.'/.hermes', 'credentials' => $home.'/.hermes/credentials', 'socket' => $home.'/.hermes/ui.sock'];
        $this->assertTrue(\pmssPikkumiesHermesWrite($paths, str_repeat('a', 64), str_repeat('b', 64)));
        $prefix = '/user-exampleuser/hermes';
        $log = $home.'/requests';
        [$backend, $backendPipes, $port] = $this->fakeHermes($log, 200, $prefix);
        [$relay, $relayPipes] = $this->startRelay($paths['socket'], $port, $paths['credentials']);
        try {
            $token = $this->loginToken($paths['base'].'/login-tokens');
            $answer = $this->relayRequest($paths['socket'], self::signInRequest($token));
            $this->assertSame(0, strpos($answer, "HTTP/1.1 204 No Content\r\n"), $answer);
            // The relay answers lighttpd with Path=/; lighttpd's map-urlpath turns it into the panel mount exactly once.
            $this->assertStringContainsAllStrings(['__Secure-hermes_session_at=', 'Path=/;', 'HttpOnly', 'Secure'], $answer);
            $this->assertStringNotContainsString('Path='.$prefix, $answer);
            $this->assertStringNotContainsString(str_repeat('a', 64), $answer);
            $request = (string) file_get_contents($log);
            $this->assertStringContainsString("X-Forwarded-Prefix: ".$prefix."\r\n", $request);
            $this->assertStringContainsString('"next":'.json_encode($prefix.'/'), $request);
            $this->assertStringNotContainsString('Authorization:', $request);
            $this->assertFalse(file_exists($paths['base'].'/login-tokens/'.$token));
            $this->assertSame(0, strpos($this->relayRequest($paths['socket'], self::signInRequest($token)), "HTTP/1.1 403 Forbidden\r\n"));
        } finally {
            $this->stopAll([[$relay, $relayPipes], [$backend, $backendPipes]]);
        }
    }

    public function testRelaySignInFailsClosedWhenHermesRefusesTheLogin(): void
    {
        $home = $this->pmssMakeTempDir('pmss-relay-refused-', 0700);
        // Short paths: a Unix socket path is limited to 108 bytes wherever the test temp root is.
        $paths = ['base' => $home.'/h', 'credentials' => $home.'/h/credentials', 'socket' => $home.'/h/ui.sock'];
        $this->assertTrue(\pmssPikkumiesHermesWrite($paths, str_repeat('a', 64), str_repeat('b', 64)));
        $log = $home.'/hermes.log';
        [$backend, $backendPipes, $port] = $this->fakeHermes($log, 401);
        [$relay, $relayPipes] = $this->startRelay($paths['socket'], $port, $paths['credentials']);
        try {
            $token = $this->loginToken($paths['base'].'/login-tokens');
            $answer = $this->relayRequest($paths['socket'], self::signInRequest($token));
            $this->assertSame("HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\nCache-Control: no-store\r\nConnection: close\r\n\r\n", $answer);
            $this->assertSame(1, substr_count((string) file_get_contents($log), '/auth/password-login'));
            $this->assertFalse(file_exists($paths['base'].'/login-tokens/'.$token), 'a refused login still spends the token');
        } finally {
            $this->stopAll([[$relay, $relayPipes], [$backend, $backendPipes]]);
        }
    }

    public function testSignInTokenMustBeAFreshPrivateSingleLinkFile(): void
    {
        $directory = $this->pmssMakeTempDir('pmss-relay-tokens-', 0700);
        $valid = $this->loginToken($directory);
        $this->assertFalse(\pmssHermesRelayTokenClaim($directory, strtoupper($valid)));
        $this->assertTrue(\pmssHermesRelayTokenClaim($directory, $valid));
        $this->assertFalse(\pmssHermesRelayTokenClaim($directory, $valid), 'reused');
        $expired = $this->loginToken($directory, 61);
        $this->assertFalse(\pmssHermesRelayTokenClaim($directory, $expired), 'expired');
        $outside = $this->pmssMakeTempDir('pmss-relay-outside-', 0700);
        $linked = bin2hex(random_bytes(32));
        $this->pmssWriteFile($outside.'/'.$linked, $linked."\n");
        chmod($outside.'/'.$linked, 0600);
        symlink($outside.'/'.$linked, $directory.'/'.$linked);
        $this->assertFalse(\pmssHermesRelayTokenClaim($directory, $linked), 'symlinked');
        $this->assertTrue(is_file($outside.'/'.$linked));
        $hard = $this->loginToken($directory);
        link($directory.'/'.$hard, $directory.'/second-name');
        $this->assertFalse(\pmssHermesRelayTokenClaim($directory, $hard), 'hard-linked');
        $readable = $this->loginToken($directory);
        chmod($directory.'/'.$readable, 0644);
        $this->assertFalse(\pmssHermesRelayTokenClaim($directory, $readable), 'group or world readable');
        $mismatch = $this->loginToken($directory);
        $this->pmssWriteFile($directory.'/'.$mismatch, str_repeat('0', 64)."\n");
        $this->assertFalse(\pmssHermesRelayTokenClaim($directory, $mismatch), 'content mismatch');
        $open = $this->loginToken($directory);
        chmod($directory, 0755);
        $this->assertFalse(\pmssHermesRelayTokenClaim($directory, $open), 'shared token directory');
        chmod($directory, 0700);
        $this->assertTrue(\pmssHermesRelayTokenClaim($directory, $open));
    }

    public function testSignInRequestClassificationDecidesOnTheFirstDifferentByte(): void
    {
        $this->assertFalse(\pmssHermesRelayLoginRequest('G'));
        $this->assertFalse(\pmssHermesRelayLoginRequest("POST /__pmss-session?x HTTP/1.1\r\n\r\n"));
        $this->assertFalse(\pmssHermesRelayLoginRequest("POST /__pmss-sessions HTTP/1.1\r\n\r\n"));
        $this->assertSame(null, \pmssHermesRelayLoginRequest('POST /__pmss-sess'));
        $this->assertSame(null, \pmssHermesRelayLoginRequest("POST /__pmss-session HTTP/1.1\r\nContent-Length: 4\r\n\r\nab"));
        $this->assertSame('abcd', \pmssHermesRelayLoginRequest("POST /__pmss-session HTTP/1.1\r\nContent-Length: 4\r\n\r\nabcd"));
        $this->assertSame('', \pmssHermesRelayLoginRequest("POST /__pmss-session HTTP/1.1\r\nContent-Length: 4\r\n\r\nabcde"));
        $this->assertSame('', \pmssHermesRelayLoginRequest("POST /__pmss-session HTTP/1.1\r\n\r\n"));
        $this->assertSame('', \pmssHermesRelayLoginRequest("POST /__pmss-session HTTP/1.1\r\nContent-Length: 999\r\n\r\n"));
        $this->assertSame('', \pmssHermesRelayLoginRequest("POST /__pmss-session HTTP/1.1\r\nContent-Length: 1\r\nContent-Length: 1\r\n\r\na"));
        $this->assertSame('', \pmssHermesRelayLoginRequest('POST /__pmss-session HTTP/1.1'.str_repeat('x', 9000)));
    }

    public function testRelayWithoutTheCredentialsArgumentIsNotCurrent(): void
    {
        $directory = $this->pmssMakeTempDir('pmss-relay-current-', 0700);
        $process = proc_open('exec '.$this->pmssBuildInlinePhpCommand('sleep(30);')
            .' /home/exampleuser/bin/pmssHermesRelay.php serve '.escapeshellarg($directory.'/ui.sock').' 24000 '
            .escapeshellarg($directory.'/credentials'), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertTrue(is_resource($process));
        $pid = proc_get_status($process)['pid'];
        $this->pmssWriteFile($directory.'/relay.pid', $pid."\n");
        usleep(200000);
        try {
            $this->assertTrue(\pmssHermesRelayCurrent($directory.'/relay.pid', $directory.'/ui.sock', $directory.'/credentials'));
            $this->assertFalse(\pmssHermesRelayCurrent($directory.'/relay.pid', $directory.'/ui.sock', $directory.'/other'));
            $this->assertFalse(\pmssHermesRelayCurrent($directory.'/relay.pid', $directory.'/other.sock', $directory.'/credentials'));
            $this->assertFalse(\pmssHermesRelayCurrent($directory.'/missing.pid', $directory.'/ui.sock', $directory.'/credentials'));
        } finally {
            $this->stopAll([[$process, $pipes]]);
        }
        $start = $this->pmssReadRepoFile('etc/skel/bin/pikkumiesHermesRuntime.php')
            .$this->pmssReadRepoFile('etc/skel/bin/pmssHermesRuntime.php');
        $this->assertSame(0, substr_count($start, "\$paths['socket'], \$port)"), 'every relay start passes its credentials file');
    }

    public function testMissingListenerToolStopsRecordedChild(): void
    {
        $home = $this->pmssMakeTempDir('pmss-b-tool-', 0700);
        $paths = \pmssPikkumiesHermesPaths($home);
        $this->pmssWriteFile($paths['port'], "24000\n", 0700);
        $process = proc_open('exec '.$this->pmssBuildInlinePhpCommand('sleep(30);')
            .' dashboard hermes', [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertTrue(is_resource($process));
        $pid = proc_get_status($process)['pid'];
        fclose($pipes[0]); fclose($pipes[1]); fclose($pipes[2]);
        $this->pmssWriteFile($paths['pid'], $pid."\n");
        usleep(100000);
        $this->pmssWithEnv(['PATH' => '/does-not-exist'], function () use ($paths): void {
            $this->assertFalse(\pmssPikkumiesHermesEnsure($paths));
        });
        usleep(100000);
        $this->assertFalse(strpos((string) @file_get_contents('/proc/'.$pid.'/cmdline'), 'dashboard') !== false);
        @posix_kill($pid, SIGKILL);
        proc_close($process);
    }

    public function testDashboardLoginProbeDistinguishesDeniedAndOpenResponses(): void
    {
        foreach ([401 => true, 200 => false] as $status => $expected) {
            $script = '$server=stream_socket_server("tcp://127.0.0.1:0"); '
                .'echo stream_socket_get_name($server,false),"\n"; fflush(STDOUT); '
                .'$peer=stream_socket_accept($server,5); if ($peer) { fread($peer,4096); '
                .'fwrite($peer,"HTTP/1.1 '.$status.' Status\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"); '
                .'fclose($peer); } fclose($server);';
            $process = proc_open($this->pmssBuildInlinePhpCommand($script),
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertTrue(is_resource($process));
            fclose($pipes[0]);
            $address = fgets($pipes[1]);
            $this->assertTrue(is_string($address));
            $port = (int) substr(strrchr(trim($address), ':'), 1);
            $this->assertSame($expected, \pmssPikkumiesHermesGate($port));
            fclose($pipes[1]); fclose($pipes[2]);
            $this->assertSame(0, proc_close($process));
        }
    }

    public function testGeneratedPanelLocationsParseWhenNginxIsAvailable(): void
    {
        $nginx = $this->pmssFindNginx();
        if ($nginx === '') throw new SkipTest('nginx is unavailable');
        $root = $this->pmssMakeTempDir('pmss-panel-nginx-', 0700);
        $panel = strstr($this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user'), 'location /user-##username/', true);
        $panel = str_replace(['##username', '##serverPort', '##PMSS_HERMES_RELAY_HEADERS##'],
            ['uitester', '12345', \pmssPikkumiesUiRelayHeaders()], $panel);
        // Every file nginx -t opens is private to this fixture; no host configuration is read.
        $config = "pid {$root}/nginx.pid; error_log {$root}/error.log; events {} http { access_log off;\n"
            ."client_body_temp_path {$root}/tmp_body; proxy_temp_path {$root}/tmp_proxy;\n"
            ."limit_conn_zone \$binary_remote_addr zone=addr:10m;\n"
            ."server { listen 127.0.0.1:20847; server_name node.example.com;\n".$panel."\n} }";
        $this->pmssWriteFile($root.'/nginx.conf', $config);
        exec(escapeshellarg($nginx).' -t -p '.escapeshellarg($root.'/').' -c '.escapeshellarg($root.'/nginx.conf').' 2>&1', $rows, $rc);
        $this->assertSame(0, $rc, implode("\n", $rows));
    }
    public function testRootInstallerDoesNotExecuteAccountBinary(): void
    {
        // The release binary is account-grade input: installing it must never run it.
        $temp = $this->pmssMakeTempDir('pmss-agentboard-run-', 0700);
        $marker = $temp.'/executed';
        $this->pmssWriteExecutableFile($temp.'/source/agentboard', "#!/bin/sh\n: > ".escapeshellarg($marker)."\n");
        $this->pmssWriteFile($temp.'/source/dist/client/index.html', '<h1>Agentboard</h1>');
        $archive = $temp.'/release.tar.gz';
        $this->pmssCreateTarGzArchive($archive, $temp.'/source', ['agentboard', 'dist/client']);
        // Restoring the archive's owners needs root, which the testing account is not: a tar that records how it is called
        // shows the extraction asks for neither the archive's owners nor its modes.
        $calls = $temp.'/tar-calls';
        $tar = trim($this->pmssRunShellCommand('command -v tar'));
        $this->assertTrue($tar !== '' && $tar[0] === '/', 'tar is installed');
        $this->pmssWriteExecutableFile($temp.'/bin/tar', "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> ".escapeshellarg($calls)."\nexec ".escapeshellarg($tar)." \"\$@\"\n");

        $installed = false;
        $this->pmssWithPathPrefix($temp.'/bin', function () use ($archive, $temp, &$installed): void {
            $installed = \pmssPikkumiesAgentboardArchiveInstall($archive, 'v1', hash_file('sha256', $archive), $temp.'/installed', posix_geteuid());
        });
        $this->assertTrue($installed);

        $this->assertTrue(is_file($temp.'/installed/v1/agentboard'), 'the release is installed');
        $this->assertFalse(file_exists($marker), 'the installer never runs the downloaded binary');
        $extractions = array_values(array_filter(explode("\n", $this->pmssReadFileOrEmpty($calls)), static function (string $call): bool { return strpos($call, ' -xzf ') !== false || strpos($call, '-xzf ') === 0; }));
        $this->assertSame(1, count($extractions), 'the archive is extracted once');
        $this->assertStringContainsAllStrings(['--no-same-owner', '--no-same-permissions'], $extractions[0]);
    }
}
