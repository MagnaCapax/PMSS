<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/testing/WebServerTestCase.php';
require_once __DIR__.'/PikkumiesSocketLiveFixture.php';
require_once dirname(__DIR__, 2).'/lighttpd/configRender.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/pikkumiesSocket.php';

/** Real mod_magnet -> mod_auth -> mod_proxy handoff, including a WebSocket 101. */
final class PikkumiesSocketLiveTest extends WebServerTestCase
{
    use PikkumiesSocketLiveFixture;

    public function testSocketCookieOrBasicUpgradeAndNeighbouringZoneIsolation(): void
    {
        $lighttpd = $this->binary(['/usr/sbin/lighttpd', '/usr/local/sbin/lighttpd', '/usr/bin/lighttpd']);
        if ($lighttpd === null || !\pmssLighttpdPanelSessionMagnetModuleLoadable()) {
            throw new SkipTest('Pikkumies socket loopback requires lighttpd and loadable mod_magnet');
        }
        foreach (['mod_authn_file', 'mod_proxy', 'mod_setenv'] as $name) {
            if (!\pmssLighttpdPanelSessionMagnetModuleLoadable(array_merge(glob('/usr/lib/lighttpd/'.$name.'.so') ?: [],
                glob('/usr/lib/*/lighttpd/'.$name.'.so') ?: []))) {
                throw new SkipTest('Pikkumies socket loopback requires '.$name);
            }
        }
        $dir = $this->pmssMakeTempDir('pmss-socket-live-', 0700);
        $this->pmssEnsureDir($dir.'/www', 0700);
        $backendDir = $this->pmssEnsureDir($dir.'/backend', 0700);
        $this->pmssEnsureDir($dir.'/.lighttpd', 0700);
        [$port] = $this->pmssWebServerFixturePorts(1, 'no loopback port: ');
        $gate = $this->gateWrapper($dir);
        $password = bin2hex(random_bytes(16));
        $this->pmssWriteFile($dir.'/.htpasswd', 'fixtur01:'.password_hash($password, PASSWORD_BCRYPT)."\n");
        // Use the product's actual auth requirements, with only fixture-owned runtime paths.
        $production = \pmssLighttpdRenderUserConfig($this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd'),
            'fixtur01', $port, 32345, 33456, ['maxProcs' => 2, 'children' => 6], [], false);
        $this->assertTrue(preg_match('/^auth\.require = \(.*?^\)/ms', $production, $auth) === 1);
        $template = "server.modules = (\n    \"mod_auth\",\n    \"mod_authn_file\",\n    \"mod_setenv\",\n    \"mod_proxy\",\n)\n"
            .'server.bind = "127.0.0.1"'."\nserver.port = $port\n"
            .'server.document-root = "'.$dir.'/www"'."\n".'server.errorlog = "'.$dir.'/error.log"'."\n"
            .'auth.backend = "htpasswd"'."\n".'auth.backend.htpasswd.userfile = "'.$dir.'/.htpasswd"'."\n".$auth[0]."\n";
        $config = \pmssLighttpdRenderUserConfig($template, 'fixtur01', $port, 32345, 33456,
            ['maxProcs' => 2, 'children' => 6], [], false,
            ['enabled' => true, 'moduleLoadable' => true, 'gatePath' => $gate]);
        $config = str_replace('/home/fixtur01/.mcxPikkumies/pikkumies/local/ui/ui.sock', $backendDir.'/ui.sock', $config);
        $this->pmssWriteFile($dir.'/lighttpd.conf', $config);
        $backend = $this->backendScript($backendDir);
        $this->pmssWebServerFixtureRun(escapeshellarg(PHP_BINARY).' '.escapeshellarg($backend).' '.escapeshellarg($backendDir),
            $backendDir, 'WebSocket stub did not start', function () use ($dir, $backendDir, $lighttpd, $port, $password): void {
                $this->pmssNginxFixtureWaitForSocket($backendDir.'/ui.sock', $backendDir);
                $this->pmssWebServerFixtureRun(escapeshellarg($lighttpd).' -D -f '.escapeshellarg($dir.'/lighttpd.conf'),
                    $dir, 'lighttpd did not start', function () use ($dir, $backendDir, $port, $password): void {
                        if (!$this->pmssWebServerFixtureWaitForPorts([$port])) {
                            $this->fail('lighttpd did not listen: '.@file_get_contents($dir.'/stderr.log').@file_get_contents($dir.'/error.log'));
                        }
                        $this->probeAdmission($dir, $backendDir, $port, $password);
                    });
            });
    }

    private function probeAdmission(string $dir, string $backendDir, int $port, string $password): void
    {
        // Mint with the real launcher helper; the wrapper only maps its account path.
        $id = \pmssPikkumiesSocketMint($dir);
        $this->assertMatches('/^[0-9a-f]{64}$/D', $id);
        $record = $dir.'/.lighttpd/pikkumies-socket';
        $cookie = 'pmss_pikkumies_socket='.$id;
        $path = '/user-fixtur01/pikkumies/ws';
        $response = $this->upgrade($port, $path, $cookie.'; backend_session=kept');
        $this->assertMatches('~^HTTP/1\.[01] 101 ~', $response);
        $this->assertMatches('~^Sec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK\+xOo=\r?$~mi', $response);
        $forwarded = file_get_contents($backendDir.'/request');
        $this->assertStringContainsString('GET /ws HTTP/1.1', $forwarded);
        $this->assertStringContainsString('backend_session=kept', $forwarded);
        // lighttpd 1.4.59 (Debian 11) cannot rewrite request headers from mod_magnet, so stripping the cookie
        // is best effort there (the gate execution test pins it where the API allows it); the cookie only reaches
        // the account's own UI process, which ignores it.
        $this->assertFalse(preg_match('/^Authorization:/im', $forwarded) === 1);
        foreach (['', 'pmss_pikkumies_socket='.str_repeat('f', 64)] as $bad) {
            $this->assertMatches('~^HTTP/1\.[01] 401 ~', $this->upgrade($port, $path, $bad));
        }
        foreach (['/user-fixtur01/', '/user-fixtur01/pikkumies/api/auth', $path.'/x', '/webdav-fixtur01/'] as $neighbour) {
            $this->assertMatches('~^HTTP/1\.[01] 401 ~', $this->upgrade($port, $neighbour, $cookie), $neighbour);
        }
        file_put_contents($record, $id.'='.(time() - 28801)."\n");
        $this->assertMatches('~^HTTP/1\.[01] 401 ~', $this->upgrade($port, $path, $cookie));
        unlink($record);
        $this->assertMatches('~^HTTP/1\.[01] 401 ~', $this->upgrade($port, $path, $cookie));
        $this->assertMatches('~^HTTP/1\.[01] 101 ~', $this->upgrade($port, $path, '', 'fixtur01:'.$password));
        $this->pmssWriteFile($dir.'/fault', 'inject read error');
        $this->assertMatches('~^HTTP/1\.[01] 401 ~', $this->upgrade($port, $path, $cookie));
        $this->assertMatches('~^HTTP/1\.[01] 101 ~', $this->upgrade($port, $path, $cookie, 'fixtur01:'.$password));
        $forwarded = file_get_contents($backendDir.'/request');
        $this->assertFalse(preg_match('/^Authorization:/im', $forwarded) === 1);
    }
}
