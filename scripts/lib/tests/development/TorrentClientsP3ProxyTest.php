<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/lighttpd/configRender.php';

final class TorrentClientsP3ProxyTest extends TestCase
{
    private function render(bool $selected): string
    {
        return \pmssLighttpdRenderUserConfig($this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd'),
            'fixtur01', 30000, 0, 0, ['maxProcs' => 2, 'children' => 2], [], $selected);
    }

    public function testUnselectedRouteRendersEmpty(): void
    {
        $config = $this->render(false);
        $this->assertStringContainsAndOmitsStrings([], ['transmission.sock', '##PMSS_TRANSMISSION_PROXY##'], $config);
    }

    public function testSelectedRoutePrecedesCustomIncludes(): void
    {
        $config = $this->render(true);
        $this->assertOrderedStrings(['$HTTP["url"] =~ "^/user-fixtur01/transmission/"',
            'include "/home/fixtur01/.lighttpd/custom.d/*.conf"'], $config);
        $this->assertStringContainsAllStrings(['"socket" => "/home/fixtur01/.lighttpd/transmission.sock"', '"/user-fixtur01/" =>'], $config);
    }

    public function testSelectionNeedsPublishedCapabilityWithoutHostSetup(): void
    {
        [$root, $home, $store] = $this->pmssTorrentClientStoreFixture('pmss-p3-proxy-',
            'transmission', '4.1.3', ['transmission-daemon' => 'fixture'], 'fixtur01');
        symlink($store.'/transmission/4.1.3', $home.'/bin/transmission/default');
        $projection = $root.'/projection.json';
        $version = ['client' => 'transmission', 'version' => '4.1.3', 'kind' => 'static'];
        $this->pmssWriteFile($projection, json_encode(['versions' => [$version]]));
        $this->assertFalse(\pmssLighttpdTransmissionSelected('fixtur01', $home, $projection, $store));
        $version['rpcUnixSocket'] = true;
        $this->pmssWriteFile($projection, json_encode(['versions' => [$version]]));
        $this->assertTrue(\pmssLighttpdTransmissionSelected('fixtur01', $home, $projection, $store));
        unlink($store.'/transmission/4.1.3/transmission-daemon');
        $this->assertFalse(\pmssLighttpdTransmissionSelected('fixtur01', $home, $projection, $store));
    }

    public function testRenderedRouteParsesWithLighttpdWhenAvailable(): void
    {
        // An unprivileged account's PATH can omit /usr/sbin, where Debian and Ubuntu install lighttpd.
        $binary = '';
        foreach (['/usr/sbin/lighttpd', '/usr/local/sbin/lighttpd', '/usr/bin/lighttpd'] as $candidate) {
            if (is_executable($candidate)) { $binary = $candidate; break; }
        }
        if ($binary === '') $binary = trim((string) shell_exec('command -v lighttpd 2>/dev/null'));
        if ($binary === '') throw new SkipTest('lighttpd is unavailable');
        $root = $this->pmssMakeTempDir('pmss-p3-lighttpd-');
        $rendered = $this->render(true);
        preg_match('/\$HTTP\["url"\] =~ "\^\/user-fixtur01\/transmission\/" \{[^}]+\}/', $rendered, $match);
        $this->assertTrue(isset($match[0]));
        $config = 'server.modules = ( "mod_proxy" )' . "\n"
            .'server.document-root = "'.$root.'"' . "\n"
            .'server.port = 30000' . "\n".$match[0]."\n";
        $path = $this->pmssWriteFile($root.'/lighttpd.conf', $config);
        $result = $this->pmssExecShellCommand(escapeshellarg($binary).' -t -f '.escapeshellarg($path));
        $this->assertSame(0, $result['rc'], $result['output']);
    }
}
