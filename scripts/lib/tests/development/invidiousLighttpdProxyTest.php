<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 3).'/util/userConfigLighttpd.php';

class InvidiousLighttpdProxyTest extends TestCase
{
    public function testFragmentMatchesCharacterization(): void
    {
        $fragment = \pmssLighttpdManagedProxyFragment('invidious', 'fixtur01', 4100);

        $this->assertStringContainsString('"upgrade" => "enable"', $fragment);
        $this->assertSame(['^/user-fixtur01/apps/invidious($|/)'], \pmssLighttpdProxyFragmentUrlConditionPatterns($fragment));
        $this->assertStringNotContainsString('auth.require = ()', $fragment);
    }

    /**
     * Run the private Invidious route for an account home the way the render does: decide its target, then apply it.
     * `su` is a stub that records the account and runs the command; $holds is what the kernel table says about the port.
     */
    private function pmssInvidiousSync(string $home, string $suLog, string $holds = 'own'): void
    {
        $bin = $this->pmssMakeExecutableStub('su', "#!/bin/sh\nprintf '%s\\n' \"\$1\" >> ".escapeshellarg($suLog)."\nexec sh -c \"\$3\"\n", 'pmss-invidious-su-');
        $this->pmssWithPathPrefix($bin, function () use ($home, $holds): void {
            $targets = \pmssLighttpdProxyTargets('fixtur01', $home, [
                'account' => static function (): array { return ['uid' => 1001]; },
                'holder' => static function () use ($holds): string { return $holds; },
                'docker' => static function () { return null; },
                'webConf' => static function () { return null; },
            ]);
            \pmssLighttpdProxyRouteApply('fixtur01', 'invidious', $targets['invidious'], $home.'/.lighttpd/custom.d');
        });
    }

    public function testUserConfigApplyWiresOptionalPortFileAndManagedFragment(): void
    {
        $home = $this->pmssMakeTempDir('pmss-invidious-', 0700);
        $custom = $this->pmssEnsureDir($home.'/.lighttpd/custom.d', 0700);
        $suLog = $this->pmssMakeTempFile('pmss-invidious-su-log');
        $fragment = $custom.'/pmss-invidious.conf';

        $this->pmssInvidiousSync($home, $suLog);
        $this->assertFalse(file_exists($fragment), 'no pinned port: no route');

        $this->pmssWriteFile($home.'/.invidiousPort', "4100\n");
        // A pinned port nothing of the account listens on keeps an idle route: the page answers while the app is down.
        $idle = \pmssLighttpdManagedProxyFragment('invidious', 'fixtur01', $home.'/.lighttpd/invidious-idle.sock');
        $this->pmssInvidiousSync($home, $suLog, 'none');
        $this->assertSame($idle, (string) file_get_contents($fragment), 'a port nothing listens on: an idle route');
        $this->pmssInvidiousSync($home, $suLog);
        $this->assertSame(\pmssLighttpdManagedProxyFragment('invidious', 'fixtur01', 4100), (string) file_get_contents($fragment));
        $this->pmssInvidiousSync($home, $suLog, 'foreign');
        $this->assertSame($idle, (string) file_get_contents($fragment), 'a port held by a different uid: back to the idle route');

        $this->pmssInvidiousSync($home, $suLog);
        $this->assertSame(\pmssLighttpdManagedProxyFragment('invidious', 'fixtur01', 4100), (string) file_get_contents($fragment));
        unlink($home.'/.invidiousPort');
        $this->pmssInvidiousSync($home, $suLog);
        $this->assertFalse(file_exists($fragment), 'port file gone: the route is removed');
        $this->assertSame("fixtur01\n", (string) file_get_contents($suLog), 'the account removes it, not root');
    }

    public function testInvidiousFragmentRemovalLeavesTheTargetOfAPlantedLink(): void
    {
        $home = $this->pmssMakeTempDir('pmss-invidious-', 0700);
        $custom = $this->pmssEnsureDir($home.'/.lighttpd/custom.d', 0700);
        $target = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-invidious-outside-', 0700).'/keep', "keep\n");
        $this->assertTrue(symlink($target, $custom.'/pmss-invidious.conf'));
        $this->pmssInvidiousSync($home, $this->pmssMakeTempFile('pmss-invidious-su-log'));
        $this->assertFalse(is_link($custom.'/pmss-invidious.conf'), 'the planted link is removed');
        $this->assertSame("keep\n", (string) file_get_contents($target), 'what it pointed at is untouched');

        $this->assertTrue(symlink($target, $custom.'/pmss-invidious.conf'));
        $this->pmssWriteFile($home.'/.invidiousPort', "4100\n");
        $this->pmssInvidiousSync($home, $this->pmssMakeTempFile('pmss-invidious-su-log'));
        $this->assertSame("keep\n", (string) file_get_contents($target), 'writing the route never writes through a link');
    }
}
