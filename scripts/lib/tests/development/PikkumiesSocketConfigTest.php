<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/lighttpd/configRender.php';

/** Socket admission supplements the panel zone only after a successful deployment. */
final class PikkumiesSocketConfigTest extends TestCase
{
    private function render(array $socket = [], array $panel = []): string
    {
        return \pmssLighttpdRenderUserConfig($this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd'),
            'fixtur01', 31234, 32345, 33456, ['maxProcs' => 2, 'children' => 6], $panel, false, $socket);
    }

    private function deployed(): array
    {
        $home = $this->pmssMakeTempDir('pmss-socket-config-');
        $this->pmssEnsureDir($home.'/.lighttpd');
        $module = $this->pmssWriteFile($home.'/mod_magnet.so', 'fixture module');
        $options = \pmssLighttpdPikkumiesSocketPrepare('fixtur01', $home, true, [$module]);
        $this->assertTrue($options['enabled'], 'socket gate deployment failed');
        $this->assertSame($this->pmssReadRepoFile('scripts/lib/lighttpd/pikkumiesSocketGate.lua'),
            file_get_contents($options['gatePath']));
        $this->assertSame(0600, fileperms($options['gatePath']) & 0777);
        return $options;
    }

    public function testDeployedSocketGateIsExactAndKeepsTheExistingAuthRequirements(): void
    {
        $options = $this->deployed();
        $rendered = $this->render($options);
        $this->assertOrderedStrings(['"mod_magnet",', '"mod_auth",'], $rendered);
        $this->assertStringContainsString('$HTTP["url"] == "/user-fixtur01/pikkumies/ws" {'."\n"
            .'    auth.extern-authn = "enable"'."\n"
            .'    magnet.attract-raw-url-to = ( "'.$options['gatePath'].'" )', $rendered);
        $this->assertSame(1, substr_count($rendered, 'magnet.attract-raw-url-to'));
        preg_match('/^auth\.require = \(.*?^\)/ms', $this->render(), $before);
        preg_match('/^auth\.require = \(.*?^\)/ms', $rendered, $after);
        $this->assertTrue(isset($before[0], $after[0]));
        $this->assertSame($before[0], $after[0], 'panel and WebDAV zones must stay unchanged');
        $this->assertStringNotContainsString('auth.require', \pmssLighttpdPikkumiesUiBlock('fixtur01', $options['gatePath']));
    }

    public function testFullSessionGateWinsWithoutASecondMagnetAssignment(): void
    {
        $socket = $this->deployed();
        $panel = ['enabled' => true, 'moduleLoadable' => true, 'gateExists' => true,
            'gatePath' => dirname($socket['gatePath']).'/panelSessionGate.lua'];
        $this->assertSame($this->render([], $panel), $this->render($socket, $panel));
        // A requested full login which cannot emit must not suppress the usable socket gate.
        $panel['gateExists'] = false;
        $this->assertSame($this->render($socket), $this->render($socket, $panel));
    }

    public function testUnavailableModuleAndFailedDeploymentKeepTheOriginalBytes(): void
    {
        $options = $this->deployed();
        $home = dirname(dirname($options['gatePath']));
        $baseline = $this->render();
        $this->assertSame($baseline, $this->render(\pmssLighttpdPikkumiesSocketPrepare('fixtur01', $home, true, [])));
        // A stale readable gate is insufficient when directory preparation/deployment failed.
        $this->assertSame($baseline, $this->render(\pmssLighttpdPikkumiesSocketPrepare('fixtur01', $home, false, [$home.'/mod_magnet.so'])));
        unlink($options['gatePath']);
        symlink($home.'/mod_magnet.so', $options['gatePath']);
        $failed = \pmssLighttpdPikkumiesSocketPrepare('fixtur01', $home, true, [$home.'/mod_magnet.so']);
        $this->assertFalse($failed['enabled']);
        $this->assertSame('fixture module', file_get_contents($home.'/mod_magnet.so'));
        $this->assertSame($baseline, $this->render($failed));
        $this->assertSame($baseline, $this->render(array_replace($options, ['gateExists' => false])));
    }
}
