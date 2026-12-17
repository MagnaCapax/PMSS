<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/scripts/lib/rutorrentPlugins.php';

class CheckRutorrentPluginsTest extends TestCase
{
    protected function pmssTempDirFixtureArguments(): array { return ['tempDir', 'pmss-rutorrent-plugins-']; }

    public function testSyncUserRejectsInvalidUsername(): void
    {
        $paths = $this->pmssPaths();
        $this->pmssCreateUserTree('bad;user', true, false);

        $this->assertTrue(\pmssCheckRutorrentPluginsSyncUser('bad;user', 'allow=1', $paths) === false);
        $this->assertTrue(is_dir($paths['homeRoot'].'/bad;user/www/rutorrent/plugins/diskspace'), 'nothing may change');
    }

    /** The old plugin is gone, the new one is in place with owner-only write access, and other plugins stay. */
    public function testSyncUserRemovesDiskspaceInstallsQuotaAndWritesAccessIni(): void
    {
        $paths = $this->pmssPaths();
        $this->pmssCreateUserTree('fixtur01', true, false);
        $plugins = $paths['homeRoot'].'/fixtur01/www/rutorrent/plugins';
        $this->pmssWriteFile($plugins.'/diskspace/old.js', "old\n");
        $this->pmssWriteFile($plugins.'/other/keep.js', "keep\n");

        $this->assertTrue($this->pmssSync("allow=1\n"));

        $this->assertEquals("allow=1\n", (string) file_get_contents($paths['homeRoot'].'/fixtur01/www/rutorrent/conf/access.ini'));
        $this->assertFalse(file_exists($plugins.'/diskspace'));
        $this->assertEquals("quota\n", (string) file_get_contents($plugins.'/hddquota/quota.txt'));
        $this->assertEquals("keep\n", (string) file_get_contents($plugins.'/other/keep.js'));
        foreach (['/hddquota', '/hddquota/quota.txt'] as $path) {
            $this->assertEquals(0, fileperms($plugins.$path) & 0022, $path.' must not be writable by others');
        }
    }

    /** A plugins directory that leads out of the home receives nothing. */
    public function testSyncUserInstallsNothingThroughALinkedPluginDirectory(): void
    {
        $paths = $this->pmssPaths();
        $this->pmssCreateUserTree('fixtur01', false, false);
        $plugins = $paths['homeRoot'].'/fixtur01/www/rutorrent/plugins';
        $outside = $this->pmssMakeTempDir('pmss-rutorrent-plugins-outside-');
        $this->assertTrue(rmdir($plugins) && symlink($outside, $plugins));

        $this->assertFalse($this->pmssSync("allow=1\n"));
        $this->assertEquals(array('.', '..'), scandir($outside));
    }

    public function testSyncUserSkipsInstallWhenQuotaAlreadyExists(): void
    {
        $this->pmssCreateUserTree('fixtur01', false, true);

        $this->assertTrue($this->pmssSync("allow=1\n"));
        $this->assertFalse(file_exists($this->pmssPaths()['homeRoot'].'/fixtur01/www/rutorrent/plugins/hddquota/quota.txt'));
    }

    public function testSyncUserPreservesExistingAccessIniMode(): void
    {
        $paths = $this->pmssPaths();
        $this->pmssCreateUserTree('fixtur01', false, true);

        $accessPath = $paths['homeRoot'].'/fixtur01/www/rutorrent/conf/access.ini';
        $this->pmssWriteFile($accessPath, "allow=0\n");
        chmod($accessPath, 0640);

        $ok = \pmssCheckRutorrentPluginsSyncUser('fixtur01', "allow=1\n", $paths);

        $this->assertTrue($ok === true);
        $this->assertEquals("allow=1\n", (string) file_get_contents($accessPath));
        $this->assertEquals(0640, fileperms($accessPath) & 0777);
    }

    public function testSyncUserReturnsFalseWhenPluginDirectoryMissing(): void
    {
        $paths = $this->pmssPaths();
        $this->pmssEnsureDir($paths['homeRoot'].'/fixtur01/www/rutorrent/conf', 0755);

        $ok = \pmssCheckRutorrentPluginsSyncUser('fixtur01', "allow=1\n", $paths);

        $this->assertTrue($ok === false);
        $this->assertTrue(!is_file($paths['homeRoot'].'/fixtur01/www/rutorrent/conf/access.ini'));
    }

    public function testSyncUserReturnsFalseWhenAccessIniDirectoryMissing(): void
    {
        $paths = $this->pmssPaths();
        $this->pmssEnsureDir($paths['homeRoot'].'/fixtur01/www/rutorrent/plugins', 0755);
        $this->pmssEnsureDir($paths['skelRoot'].'/www/rutorrent/plugins/hddquota', 0755);

        $ok = \pmssCheckRutorrentPluginsSyncUser('fixtur01', "allow=1\n", $paths);

        $this->assertTrue($ok === false);
    }

    public function testSyncUserRejectsSymlinkedAccessIniTarget(): void
    {
        $paths = $this->pmssPaths();
        $this->pmssCreateUserTree('fixtur01', false, true);

        $outsideDir = $this->pmssMakeTempDir('pmss-rutorrent-access-target-');
        $outsidePath = $outsideDir.'/access.ini';
        $this->pmssWriteFile($outsidePath, "allow=0\n");

        $accessPath = $paths['homeRoot'].'/fixtur01/www/rutorrent/conf/access.ini';
        $this->pmssCreateSymlinkOrSkip($outsidePath, $accessPath);

        $ok = \pmssCheckRutorrentPluginsSyncUser('fixtur01', "allow=1\n", $paths);

        $this->assertTrue($ok === false);
        $this->assertEquals("allow=0\n", (string) file_get_contents($outsidePath));
        $this->assertTrue(is_link($accessPath));
    }

    /** Run the check for fixtur01 and keep its progress lines out of the test output. */
    private function pmssSync(string $accessIni): bool
    {
        ob_start();
        try {
            return \pmssCheckRutorrentPluginsSyncUser('fixtur01', $accessIni, $this->pmssPaths());
        } finally {
            ob_end_clean();
        }
    }

    private function pmssPaths(): array
    {
        return array(
            'homeRoot' => $this->tempDir.'/home',
            'skelRoot' => $this->tempDir.'/skel',
        );
    }

    private function pmssCreateUserTree(string $username, bool $withDiskspace, bool $withHddquota): void
    {
        $paths = $this->pmssPaths();
        $pluginsDir = $paths['homeRoot'].'/'.$username.'/www/rutorrent/plugins';
        $confDir = $paths['homeRoot'].'/'.$username.'/www/rutorrent/conf';
        $skelQuotaDir = $paths['skelRoot'].'/www/rutorrent/plugins/hddquota';

        $this->pmssEnsureDir($pluginsDir, 0755);
        $this->pmssEnsureDir($confDir, 0755);
        $this->pmssWriteFile($skelQuotaDir.'/quota.txt', "quota\n");

        if ($withDiskspace) {
            $this->pmssEnsureDir($pluginsDir.'/diskspace', 0755);
        }
        if ($withHddquota) {
            $this->pmssEnsureDir($pluginsDir.'/hddquota', 0755);
        }
    }
}
