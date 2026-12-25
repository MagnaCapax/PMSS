<?php
/** Measure the panel cookie-to-Basic-auth handoff in a private live lighttpd fixture. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/testing/WebServerTestCase.php';
require_once dirname(__DIR__, 2).'/lighttpd/configRender.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/panelSessionStore.php';

class PanelSessionLiveHandoffTest extends WebServerTestCase
{
    /** Real requests detect module-order and external-auth regressions that mocked Lua cannot. */
    public function testCookieOrBasicHandoffAndFailureControls(): void
    {
        $servers = array_values(array_filter(['/usr/sbin/lighttpd', '/usr/local/sbin/lighttpd', '/usr/bin/lighttpd'], 'is_executable'));
        $clients = array_values(array_filter(['/usr/bin/curl', '/usr/local/bin/curl'], 'is_executable'));
        $magnet = $authn = [];
        foreach (\PMSS_LIGHTTPD_PANEL_SESSION_MAGNET_MODULE_GLOBS as $pattern) {
            $magnet = array_merge($magnet, glob($pattern) ?: []);
            $authn = array_merge($authn, glob(str_replace('mod_magnet.so', 'mod_authn_file.so', $pattern)) ?: []);
        }
        $missing = [];
        foreach (['lighttpd' => $servers, 'mod_magnet.so' => $magnet, 'mod_authn_file.so' => $authn, 'curl' => $clients] as $name => $paths) {
            if (!$paths) $missing[] = $name;
        }
        if ($missing) throw new SkipTest('Panel session live handoff needs: '.implode(', ', $missing));

        $dir = $this->pmssMakeTempDir('pmss-panel-handoff-', 0700);
        $home = $dir.'/testuser';
        $marker = bin2hex(random_bytes(16));
        foreach (['user-testuser/index.html', 'webdav-testuser/index.html', 'identity.txt'] as $file) {
            $this->pmssWriteFile($dir.'/www/'.$file, $marker, 0700);
        }
        $this->pmssEnsureDir($home.'/.lighttpd', 0700);
        // Create private files before writing credentials; none are below the document root.
        foreach (['htpasswd', 'curl.cfg'] as $file) {
            $this->assertTrue(touch($dir.'/'.$file));
            $this->assertTrue(chmod($dir.'/'.$file, 0600));
        }
        $password = bin2hex(random_bytes(16));
        $this->pmssWriteFile($dir.'/htpasswd', 'testuser:'.password_hash($password, PASSWORD_BCRYPT)."\n");
        $this->assertSame(0600, fileperms($dir.'/htpasswd') & 0777);
        $gate = str_replace('"/home/" .. user', \pmssLighttpdPanelSessionConfigString($home),
            (string) file_get_contents(\PMSS_LIGHTTPD_PANEL_SESSION_GATE_SOURCE), $replaced);
        $this->assertSame(1, $replaced, 'Redirect exactly the gate home lookup into the fixture');
        $this->pmssWriteFile($dir.'/gate.lua', $gate);
        $this->pmssWriteFile($dir.'/fault.lua', 'error("injected fixture fault")'."\n".$gate);

        // Keep auth.require coupled to the real template and its production renderer.
        $rendered = \pmssLighttpdRenderUserConfig($this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd'),
            'testuser', 31234, 32345, 33456, ['maxProcs' => 2, 'children' => 6], [], false);
        $this->assertSame(1, preg_match('/^auth\.require = \(.*?^\)$/ms', $rendered, $auth));
        $base = "server.modules = (\n\"mod_auth\",\n\"mod_authn_file\",\n\"mod_rewrite\",\n)\n"
            .'url.rewrite-repeat = ( "^/user-testuser/moved\\.html$" => "/user-testuser/index.html" )'."\n"
            .'server.bind = "127.0.0.1"'."\n".'server.document-root = "'.$dir.'/www"'."\n"
            .'server.errorlog = "'.$dir.'/error.log"'."\n".'index-file.names = ( "index.html" )'."\n"
            .'auth.backend = "htpasswd"'."\n".'auth.backend.htpasswd.userfile = "'.$dir.'/htpasswd"'."\n".$auth[0]."\n";
        $config = \pmssLighttpdPanelSessionConfigApply($base, 'testuser', [
            'enabled' => true, 'moduleLoadable' => true, 'gatePath' => $dir.'/gate.lua',
        ]);
        // Each control changes one prerequisite and still receives a fresh valid session.
        $variants = [
            'generated' => $config,
            'gate fault' => str_replace($dir.'/gate.lua', $dir.'/fault.lua', $config),
            'module order' => str_replace("\"mod_magnet\",\n\"mod_auth\",", "\"mod_auth\",\n\"mod_magnet\",", $config),
            'external auth disabled' => str_replace('auth.extern-authn = "enable"', 'auth.extern-authn = "disable"', $config),
        ];
        foreach ($variants as $variant => $content) {
            if ($variant !== 'generated') $this->assertTrue($content !== $config, 'Control must alter the generated config: '.$variant);
            $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
            $this->assertTrue(is_resource($socket), 'No loopback port: '.$error);
            try { $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); }
            finally { fclose($socket); }
            $this->pmssWriteFile($dir.'/lighttpd.conf', $content.'server.port = '.$port."\n");
            $fixture = compact('dir', 'home', 'port', 'password') + ['curl' => $clients[0]];
            $command = $this->pmssBuildArgvCommand([$servers[0], '-D', '-m', dirname($magnet[0]), '-f', $dir.'/lighttpd.conf']);
            $this->pmssWebServerFixtureRun($command, $dir, 'Could not start fixture lighttpd', function () use ($fixture, $variant, $marker): void {
                for ($i = 0; $i < 50; $i++) {
                    $connection = @fsockopen('127.0.0.1', $fixture['port'], $errno, $error, 0.1);
                    if (is_resource($connection)) { fclose($connection); break; }
                    usleep(100000);
                }
                // A random served marker rules out another process winning the port race.
                $this->assertSame('200', $this->request($fixture, '/identity.txt', '', '', false), $variant.' startup');
                $this->assertSame($marker, (string) file_get_contents($fixture['dir'].'/body'));
                $rows = $variant === 'generated' ? [
                    ['valid', '', false, '200'], ['valid', '', true, '200'],
                    ['', '', true, '302'], ['', '', false, '401'],
                    ['', 'correct', false, '200'], ['', 'wrong', false, '401'],
                    ['mismatch', '', false, '401'],
                ] : [['valid', '', false, $variant === 'gate fault' ? 'not200' : '401']];
                foreach ($rows as [$cookie, $basic, $html, $expected]) {
                    $status = $this->request($fixture, '/user-testuser/index.html', $cookie, $basic, $html);
                    $label = $variant.' cookie='.$cookie.' basic='.$basic.' html='.(int) $html;
                    if ($expected === 'not200') $this->assertTrue($status !== '200', $label);
                    else $this->assertSame($expected, $status, $label);
                    if ($expected === '200') $this->assertSame($marker, (string) file_get_contents($fixture['dir'].'/body'));
                    if ($expected === '302') {
                        $this->assertMatches('~^Location: /user-testuser/panelSessionLogin\.php\?return=/user-testuser/index\.html\r?$~mi',
                            (string) file_get_contents($fixture['dir'].'/headers'));
                    }
                }
                if ($variant === 'generated') {
                    $this->assertSame('401', $this->request($fixture, '/webdav-testuser/', 'valid', '', false), 'WebDAV stays Basic-only');
                    // lighttpd runs a request again from the start after a rewrite and after it picks a directory's index file: the signed-in browser still gets through.
                    $this->assertSame('200', $this->request($fixture, '/user-testuser/moved.html', 'valid', '', true), 'a signed-in rewritten request still reaches its target');
                    $this->assertSame('200', $this->request($fixture, '/user-testuser/', 'valid', '', true), 'a signed-in directory request still reaches its index file');
                    $this->assertSame($marker, (string) file_get_contents($fixture['dir'].'/body'));
                    $this->assertCookieRefreshRewritesOnlyTheSeenDigitsInPlace($fixture);
                }
            });
        }
    }

    /**
     * A cookie request from real lighttpd with the real mod_magnet gate refreshes an old record the way ADR 0053
     * describes: the same file (inode and mode 0600), every byte but the ten seen digits unchanged, seen moved up to now.
     */
    private function assertCookieRefreshRewritesOnlyTheSeenDigitsInPlace(array $fixture): void
    {
        $paths = \pmssPanelSessionPaths($fixture['home']);
        $seed = ['id' => \pmssPanelSessionToken(), 'csrf' => \pmssPanelSessionToken(), 'created' => time() - 600, 'seen' => time() - 300, 'failed' => 4];
        $this->assertSame('200', $this->request($fixture, '/user-testuser/index.html', 'valid', '', false, $seed, $before));

        clearstatcache(true, $paths['session']);
        $after = (string) file_get_contents($paths['session']);
        $this->assertSame($before['inode'], fileinode($paths['session']), 'the refresh must rewrite the record in place');
        $this->assertSame(0600, fileperms($paths['session']) & 0777);
        $this->assertSame(preg_replace('/seen=\d{10}/', 'seen=X', $before['bytes']), preg_replace('/seen=\d{10}/', 'seen=X', $after),
            'nothing but the seen digits may change');
        $seen = \pmssPanelSessionRead($paths)['seen'];
        $this->assertTrue($seen >= time() - 10 && $seen <= time() + 1, 'seen must move up to the time of the request');
    }

    /**
     * Refresh session state for every request and keep bearer values out of argv and diagnostics.
     * $seed replaces the fresh record that is otherwise written; $before returns the record's inode and bytes as the request found them.
     */
    private function request(array $fixture, string $path, string $cookie, string $basic, bool $html, ?array $seed = null, ?array &$before = null): string
    {
        $paths = \pmssPanelSessionPaths($fixture['home']);
        $session = $seed ?? ['id' => \pmssPanelSessionToken(), 'csrf' => \pmssPanelSessionToken(), 'created' => time(), 'seen' => time(), 'failed' => 0];
        $id = $session['id'];
        $this->assertTrue(\pmssPanelSessionWrite($paths, $session));
        clearstatcache(true, $paths['session']);
        $this->assertSame(0600, fileperms($paths['session']) & 0777);
        $before = ['inode' => fileinode($paths['session']), 'bytes' => (string) file_get_contents($paths['session'])];
        $dir = $fixture['dir'];
        $config = 'url = "http://127.0.0.1:'.$fixture['port'].$path.'"'."\n"
            .'silent'."\n".'noproxy = "*"'."\n".'max-time = 5'."\n"
            .'output = "'.$dir.'/body"'."\n".'dump-header = "'.$dir.'/headers"'."\n".'write-out = "%{http_code}"'."\n"
            .'header = "Accept:'.($html ? ' text/html' : '').'"'."\n";
        if ($cookie !== '') {
            $value = $cookie === 'valid' ? $id : str_repeat($id[0] === 'a' ? 'b' : 'a', 64);
            $config .= 'cookie = "'.\PMSS_PANEL_SESSION_COOKIE.'='.$value.'"'."\n";
        }
        if ($basic !== '') $config .= 'user = "testuser:'.$fixture['password'].($basic === 'wrong' ? 'x' : '').'"'."\n";
        $this->pmssWriteFile($dir.'/curl.cfg', $config);
        clearstatcache(true, $dir.'/curl.cfg');
        $this->assertSame(0600, fileperms($dir.'/curl.cfg') & 0777);
        $result = $this->pmssExecArgvCommand([$fixture['curl'], '-q', '-K', $dir.'/curl.cfg']);
        $this->assertSame(0, $result['rc'], 'Fixture curl must complete an HTTP request');
        // Check redaction without putting a bearer value into assertion failure messages.
        foreach (['error.log', 'stdout.log', 'stderr.log'] as $log) {
            $content = (string) @file_get_contents($dir.'/'.$log);
            $this->assertTrue(strpos($content, $id) === false && strpos($content, $fixture['password']) === false,
                'Fixture credentials must not appear in '.$log);
        }
        return trim($result['output']);
    }
}
