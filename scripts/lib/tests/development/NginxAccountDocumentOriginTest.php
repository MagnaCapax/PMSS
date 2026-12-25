<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/nginxConfig/userConfigsGenerate.php';

/** Per-user nginx locations: public pages get an opaque origin, account documents need the account's own login. */
class NginxAccountDocumentOriginTest extends TestCase
{
    private const SANDBOX = 'sandbox allow-scripts allow-forms allow-popups allow-modals allow-downloads';
    /** Web UIs inside the account area; their locations keep an exact-Origin rule of their own. */
    private const UI_PATHS = ['hermes', 'pikkumies', 'pikkumies-hermes'];

    /** @var array<int,resource> */
    private $processes = [];

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            if (is_resource($process)) {
                proc_terminate($process, 15);
                proc_close($process);
            }
        }
        $this->processes = [];
        parent::tearDown();
    }

    private function rendered(string $user, int $port = 30000): string
    {
        return strtr($this->pmssReadRepoFile('etc/seedbox/config/template.nginx-user'), [
            '##username' => $user, '##serverPort' => (string) $port, '##basicOwner' => \pmssNginxBasicOwnerPattern($user),
            '##PMSS_HERMES_RELAY_HEADERS##' => \pmssPikkumiesUiRelayHeaders(),
        ]);
    }

    /** @return array<string,string> location match text => body */
    private function blocks(string $config): array
    {
        // One-line blocks ("{ return 404; }") end on their own line; the others end at a "}" in column 0.
        preg_match_all('/^location ([^{\n]+)\{(?: ([^\n]*) \}$|\n(.*?)^\})/ms', $config, $matches, PREG_SET_ORDER);
        $blocks = [];
        foreach ($matches as $match) {
            $blocks[trim($match[1])] = ($match[2] ?? '') !== '' ? $match[2] : ($match[3] ?? '');
        }

        return $blocks;
    }

    private static function basic(string $name, string $password = 'pw'): string
    {
        return 'Basic '.base64_encode($name.':'.$password);
    }

    /**
     * Run the rewrite-phase checks of one rendered location in order, as nginx does.
     * Returns 403, 418 (reload page), 401 (login challenge) or 0 (proxied).
     */
    private function decide(string $block, string $dest, string $site, string $authorization, string $origin = ''): int
    {
        preg_match_all('/if \((\$[a-z_]+) (!?~) "?(.+?)"?\) \{\s*return (\d+);/', $block, $ifs, PREG_SET_ORDER);
        $this->assertTrue(count($ifs) >= 3, 'location must carry the credential and document checks');
        $values = [
            '$http_authorization' => $authorization,
            '$http_sec_fetch_dest' => $dest,
            '$pmss_document' => $dest.':'.$site.':'.$authorization,
            '$pmss_origin' => $origin.'|https://qa.invalid|'.$site,
            '$pmss_hermes_api' => 'GET:/user-abc/hermes/:'.$site,
            '$pmss_pikkumies_api' => 'GET:/user-abc/pikkumies/:'.$site,
            '$pmss_pikkumies_hermes_api' => 'GET:/user-abc/pikkumies-hermes/:'.$site,
        ];
        foreach ($ifs as [, $variable, $operator, $regex, $status]) {
            $this->assertTrue(isset($values[$variable]), 'unexpected condition on '.$variable);
            $result = preg_match('#'.$regex.'#', $values[$variable]);
            $this->assertTrue($result !== false, 'pattern must compile: '.$regex);
            if (($result === 1) === ($operator === '~')) {
                return (int) $status;
            }
        }

        return 0;
    }

    public function testPublicPrefixesRenderInAnOpaqueOriginWithoutExemptions(): void
    {
        $blocks = $this->blocks($this->rendered('pubown'));
        foreach (['/public-pubown/', '/~pubown/'] as $location) {
            $this->assertTrue(isset($blocks[$location]), $location.' is rendered');
            $body = $blocks[$location];
            $this->assertSame(1, substr_count($body, 'add_header Content-Security-Policy "'.self::SANDBOX.'" always;'), $location);
            $this->assertSame(1, substr_count($body, 'add_header '), $location.' sets only the sandbox header');
            $this->assertStringContainsString('proxy_hide_header WWW-Authenticate;', $body);
            foreach (['allow-same-origin', 'allow-popups-to-escape-sandbox', 'allow-top-navigation', 'allow-storage-access'] as $token) {
                $this->assertStringNotContainsString($token, $body, $location.' must not grant '.$token);
            }
            $this->assertTrue(strpos($body, 'add_header Content-Security-Policy') < strpos($body, 'proxy_pass '), $location);
        }
        $prefixed = array_filter(array_keys($blocks), static function ($key) {
            return preg_match('#^(\^~ |= )?/(public-|~)pubown#', $key) === 1;
        });
        $this->assertSame([
            '^~ /public-pubown/__pmss-ui-', '^~ /~pubown/__pmss-ui-', '/public-pubown/', '/~pubown/',
        ], array_values($prefixed), 'no location under the public prefixes escapes the sandbox');
        foreach (['^~ /public-pubown/__pmss-ui-', '^~ /~pubown/__pmss-ui-'] as $location) {
            $this->assertSame('return 404;', trim($blocks[$location]));
        }
    }

    public function testAccountLocationsCheckDocumentsBeforeProxying(): void
    {
        $blocks = $this->blocks($this->rendered('accown'));
        $uis = array_map(static function ($ui) { return '^~ /user-accown/'.$ui.'/'; }, self::UI_PATHS);
        foreach (array_merge(['/user-accown/', '/webdav-accown/', '/deluge-accown/'], $uis) as $location) {
            $body = $blocks[$location];
            $proxy = strpos($body, 'proxy_pass ');
            foreach (['return 418;', 'return 401;', 'error_page 418 = @pmss-reload-accown;', 'error_page 401 @pmss-login-accown;'] as $needle) {
                $this->assertTrue(strpos($body, $needle) !== false && strpos($body, $needle) < $proxy, "$location: $needle before proxy_pass");
            }
            $this->assertStringNotContainsString('Content-Security-Policy', $body, $location.' keeps the real origin for the account itself');
        }
        foreach ($uis as $location) {
            // Their own rules refuse plain HTTP and any other Origin; their server-level error pages stay.
            $this->assertStringContainsAllStrings(['if ($scheme != https) { return 403; }', '_origin_required = 1) { return 403; }',
                'error_page 403 /error-403.html;', 'error_page 404 /error-404.html;', 'error_page 502 /error-502.html;'], $blocks[$location]);
        }
        $proxied = array_keys(array_filter($blocks, static function ($body) { return strpos($body, 'proxy_pass ') !== false; }));
        $this->assertSame(array_merge($uis, ['/user-accown/', '/public-accown/', '/~accown/', '/webdav-accown/', '/deluge-accown/']), $proxied,
            'every location that reaches the account server is covered here');
        foreach (['/user-accown/', '/deluge-accown/'] as $location) {
            $this->assertStringContainsString('if ($pmss_navigation = "http:1") {', $blocks[$location]);
        }
        $this->assertStringContainsString("if (\$scheme = http) {\n                return 301 https://\$host\$request_uri;", $blocks['/webdav-accown/']);
    }

    public function testDocumentDecisionTable(): void
    {
        $owner = 'abc';
        $blocks = $this->blocks($this->rendered($owner));
        $agent = \pmssAgentWebLoginName($owner);
        $cases = [
            // dest, site, authorization, expected
            ['document', 'none', '', 418],
            ['document', 'cross-site', self::basic($owner), 418],
            ['document', 'same-site', self::basic($owner), 418],
            ['document', '', self::basic($owner), 418],
            ['iframe', 'cross-site', '', 418],
            ['object', 'cross-site', self::basic($owner), 418],
            ['embed', 'same-site', '', 418],
            ['document', 'same-origin', '', 401],
            ['document', 'same-origin', 'Bearer token', 401],
            ['document', 'same-origin', 'MediaBrowser Token="1"', 401],
            ['iframe', 'same-origin', '', 401],
            ['document', 'same-origin', self::basic($owner), 0],
            ['document', 'same-origin', 'basic  '.base64_encode($owner.':x'), 0],
            ['iframe', 'same-origin', self::basic($owner, ''), 0],
            ['frame', 'same-origin', self::basic($agent), 0],
            ['document', 'same-origin', self::basic('abcd'), 403],
            ['document', 'none', self::basic('ab'), 403],
            ['empty', 'same-origin', '', 0],
            ['script', 'same-origin', '', 0],
            ['websocket', 'same-origin', self::basic($owner), 0],
            // A browser request that did not start on this origin is a document (reload page) or refused.
            ['empty', 'cross-site', '', 403],
            ['empty', 'cross-site', self::basic($owner), 403],
            ['image', 'cross-site', '', 403],
            ['empty', 'same-site', '', 403],
            ['script', 'same-site', '', 403],
            ['websocket', 'cross-site', self::basic($owner), 403],
            ['empty', 'none', '', 0],
            ['', '', '', 0],
            ['', '', self::basic($owner), 0],
            ['', '', self::basic('zzz'), 403],
            ['documents', 'none', '', 0],
            ['documents', 'same-origin', '', 0],
            // A request naming another origin is refused, whatever Fetch Metadata it carries or lacks
            // (WebSocket handshakes carry Origin; not every browser sends Fetch Metadata on them).
            ['websocket', '', '', 403, 'null'],
            ['', '', self::basic($owner), 403, 'https://other.example'],
            ['', '', self::basic($owner), 403, 'https://qa.invalid.example'],
            ['', '', self::basic($owner), 0, 'https://qa.invalid'],
            ['empty', 'same-origin', '', 0, 'https://qa.invalid'],
            // Origin null is a no-referrer page of this origin posting to itself only when the browser says same-origin.
            ['empty', 'same-origin', self::basic($owner), 0, 'null'],
            ['document', 'same-origin', self::basic($owner), 0, 'null'],
            ['empty', 'cross-site', '', 403, 'null'],
            ['empty', 'none', '', 403, 'null'],
            ['', '', self::basic($owner), 403, 'null'],
            // A browser extension posting with its own origin passes, with or without Fetch Metadata and only with the account's own login.
            ['', '', self::basic($owner), 0, 'chrome-extension://abcdefghijklmnopabcdefghijklmnop'],
            ['', '', self::basic($owner), 0, 'moz-extension://0a1b2c3d-4e5f-6789-abcd-ef0123456789'],
            ['', '', self::basic($owner), 0, 'safari-web-extension://0A1B2C3D-4E5F-6789-ABCD-EF0123456789'],
            ['empty', 'none', self::basic($owner), 0, 'chrome-extension://abcdefghijklmnopabcdefghijklmnop'],
            ['', '', self::basic('abcd'), 403, 'chrome-extension://abcdefghijklmnopabcdefghijklmnop'],
            // Nothing broader than those three schemes: other schemes, lookalikes and a scheme inside another origin stay refused.
            ['', '', self::basic($owner), 403, 'ms-browser-extension://abcdefghijklmnopabcdefghijklmnop'],
            ['', '', self::basic($owner), 403, 'moz-extensions://0a1b2c3d'],
            ['', '', self::basic($owner), 403, 'xchrome-extension://abcdefghijklmnop'],
            ['', '', self::basic($owner), 403, 'web-extension://abcdefghijklmnop'],
            ['', '', self::basic($owner), 403, 'chrome-extension:abcdefghijklmnop'],
            ['', '', self::basic($owner), 403, 'https://chrome-extension://abcdefghijklmnop'],
            ['', '', self::basic($owner), 403, 'https://chrome-extension.example'],
        ];
        // The web UIs: same table; a request with an Origin meets their own exact-Origin rule instead.
        foreach (self::UI_PATHS as $ui) {
            foreach ($cases as $case) {
                if (isset($case[4])) continue;
                [$dest, $site, $authorization, $expected] = $case;
                $this->assertSame($expected, $this->decide($blocks['^~ /user-abc/'.$ui.'/'], $dest, $site, $authorization), "$ui dest=$dest site=$site auth=$authorization");
            }
        }
        // WebDAV first refuses every destination other than a tab or embedded media.
        $webdavDestinations = ['', 'document', 'image', 'audio', 'video', 'track'];
        foreach (['/user-abc/', '/webdav-abc/', '/deluge-abc/'] as $location) {
            foreach ($cases as $case) {
                [$dest, $site, $authorization, $expected] = $case;
                $origin = $case[4] ?? '';
                if ($location === '/webdav-abc/' && !in_array($dest, $webdavDestinations, true)) {
                    $expected = 403;
                }
                $this->assertSame($expected, $this->decide($blocks[$location], $dest, $site, $authorization, $origin),
                    "$location dest=$dest site=$site auth=$authorization origin=$origin");
            }
        }
    }

    public function testFixedPagesAnswerWithTheAccountRealmAndNoAccountContent(): void
    {
        $blocks = $this->blocks($this->rendered('realmu'));
        $login = $blocks['@pmss-login-realmu'];
        $this->assertSame(1, preg_match('/^\s*"realm" => "([^"]+)",$/m', $this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd'), $realm));
        $realm = str_replace('##username', 'realmu', $realm[1]);
        $this->assertStringContainsString('add_header WWW-Authenticate \'Basic realm="'.$realm.'", charset="UTF-8"\' always;', $login);
        $this->assertStringContainsString('root /var/www;', $login);
        $this->assertStringNotContainsString('proxy_pass', $login);

        $reload = $blocks['@pmss-reload-realmu'];
        $this->assertStringNotContainsString('proxy_pass', $reload);
        $this->assertStringContainsString('add_header Cache-Control "no-store" always;', $reload);
        $this->assertSame(1, preg_match("/return 200 '([^']*)';/", $reload, $page));
        // nginx expands "\$" in the page and ends the string at a quote; the page needs neither.
        $this->assertStringNotContainsString('$', $page[1]);
        // Built from the origin, so the reopened address holds only origin, path, query and fragment.
        $this->assertStringContainsString('var target=location.origin+location.pathname+location.search+location.hash;', $page[1]);
        $this->assertSame(1, substr_count($page[1], 'location.replace(target)'));
        // A clean address (a bookmark with a #fragment) would only be a fragment move: the page renames itself first.
        $this->assertStringContainsString('if(target===location.href){history.replaceState(null,"",location.pathname+"?pmss-reopen");}location.replace(target);', $page[1]);
        // An opaque (sandboxed) origin can never reopen the address from this origin: stop instead of looping.
        $this->assertSame(1, preg_match('/if\(self\.origin==="null"\)\{stop\(\);return;\}.*location\.replace\(/', $page[1]));
        // The address the page was opened with is only compared, never navigated to.
        $this->assertStringNotContainsString('location.href=', $page[1]);
        $this->assertStringNotContainsString('replace(location.href', $page[1]);
    }

    private function nginxBinary(): string
    {
        $nginx = trim((string) shell_exec('command -v nginx 2>/dev/null'));
        if ($nginx === '' && is_executable('/usr/sbin/nginx')) {
            $nginx = '/usr/sbin/nginx';
        }
        if ($nginx === '') {
            throw new SkipTest('nginx binary unavailable');
        }

        return $nginx;
    }

    /** A complete nginx.conf around the rendered per-user config, runnable without root. */
    private function nginxConfig(string $dir, int $listen, string $userConfig): string
    {
        $proxyParams = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-proxy_params');
        $webdavParams = $this->pmssReadRepoFile('etc/seedbox/config/template.nginx-webdav_proxy_params');
        $userConfig = str_replace(['include /etc/nginx/proxy_params;', 'include /etc/nginx/webdav_proxy_params;'], [$proxyParams, $webdavParams], $userConfig);
        $temps = '';
        foreach (['client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'] as $temp) {
            $temps .= "{$temp}_temp_path {$dir}/{$temp};\n";
        }

        return "daemon off;\nmaster_process off;\npid {$dir}/nginx.pid;\nerror_log {$dir}/error.log;\nevents {}\n"
            ."http {\naccess_log off;\n{$temps}limit_conn_zone \$binary_remote_addr zone=addr:1m;\n"
            ."server {\nlisten 127.0.0.1:{$listen};\nserver_name localhost;\nroot /var/www;\n{$userConfig}\n}\n}\n";
    }

    public function testRenderedConfigPassesNginxSyntaxWhenAvailable(): void
    {
        $nginx = $this->nginxBinary();
        $dir = $this->pmssMakeTempDir('pmss-nginx-docs-', 0700);
        file_put_contents($dir.'/nginx.conf', $this->nginxConfig($dir, random_int(40000, 44999), $this->rendered('syntaxu')));
        $result = $this->pmssExecShellCommand(escapeshellarg($nginx).' -t -p '.escapeshellarg($dir.'/').' -c '.escapeshellarg($dir.'/nginx.conf').' 2>&1', [], '');
        $this->assertSame(0, $result['rc'], $result['output']);
    }

    private function waitForPort(int $port): bool
    {
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return true;
            }
            usleep(50000);
        }

        return false;
    }

    private function spawn(string $command): void
    {
        $process = proc_open('exec '.$command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertTrue(is_resource($process), 'spawn: '.$command);
        $this->processes[] = $process;
    }

    /** @return array{status:int,headers:array<string,string>,body:string} */
    private function request(int $port, string $method, string $path, array $headers): array
    {
        $socket = fsockopen('127.0.0.1', $port, $errno, $errstr, 5);
        $this->assertTrue($socket !== false, 'connect: '.$errstr);
        $raw = "{$method} {$path} HTTP/1.1\r\nHost: qa.invalid\r\nConnection: close\r\n";
        foreach ($headers as $name => $value) {
            $raw .= "{$name}: {$value}\r\n";
        }
        fwrite($socket, $raw."\r\n");
        stream_set_timeout($socket, 10);
        $response = stream_get_contents($socket);
        fclose($socket);
        [$head, $body] = array_pad(explode("\r\n\r\n", (string) $response, 2), 2, '');
        $lines = explode("\r\n", $head);
        $this->assertSame(1, preg_match('#^HTTP/1\.[01] (\d{3})#', (string) array_shift($lines), $status), 'status line for '.$path);
        $parsed = [];
        foreach ($lines as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $parsed[strtolower(trim($name))] = trim($value);
        }

        return ['status' => (int) $status[1], 'headers' => $parsed, 'body' => $body];
    }

    public function testNginxAnswersAccountDocumentsAndPublicPagesAsConfigured(): void
    {
        $nginx = $this->nginxBinary();
        $dir = $this->pmssMakeTempDir('pmss-nginx-docs-run-', 0700);
        $upstream = random_int(45000, 47499);
        $listen = random_int(47500, 49999);
        file_put_contents($dir.'/upstream.php', '<?php header("Content-Type: text/html"); $h = array_change_key_case(getallheaders());'
            .' if (strpos($_SERVER["REQUEST_URI"], "a401") !== false) { header("WWW-Authenticate: Basic realm=\"Password protected area (runown)\""); http_response_code(401); }'
            .' echo "UPSTREAM ", $_SERVER["REQUEST_URI"], " AUTH=", $h["authorization"] ?? "-";');
        file_put_contents($dir.'/nginx.conf', $this->nginxConfig($dir, $listen, $this->rendered('runown', $upstream)));
        $this->spawn(escapeshellarg(PHP_BINARY).' -S 127.0.0.1:'.$upstream.' '.escapeshellarg($dir.'/upstream.php'));
        $this->spawn(escapeshellarg($nginx).' -p '.escapeshellarg($dir.'/').' -c '.escapeshellarg($dir.'/nginx.conf'));
        if (!$this->waitForPort($upstream) || !$this->waitForPort($listen)) {
            throw new SkipTest('nginx or the upstream stub did not start: '.(string) @file_get_contents($dir.'/error.log'));
        }

        $own = self::basic('runown');
        $public = $this->request($listen, 'GET', '/public-runown/page.html', ['Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Site' => 'none']);
        $this->assertSame(200, $public['status']);
        $this->assertSame(self::SANDBOX, $public['headers']['content-security-policy'] ?? '');
        $this->assertStringContainsString('UPSTREAM /page.html', $public['body']);
        $this->assertFalse(isset($public['headers']['www-authenticate']), 'no login is asked for where the folder asks for none');
        $tilde = $this->request($listen, 'GET', '/~runown/x', []);
        $this->assertSame(self::SANDBOX, $tilde['headers']['content-security-policy'] ?? '', 'the header is set for every client');
        foreach (['/public-runown/a401.php', '/~runown/a401.php'] as $path) {
            $challenge = $this->request($listen, 'GET', $path, []);
            $this->assertSame(401, $challenge['status'], $path);
            $this->assertFalse(isset($challenge['headers']['www-authenticate']), $path.': a public folder never asks in the panel realm');
        }

        $reload = $this->request($listen, 'GET', '/user-runown/x/', ['Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Site' => 'cross-site', 'Authorization' => $own]);
        $this->assertSame(200, $reload['status']);
        $this->assertStringContainsString('text/html', $reload['headers']['content-type'] ?? '');
        $this->assertStringContainsString('location.replace(', $reload['body']);
        $this->assertStringNotContainsString('UPSTREAM', $reload['body']);

        // This listener is plain HTTP, where WebDAV always moves to HTTPS first; the decision table covers its checks.
        $webdav = $this->request($listen, 'GET', '/webdav-runown/x', ['Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Site' => 'same-origin']);
        $this->assertSame(301, $webdav['status']);
        foreach (['/user-runown/x/', '/deluge-runown/'] as $path) {
            $login = $this->request($listen, 'GET', $path, ['Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Site' => 'same-origin']);
            $this->assertSame(401, $login['status'], $path);
            $this->assertSame('Basic realm="Password protected area (runown)", charset="UTF-8"', $login['headers']['www-authenticate'] ?? '', $path);
            $this->assertStringNotContainsString('UPSTREAM', $login['body'], $path);
        }

        foreach (self::UI_PATHS as $ui) {
            $page = $this->request($listen, 'GET', '/user-runown/'.$ui.'/', ['Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Site' => 'cross-site']);
            $this->assertSame(200, $page['status'], $ui);
            $this->assertStringContainsString('location.replace(', $page['body'], $ui);
            $login = $this->request($listen, 'GET', '/user-runown/'.$ui.'/', ['Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Site' => 'same-origin']);
            $this->assertSame(401, $login['status'], $ui);
            $this->assertSame('Basic realm="Password protected area (runown)", charset="UTF-8"', $login['headers']['www-authenticate'] ?? '', $ui);
        }

        $panel = $this->request($listen, 'GET', '/user-runown/index.php', ['Sec-Fetch-Dest' => 'document', 'Sec-Fetch-Site' => 'same-origin', 'Authorization' => $own]);
        $this->assertSame(200, $panel['status']);
        $this->assertStringContainsString('UPSTREAM /user-runown/index.php AUTH='.$own, $panel['body']);

        $api = $this->request($listen, 'POST', '/user-runown/deluge/json', ['Content-Length' => '0']);
        $this->assertSame(200, $api['status'], 'clients without Fetch Metadata reach the account server');
        $fetch = $this->request($listen, 'GET', '/user-runown/a401.php', ['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Site' => 'cross-site']);
        $this->assertSame(403, $fetch['status'], 'a request from another site never reaches the account server');
        $this->assertFalse(isset($fetch['headers']['www-authenticate']));
        foreach (['null', 'https://other.example'] as $origin) {
            $socket = $this->request($listen, 'GET', '/user-runown/a401.php', ['Origin' => $origin, 'Upgrade' => 'websocket', 'Connection' => 'Upgrade']);
            $this->assertSame(403, $socket['status'], 'a handshake naming another origin never reaches the account server: '.$origin);
        }
        $noReferrer = $this->request($listen, 'POST', '/user-runown/x', ['Origin' => 'null', 'Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Dest' => 'empty', 'Authorization' => $own, 'Content-Length' => '0']);
        $this->assertSame(200, $noReferrer['status'], 'a no-referrer page of this origin may post to itself');
        $sameOrigin = $this->request($listen, 'GET', '/user-runown/x', ['Origin' => 'http://qa.invalid', 'Authorization' => $own]);
        $this->assertSame(200, $sameOrigin['status'], 'this origin\'s own requests are proxied');
        // A browser extension posts with its own origin: three schemes pass with the account's login, nothing broader does.
        foreach (['chrome-extension://abcdefghijklmnopabcdefghijklmnop', 'moz-extension://0a1b2c3d-4e5f-6789-abcd-ef0123456789',
            'safari-web-extension://0A1B2C3D-4E5F-6789-ABCD-EF0123456789'] as $extension) {
            foreach (['/user-runown/x', '/deluge-runown/json'] as $path) {
                $post = $this->request($listen, 'POST', $path, ['Origin' => $extension, 'Authorization' => $own, 'Content-Length' => '0']);
                $this->assertSame(200, $post['status'], $extension.' posting to '.$path);
                $this->assertStringContainsString('UPSTREAM '.$path.' AUTH='.$own, $post['body'], $extension.' reaches the account server at '.$path);
            }
            $wrongLogin = $this->request($listen, 'POST', '/user-runown/x', ['Origin' => $extension, 'Authorization' => self::basic('other'), 'Content-Length' => '0']);
            $this->assertSame(403, $wrongLogin['status'], $extension.' with Basic credentials of a different login name');
        }
        foreach (['ms-browser-extension://abcdefghijklmnop', 'https://chrome-extension://abcdefghijklmnop', 'xchrome-extension://abcdefghijklmnop'] as $other) {
            $refused = $this->request($listen, 'POST', '/user-runown/x', ['Origin' => $other, 'Authorization' => $own, 'Content-Length' => '0']);
            $this->assertSame(403, $refused['status'], $other.' stays refused');
            $this->assertStringNotContainsString('UPSTREAM', $refused['body']);
        }
        $same = $this->request($listen, 'GET', '/user-runown/x', ['Sec-Fetch-Dest' => 'empty', 'Sec-Fetch-Site' => 'same-origin', 'Authorization' => $own]);
        $this->assertSame(200, $same['status'], 'the panel\'s own requests are left to the account server');

        $foreign = $this->request($listen, 'GET', '/public-runown/x', ['Authorization' => self::basic('other')]);
        $this->assertSame(403, $foreign['status']);
        $upgrade = $this->request($listen, 'GET', '/user-runown/', ['Upgrade-Insecure-Requests' => '1']);
        $this->assertSame(301, $upgrade['status'], 'browser navigations over plain HTTP move to HTTPS');
        $this->assertSame('https://qa.invalid/user-runown/', $upgrade['headers']['location'] ?? '');
    }
}
