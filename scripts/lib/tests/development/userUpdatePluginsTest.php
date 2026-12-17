<?php
namespace {
    pmssTestInstallRunUserStepShim('profile');
}

namespace PMSS\Tests {

require_once dirname(__DIR__, 2).'/update/users.php';

class UserUpdatePluginsTest extends TestCase
{
    public function testDeprecatedPluginRemovalUsesAccountCommand(): void
    {
        // A root update removes the deprecated plugin by a command run as the account, never by root inside the account tree.
        $home = $this->pmssMakeTempDir('pmss-plugins-cpuload-');
        $plugin = $home.'/www/rutorrent/plugins/cpuload';
        $this->pmssEnsureDir($plugin);
        $GLOBALS['PMSS_PROFILE'] = [];
        // An account unknown to passwd takes the root path (the test-mode stand-in identity is switched off).
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '0', 'PMSS_DRY_RUN' => '1', 'PMSS_SKEL_DIR' => sys_get_temp_dir().'/does-not-exist'], function () use ($home): void {
            \pmssUserEnsurePlugins($this->pmssUserUpdateContext($home, 'fixtur01'));
        });
        $this->assertSame(\pmssBuildUserShellCommand('fixtur01', 'rm -rf -- '.escapeshellarg($plugin), '/bin/sh'),
            $this->pmssFindProfileCommand('Removing deprecated cpuload plugin'));

        // Run as the account itself: the plugin tree goes, and a link inside it never leads the removal outside.
        $user = $this->pmssCurrentOwner();
        $root = $this->pmssMakeTrackedHomeRoot('pmss-plugins-cpuload-run-');
        $home = $this->pmssEnsureDir($root.'/'.$user);
        $outside = $this->pmssWriteFile($root.'/outside/sentinel', 'keep');
        $this->pmssWriteFile($home.'/www/rutorrent/plugins/cpuload/init.php', '<?php');
        $this->assertTrue(symlink($root.'/outside', $home.'/www/rutorrent/plugins/cpuload/escape'));
        $GLOBALS['PMSS_PROFILE'] = [];

        \pmssUserEnsurePlugins($this->pmssUserUpdateContext($home, $user));

        $this->assertFalse(file_exists($home.'/www/rutorrent/plugins/cpuload'), 'the deprecated plugin is removed');
        $this->assertSame('keep', (string) file_get_contents($outside), 'a link inside the plugin tree is not followed');
    }

    public function testEnsurePluginsReportsMissingSource(): void
    {
        $home = $this->pmssMakeTempDir('pmss-plugins-home-');

        $GLOBALS['PMSS_PROFILE'] = [];
        $this->pmssWithEnv([
            'PMSS_DRY_RUN' => '1',
            'PMSS_SKEL_DIR' => sys_get_temp_dir().'/does-not-exist',
        ], function () use ($home): void {
            $ctx = $this->pmssUserUpdateContext($home);
            \pmssUserEnsurePlugins($ctx);

            $this->assertSame(null, $this->pmssFindProfileCommand('Installing unpack plugin'));
            $this->assertFalse(file_exists($home.'/www/rutorrent/plugins/unpack'));
        });
    }

    public function testEnsurePluginsOwnsRetrackerCleanupAndDirectoryBootstrap(): void
    {
        $user = $this->pmssCurrentOwner();
        $root = $this->pmssMakeTrackedHomeRoot('pmss-plugins-retracker-');
        $home = $this->pmssEnsureDir($root.'/'.$user);
        $settingsDir = $home.'/www/rutorrent/share/users/'.$user.'/settings';
        $this->pmssEnsureDir($home.'/www/rutorrent/plugins/unpack');
        $this->pmssWriteFile(
            $settingsDir.'/retrackers.dat',
            'O:11:"rRetrackers":4:{s:4:"hash";s:14:"retrackers.dat";s:4:"list";a:1:{i:0;a:1:{i:0;s:33:"http://149.5.241.17:6969/announce";}}s:14:"dontAddPrivate";s:1:"1";s:10:"addToBegin";s:1:"1";}'
        );

        $GLOBALS['PMSS_PROFILE'] = [];

        \pmssUserEnsurePlugins($this->pmssUserUpdateContext($home, $user));

        $this->assertTrue(!file_exists($settingsDir.'/retrackers.dat'));
        $this->assertTrue(is_dir($home.'/www/rutorrent/share/users/'.$user.'/torrents'));
        $this->assertTrue(is_dir($home.'/www/rutorrent/share/settings/rss'));
    }

}

}
