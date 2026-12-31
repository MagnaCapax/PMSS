<?php
/** Real lighttpd, real curl, a stand-in app: every app route stays behind the account's panel login (ADR 0111, ADR 0087 amendment 2026-11-05). */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/testing/WebServerTestCase.php';
require_once dirname(__DIR__, 2).'/lighttpd/configRender.php';
require_once dirname(__DIR__, 2).'/lighttpd/proxyFragments.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/panelSessionStore.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/install-openclaw';

class PanelLoginAppRoutesLiveTest extends WebServerTestCase
{
    private const APP_TOKEN = 'app-token-0123456789abcdef';

    /** Default account: no session gate loaded, only the panel's Basic login exists. */
    public function testBasicOnlyAccountKeepsThePanelLoginOnEveryAppRoute(): void
    {
        $this->runVariant(false, [
            // [label, path, options, status, reached backend, expected Authorization seen by the app (null = n/a)]
            ['Bearer without a cookie is refused without a Basic challenge', '/user-fixtur01/scryer/api/ping', ['bearer' => self::APP_TOKEN], '403', false, null, false],
            ['slskd takes the same shape', '/user-fixtur01/slskd/api/ping', ['bearer' => self::APP_TOKEN], '403', false, null, false],
            ['no credentials', '/user-fixtur01/scryer/api/ping', [], '401', false, null, true],
            ['wrong Basic', '/user-fixtur01/scryer/api/ping', ['basic' => 'wrong'], '401', false, null, true],
            ['valid Basic reaches the app without the panel credential', '/user-fixtur01/scryer/api/ping', ['basic' => 'ok'], '200', true, '', false],
            ['lowercase scheme gets no free pass', '/user-fixtur01/scryer/api/ping', ['authorization' => 'bearer '.self::APP_TOKEN], '401', false, null, true],
            ['an unknown scheme gets no free pass', '/user-fixtur01/scryer/api/ping', ['authorization' => 'Negotiate abc'], '401', false, null, true],
            ['HEAD with Bearer and no cookie is refused', '/user-fixtur01/scryer/api/ping', ['bearer' => self::APP_TOKEN, 'method' => 'HEAD'], '403', false, null, false],
            ['browser with cached Basic and no cookie is sent to sign in', '/user-fixtur01/scryer/', ['basic' => 'ok', 'html' => true], '302', false, null, false],
            ['rclone: valid Basic passes the gate and reaches the app', '/user-fixtur01/rclone/', ['basic' => 'ok'], '200', true, 'basic', false],
            ['rclone: wrong Basic stops at the gate', '/user-fixtur01/rclone/', ['basic' => 'wrong'], '401', false, null, true],
            ['rclone: no credentials stop at the gate', '/user-fixtur01/rclone/', [], '401', false, null, true],
            ['panel root stays behind Basic', '/user-fixtur01/index.html', [], '401', false, null, true],
            ['WebDAV stays Basic-only', '/webdav-fixtur01/', ['cookie' => 'valid'], '401', false, null, true],
        ]);
    }

    /** Opted-in account: the session gate is loaded, so a signed-in browser's Bearer token reaches the app. */
    public function testSessionAccountLetsABearerAppWorkBehindTheSession(): void
    {
        $this->runVariant(true, [
            // The eighth value is the Cookie header the app itself receives: the browser's other cookies as sent, the panel's own with its value replaced.
            ['valid session plus Bearer reaches the app with its token', '/user-fixtur01/scryer/api/ping', ['cookie' => 'valid', 'bearer' => self::APP_TOKEN], '200', true, 'Bearer '.self::APP_TOKEN, false, ''],
            // The eighth value is the Cookie header the app itself receives: the browser's other cookies as sent, the panel's own pair taken out.
            ['the app keeps the other cookies of the browser', '/user-fixtur01/scryer/api/ping', ['cookie' => 'valid', 'bearer' => self::APP_TOKEN, 'cookies' => 'theme=dark; lang=fi'], '200', true, 'Bearer '.self::APP_TOKEN, false, 'theme=dark; lang=fi'],
            ['slskd works the same', '/user-fixtur01/slskd/api/ping', ['cookie' => 'valid', 'bearer' => self::APP_TOKEN, 'cookies' => 'theme=dark'], '200', true, 'Bearer '.self::APP_TOKEN, false, 'theme=dark'],
            ['valid session alone passes the gate', '/user-fixtur01/scryer/api/ping', ['cookie' => 'valid'], '200', true, '', false, ''],
            ['Bearer without a session cookie is refused without a Basic challenge', '/user-fixtur01/scryer/api/ping', ['bearer' => self::APP_TOKEN], '403', false, null, false],
            ['a forged cookie does not open the route', '/user-fixtur01/scryer/api/ping', ['cookie' => 'forged', 'bearer' => self::APP_TOKEN], '401', false, null, 'bearer'],
            ['another account\'s valid cookie does not open this account\'s route', '/user-fixtur01/scryer/api/ping', ['cookie' => 'other', 'bearer' => self::APP_TOKEN], '401', false, null, 'bearer'],
            ['no credentials, plain request', '/user-fixtur01/scryer/api/ping', [], '401', false, null, true],
            ['no credentials, browser navigation goes to the sign-in page', '/user-fixtur01/scryer/', ['html' => true], '302', false, null, false],
            ['cached Basic without a cookie, browser navigation goes to the sign-in page', '/user-fixtur01/scryer/', ['basic' => 'ok', 'html' => true], '302', false, null, false],
            ['valid session, browser navigation loads the app', '/user-fixtur01/scryer/', ['cookie' => 'valid', 'html' => true, 'cookies' => 'theme=dark'], '200', true, '', false, 'theme=dark'],
            ['a cookie the gate refuses is not passed on either', '/user-fixtur01/scryer/api/ping', ['cookie' => 'forged', 'basic' => 'ok', 'cookies' => 'theme=dark'], '200', true, '', false, 'theme=dark'],
            ['valid Basic API client still works', '/user-fixtur01/scryer/api/ping', ['basic' => 'ok'], '200', true, '', false],
            ['HEAD with Bearer and no cookie is refused', '/user-fixtur01/scryer/api/ping', ['bearer' => self::APP_TOKEN, 'method' => 'HEAD'], '403', false, null, false],
            ['rclone: valid session alone passes the gate, the app asks for Basic itself', '/user-fixtur01/rclone/', ['cookie' => 'valid'], '401', true, '', false],
            ['rclone: valid Basic and session reach the app', '/user-fixtur01/rclone/', ['cookie' => 'valid', 'basic' => 'ok', 'cookies' => 'theme=dark'], '200', true, 'basic', false, 'theme=dark'],
        ], true);
    }

    /** The adversarial request table runs through real route policy as well as the Lua gate. */
    public function testStaleSessionsRecoverOnBearerAppPathsWithoutOpeningOtherPanelFiles(): void
    {
        $rows = [];
        foreach (['slskd', 'scryer', 'openclaw'] as $app) {
            $base = '/user-fixtur01/'.$app;
            foreach (['', '/'] as $suffix) {
                $rows[] = [$app.' stale page with cached password', $base.$suffix, ['cookie' => 'stale', 'basic' => 'ok', 'html' => true], '302', false, null, false];
            }
            $rows[] = [$app.' stale HEAD', $base.'/', ['cookie' => 'stale', 'basic' => 'ok', 'html' => true, 'method' => 'HEAD'], '302', false, null, false];
            $rows[] = [$app.' token request', $base.'/api/ping', ['cookie' => 'stale', 'bearer' => self::APP_TOKEN], '401', false, null, 'bearer'];
            $rows[] = [$app.' token accepting HTML', $base.'/api/ping', ['cookie' => 'stale', 'bearer' => self::APP_TOKEN, 'html' => true], '401', false, null, 'bearer'];
            $rows[] = [$app.' token POST', $base.'/api/ping', ['cookie' => 'stale', 'bearer' => self::APP_TOKEN, 'post' => 'fixture=1'], '401', false, null, 'bearer'];
            $rows[] = [$app.' Basic API', $base.'/api/ping', ['cookie' => 'stale', 'basic' => 'ok'], '200', true, '', false];
            $rows[] = [$app.' no cookie token accepting HTML', $base.'/api/ping', ['bearer' => self::APP_TOKEN, 'html' => true], '403', false, null, false];
            $rows[] = [$app.' valid session', $base.'/api/ping', ['cookie' => 'valid', 'bearer' => self::APP_TOKEN], '200', true, 'Bearer '.self::APP_TOKEN, false];
        }
        $rows[] = ['panel file stays accessible with password', '/user-fixtur01/slskd.php', ['cookie' => 'stale', 'basic' => 'ok', 'html' => true], '200', false, null, false];
        $this->runVariant(true, $rows);
    }

    /**
     * @param array<int,array> $rows
     */
    private function runVariant(bool $withSession, array $rows, bool $appLogin = false): void
    {
        $lighttpd = $this->binary(self::LIGHTTPD_PATHS);
        $client = $this->binary(self::CURL_PATHS);
        $magnet = [];
        foreach (\PMSS_LIGHTTPD_PANEL_SESSION_MAGNET_MODULE_GLOBS as $pattern) {
            $magnet = array_merge($magnet, glob($pattern) ?: []);
        }
        $missing = [];
        foreach (['lighttpd' => $lighttpd, 'mod_magnet.so' => $magnet, 'curl' => $client] as $name => $paths) {
            if (!$paths) $missing[] = $name;
        }
        if ($missing) throw new SkipTest('Panel login app routes live test needs: '.implode(', ', $missing));

        exec(escapeshellarg($lighttpd).' -v 2>&1', $versionLines);
        echo '[live] '.implode(' ', array_slice($versionLines, 0, 1)).' session-gate='.(int) $withSession."\n";
        // From lighttpd 1.4.60 the gate takes the panel's cookie out of the request before an app sees it; before that it cannot write the header.
        $cookieRemoved = version_compare($this->pmssLighttpdVersion($lighttpd), '1.4.60', '>=');
        $dir = $this->pmssMakeTempDir('pmss-app-routes-', 0700);
        $home = $dir.'/fixtur01';
        $other = $dir.'/fixtur02';
        $marker = bin2hex(random_bytes(8));
        $this->pmssWriteFile($dir.'/www/user-fixtur01/index.html', $marker, 0700);
        $this->pmssWriteFile($dir.'/www/user-fixtur01/slskd.php', $marker, 0700);
        $this->pmssWriteFile($dir.'/www/webdav-fixtur01/index.html', $marker, 0700);
        $this->pmssWriteFile($dir.'/www/identity.txt', $marker, 0700);
        $this->pmssEnsureDir($home.'/.lighttpd', 0700);
        $this->pmssEnsureDir($other.'/.lighttpd', 0700);
        foreach (['htpasswd', 'curl.cfg', 'backend.log'] as $file) {
            $this->assertTrue(touch($dir.'/'.$file));
            $this->assertTrue(chmod($dir.'/'.$file, 0600));
        }
        $password = bin2hex(random_bytes(12));
        $this->pmssWriteFile($dir.'/htpasswd', 'fixtur01:'.password_hash($password, PASSWORD_BCRYPT)."\n");
        $gate = str_replace('"/home/" .. user', \pmssLighttpdPanelSessionConfigString($home),
            (string) file_get_contents(\PMSS_LIGHTTPD_PANEL_SESSION_GATE_SOURCE), $replaced);
        $this->assertSame(1, $replaced, 'Redirect exactly the gate home lookup into the fixture');
        $this->pmssWriteFile($dir.'/gate.lua', $gate);

        // The stand-in app: answers from what it receives and logs every request it gets (so "never reached" is provable).
        $this->pmssWriteFile($dir.'/app.php', $this->appRouter($dir, $password));
        // Reserve both ports while both listeners are open, so the proxy can never be pointed at lighttpd itself.
        [$backendPort, $port] = $this->pmssWebServerFixturePorts(2);
        $this->assertTrue($backendPort !== $port);

        // Production renderer for the panel zone and for the app routes, exactly as the managed fragments render them.
        $rendered = \pmssLighttpdRenderUserConfig($this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd'),
            'fixtur01', 31234, 32345, 33456, ['maxProcs' => 2, 'children' => 6], [], false);
        $this->assertSame(1, preg_match('/^auth\.require = \(.*?^\)$/ms', $rendered, $auth));
        $routes = '';
        foreach (['scryer', 'slskd', 'rclone'] as $app) {
            $routes .= \pmssLighttpdManagedProxyFragment($app, 'fixtur01', $backendPort);
        }
        $routes .= \ocProxyFragment('/user-fixtur01/openclaw', $backendPort);
        $base = "server.modules = (\n\"mod_access\",\n\"mod_auth\",\n\"mod_authn_file\",\n\"mod_setenv\",\n\"mod_redirect\",\n\"mod_proxy\",\n)\n"
            .'server.bind = "127.0.0.1"'."\n".'server.document-root = "'.$dir.'/www"'."\n"
            .'server.errorlog = "'.$dir.'/error.log"'."\n".'index-file.names = ( "index.html" )'."\n"
            .'auth.backend = "htpasswd"'."\n".'auth.backend.htpasswd.userfile = "'.$dir.'/htpasswd"'."\n".$auth[0]."\n".$routes;
        $config = $withSession
            ? \pmssLighttpdPanelSessionConfigApply($base, 'fixtur01', ['enabled' => true, 'moduleLoadable' => true, 'gatePath' => $dir.'/gate.lua'])
            : $base;
        $this->assertSame($withSession, strpos($config, 'magnet.attract-raw-url-to') !== false, 'The variant must (not) load the session gate');
        if ($withSession) $this->assertTrue(strpos($config, "\"mod_magnet\",\n\"mod_auth\",") !== false, 'Gate must load before mod_auth as production renders it');

        $this->pmssWriteFile($dir.'/lighttpd.conf', $config.'server.port = '.$port."\n");
        $fixture = compact('dir', 'home', 'other', 'port', 'password') + ['curl' => $client];
        $command = $this->pmssBuildArgvCommand([$lighttpd, '-D', '-m', dirname($magnet[0]), '-f', $dir.'/lighttpd.conf']);
        $app = proc_open('exec '.$this->pmssBuildArgvCommand([PHP_BINARY, '-S', '127.0.0.1:'.$backendPort, $dir.'/app.php']),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir.'/app.stdout', 'w'], 2 => ['file', $dir.'/app.stderr', 'w']], $appPipes);
        $this->assertTrue(is_resource($app), 'Could not start the stand-in app');
        try {
            $this->pmssWebServerFixtureRun($command, $dir, 'Could not start fixture lighttpd', function () use ($fixture, $rows, $backendPort, $appLogin, $dir, $cookieRemoved): void {
                $this->pmssWebServerFixtureWaitForPorts([$fixture['port'], $backendPort], 0.1, 60);
                $startup = $this->request($fixture, '/identity.txt', [])['status'];
                $this->assertSame('200', $startup, 'startup: '.substr((string) @file_get_contents($dir.'/stderr.log').(string) @file_get_contents($dir.'/error.log').(string) @file_get_contents($dir.'/app.stderr'), -1500));
                foreach ($rows as $row) {
                    [$label, $path, $options, $status, $reached, $seen, $challenge] = $row;
                    $appCookie = array_key_exists(7, $row) ? $row[7] : null;
                    file_put_contents($dir.'/backend.log', '');
                    $result = $this->request($fixture, $path, $options);
                    $log = array_values(array_filter(array_map(static function (string $line): ?array {
                        $row = json_decode($line, true);
                        return is_array($row) ? $row : null;
                    }, file($dir.'/backend.log', FILE_IGNORE_NEW_LINES) ?: [])));
                    $this->assertSame($status, $result['status'], $label.' (status, got '.$result['status'].': '.substr($result['headers'].' | '.$result['body'].' | '.(string) @file_get_contents($dir.'/app.stderr').(string) @file_get_contents($dir.'/error.log'), -700).')');
                    $this->assertSame($reached, count($log) > 0, $label.' (app reached)');
                    if ($cookieRemoved && $appCookie !== null && $reached) {
                        $this->assertSame($appCookie, (string) ($log[0]['cookie'] ?? ''), $label.' (Cookie header the app receives)');
                    }
                    if ($cookieRemoved && !empty($options['cookie']) && $reached) {
                        $this->assertTrue(strpos((string) ($log[0]['cookie'] ?? ''), $result['session']) === false, $label.' (the app never sees the session value)');
                    }
                    if ($seen !== null && $reached) {
                        $got = (string) ($log[0]['authorization'] ?? '');
                        if ($seen === 'basic') $this->assertTrue(strpos($got, 'Basic ') === 0, $label.' (the app sees the Basic credential it validates itself)');
                        else $this->assertSame($seen, $got, $label.' (Authorization the app sees)');
                    }
                    $headers = strtolower($result['headers']);
                    if ($status === '403') $this->assertTrue(strpos($headers, 'www-authenticate') === false, $label.' (no Basic challenge on a refusal)');
                    if ($status === '401' && $challenge === true) $this->assertTrue(strpos($headers, 'www-authenticate: basic') !== false, $label.' (Basic challenge)');
                    if ($challenge === 'bearer') {
                        $this->assertTrue(strpos($headers, 'www-authenticate: bearer') !== false, $label.' (Bearer challenge)');
                        $this->assertTrue(strpos($headers, 'www-authenticate: basic') === false, $label.' (no Basic challenge)');
                    }
                    if ($status === '302') {
                        $this->assertMatches('~^location: /user-fixtur01/panelSessionLogin\.php\?return=/user-fixtur01/[a-z]*/?(?:\r)?$~mi', $result['headers']);
                    }
                }
                if ($appLogin) {
                    // The app's own sign-in works through the gate, and its token then needs the session.
                    $login = $this->request($fixture, '/user-fixtur01/scryer/api/login', ['cookie' => 'valid', 'post' => 'user=app&pass=secret']);
                    $this->assertSame('200', $login['status'], 'app sign-in through the gate');
                    $token = trim($login['body']);
                    $this->assertSame(self::APP_TOKEN, $token, 'the app issues its token');
                    $this->assertSame('200', $this->request($fixture, '/user-fixtur01/scryer/api/ping', ['cookie' => 'valid', 'bearer' => $token])['status'], 'issued token under the session');
                    $this->assertSame('403', $this->request($fixture, '/user-fixtur01/scryer/api/ping', ['bearer' => $token])['status'], 'issued token without the session');
                }
            });
        } finally {
            proc_terminate($app);
            proc_close($app);
        }
    }

    /** The stand-in app: /api/login mints the token for app:secret, /api/ping needs it, /rclone/ needs the account's Basic login. */
    private function appRouter(string $dir, string $password): string
    {
        return '<?php'."\n"
            .'$h = array_change_key_case(function_exists("getallheaders") ? getallheaders() : [], CASE_LOWER);'."\n"
            .'$auth = (string) ($h["authorization"] ?? "");'."\n"
            .'file_put_contents('.var_export($dir.'/backend.log', true).', json_encode(["uri" => $_SERVER["REQUEST_URI"], "authorization" => $auth, "cookie" => (string) ($h["cookie"] ?? "")]) . "\n", FILE_APPEND);'."\n"
            .'$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'."\n"
            .'if (strpos($path, "/api/login") !== false) { if (($_POST["user"] ?? "") === "app" && ($_POST["pass"] ?? "") === "secret") { echo '.var_export(self::APP_TOKEN, true).'; return true; } http_response_code(401); return true; }'."\n"
            .'if (strpos($path, "/api/ping") !== false) { if ($auth === "Bearer " . '.var_export(self::APP_TOKEN, true).') { echo "pong"; } elseif ($auth === "") { echo "pong-unauthenticated"; } else { http_response_code(401); } return true; }'."\n"
            .'if (strpos($path, "/rclone/") !== false) { if ($auth === "Basic " . base64_encode("fixtur01:" . '.var_export($password, true).')) { echo "rclone"; } else { http_response_code(401); header("WWW-Authenticate: Basic realm=\"rclone\""); } return true; }'."\n"
            .'echo "app";'."\n";
    }

    /** One curl request; credentials stay in a private config file, never in argv. @return array{status:string,headers:string,body:string,session:string} */
    private function request(array $fixture, string $path, array $options): array
    {
        $dir = $fixture['dir'];
        $ids = [];
        foreach (['home' => $fixture['home'], 'other' => $fixture['other']] as $who => $home) {
            $paths = \pmssPanelSessionPaths($home);
            $ids[$who] = \pmssPanelSessionToken();
            $this->assertTrue(\pmssPanelSessionWrite($paths, [
                'id' => $ids[$who], 'csrf' => \pmssPanelSessionToken(), 'created' => time() - 7200,
                'seen' => time() - (($options['cookie'] ?? '') === 'stale' ? 3600 : 0), 'failed' => 0,
            ]));
        }
        $method = (string) ($options['method'] ?? (isset($options['post']) ? 'POST' : 'GET'));
        $config = 'url = "http://127.0.0.1:'.$fixture['port'].$path.'"'."\n"
            .'silent'."\n".'noproxy = "*"'."\n".'max-time = 5'."\n"
            .'output = "'.$dir.'/body"'."\n".'dump-header = "'.$dir.'/headers"'."\n".'write-out = "%{http_code}"'."\n"
            .'header = "Accept:'.(!empty($options['html']) ? ' text/html' : '').'"'."\n";
        if ($method === 'HEAD') $config .= "head\n";
        elseif ($method !== 'GET') $config .= 'request = "'.$method.'"'."\n";
        if (isset($options['post'])) $config .= 'data = "'.$options['post'].'"'."\n";
        $cookie = (string) ($options['cookie'] ?? '');
        $value = in_array($cookie, ['valid', 'stale'], true) ? $ids['home'] : ($cookie === 'other' ? $ids['other'] : str_repeat($ids['home'][0] === 'a' ? 'b' : 'a', 64));
        $jar = $cookie !== '' ? [\PMSS_PANEL_SESSION_COOKIE.'='.$value] : [];
        if (!empty($options['cookies'])) $jar[] = $options['cookies'];
        if ($jar) $config .= 'cookie = "'.implode('; ', $jar).'"'."\n";
        if (!empty($options['bearer'])) $config .= 'header = "Authorization: Bearer '.$options['bearer'].'"'."\n";
        if (!empty($options['authorization'])) $config .= 'header = "Authorization: '.$options['authorization'].'"'."\n";
        if (!empty($options['basic'])) $config .= 'user = "fixtur01:'.$fixture['password'].($options['basic'] === 'wrong' ? 'x' : '').'"'."\n";
        @unlink($dir.'/body');
        $this->pmssWriteFile($dir.'/curl.cfg', $config);
        $this->assertSame(0600, fileperms($dir.'/curl.cfg') & 0777);
        $result = $this->pmssExecArgvCommand([$fixture['curl'], '-q', '-K', $dir.'/curl.cfg']);
        $this->assertSame(0, $result['rc'], 'Fixture curl must complete an HTTP request');
        foreach (['error.log', 'stdout.log', 'stderr.log'] as $log) {
            $content = (string) @file_get_contents($dir.'/'.$log);
            $this->assertTrue(strpos($content, $ids['home']) === false && strpos($content, $fixture['password']) === false,
                'Fixture credentials must not appear in '.$log);
        }
        return ['status' => trim($result['output']), 'headers' => (string) @file_get_contents($dir.'/headers'), 'body' => (string) @file_get_contents($dir.'/body'), 'session' => $ids['home']];
    }
}
