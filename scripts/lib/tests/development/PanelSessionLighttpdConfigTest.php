<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 3).'/util/userConfigLighttpd.php';
require_once __DIR__.'/../fixtures/UpdateBootstrapMainTrait.php';

class PanelSessionLighttpdConfigTest extends TestCase
{
    use UpdateBootstrapMainTrait;

    /** Fixed worker limits for generated lighttpd configurations. */
    private const RESOURCES = ['maxProcs' => 2, 'children' => 6];

    private function render(string $template, array $panelSessionLogin = []): string
    {
        return \pmssLighttpdRenderUserConfig(
            $template, 'fixtur01', 31234, 32345, 33456, self::RESOURCES, $panelSessionLogin
        );
    }

    /** With the panel session login off (by default, or switched off), the account's lighttpd config is the basic-auth one: no gate, no external auth. */
    public function testPanelSessionDisabledRenderCarriesNoPanelSessionLogin(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd');
        $default = $this->render($template);
        foreach ([[], ['enabled' => false, 'moduleLoadable' => true, 'gatePath' => '/tmp/unused.lua', 'gateExists' => true]] as $options) {
            $rendered = $this->render($template, $options);
            $this->assertSame($default, $rendered, 'panelSessionLogin off must not change generated lighttpd config');
            $this->assertStringContainsAndOmitsStrings(
                ['"/user-fixtur01/"', '"/webdav-fixtur01/"', '"method" => "basic"'],
                ['mod_magnet', 'magnet.attract-raw-url-to', 'auth.extern-authn', 'panelSessionLogin.php'],
                $rendered
            );
        }
    }
    public function testPanelSessionEnabledWithoutModuleKeepsBasicOnlyConfig(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd');
        $gate = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-panel-gate-').'/panelSessionGate.lua', '-- gate');
        $rendered = $this->render($template, [
            'enabled' => true,
            'moduleLoadable' => false,
            'gatePath' => $gate,
            'gateExists' => true,
        ]);
        $this->assertStringContainsAndOmitsStrings(
            ['"/user-fixtur01/"', '"/webdav-fixtur01/"', '"method" => "basic"'],
            ['mod_magnet', 'magnet.attract-raw-url-to', 'auth.extern-authn'],
            $rendered
        );
    }

    public function testPanelSessionEnabledWithoutDeployedGateKeepsBasicOnlyConfig(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd');
        $missingGate = $this->pmssMakeTempDir('pmss-panel-gate-missing-').'/panelSessionGate.lua';
        $rendered = $this->render($template, [
            'enabled' => true,
            'moduleLoadable' => true,
            'gatePath' => $missingGate,
        ]);
        $this->assertStringContainsAndOmitsStrings(
            ['"/user-fixtur01/"', '"/webdav-fixtur01/"', '"method" => "basic"'],
            ['mod_magnet', 'magnet.attract-raw-url-to', 'auth.extern-authn'],
            $rendered
        );
    }

    public function testPanelSessionEnabledWithModuleAndGateEmitsCookieOrBasicMagnetBlock(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd');
        $gate = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-panel-gate-').'/panelSessionGate.lua', '-- gate');
        $rendered = $this->render($template, [
            'enabled' => true,
            'moduleLoadable' => true,
            'gatePath' => $gate,
            'gateExists' => true,
        ]);
        $this->assertOrderedStrings(['"mod_magnet",', '"mod_auth",'], $rendered);
        $this->assertStringContainsAllStrings([
            '$HTTP["url"] =~ "^/user-fixtur01($|/)"',
            'auth.extern-authn = "enable"',
            'magnet.attract-raw-url-to = ( "'.$gate.'" )',
            '"/user-fixtur01/"',
            '"/webdav-fixtur01/"',
            '"method" => "basic"',
        ], $rendered);
        $this->assertSame(1, substr_count($rendered, 'magnet.attract-raw-url-to'));
        // The same file runs a second time from the physical-path hook, after the route conditions on request headers.
        $this->assertSame(1, substr_count($rendered, 'magnet.attract-physical-path-to = ( "'.$gate.'" )'));
        $this->assertSame(1, substr_count($rendered, 'mod_magnet'));
        $this->assertStringNotContainsString('$HTTP["url"] =~ "^/webdav-fixtur01', $this->magnetBlock($rendered));
    }

    public function testPanelSessionGateDeploysToUserLighttpdDirectoryBeforeRenderReference(): void
    {
        $root = $this->pmssMakeTempDir('pmss-panel-home-');
        $home = $this->pmssEnsureDir($root.'/fixtur01');
        $this->pmssEnsureDir($home.'/.lighttpd');
        $module = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-panel-module-').'/mod_magnet.so', 'module');
        $this->assertTrue(\pmssLighttpdPanelSessionGateDeploy('fixtur01', $home));
        $gatePath = $home.'/.lighttpd/panelSessionGate.lua';
        $this->assertSame($this->pmssReadRepoFile('scripts/lib/lighttpd/panelSessionGate.lua'), (string) file_get_contents($gatePath));
        $this->assertSame(0600, fileperms($gatePath) & 0777);

        $options = \pmssLighttpdPanelSessionLoginOptions('fixtur01', $home, true, [$module]);
        $this->assertTrue(\pmssLighttpdPanelSessionLoginShouldEmit($options));
        $rendered = \pmssLighttpdRenderUserConfig(
            $this->pmssReadRepoFile('etc/seedbox/config/template.lighttpd'),
            'fixtur01',
            31234,
            32345,
            33456,
            self::RESOURCES,
            $options
        );
        $this->assertStringContainsString('magnet.attract-raw-url-to = ( "'.$gatePath.'" )', $rendered);
    }

    /** The scripts tree, which holds the Lua gate source, is staged before phase two starts. */
    public function testUpdateBootstrapStagesScriptsTreeBeforePhaseTwoCanReferenceLuaSource(): void
    {
        $this->assertTrue(is_file($this->pmssRepoPath('scripts/lib/lighttpd/panelSessionGate.lua')));
        $run = $this->pmssRunBootstrapMain(['git/main'], ['fetched' => 'git/main@2026-07-20 09:00']);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertSame(['stage', 'step2'], array_values(array_intersect($run['events'], ['stage', 'step2'])));
    }

    private function magnetBlock(string $config): string
    {
        $offset = strpos($config, '# PMSS panel session-cookie login');
        return $offset === false ? '' : substr($config, $offset);
    }
}
