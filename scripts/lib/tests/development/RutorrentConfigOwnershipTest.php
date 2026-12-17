<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/scripts/lib/rutorrent/config.php';

class RutorrentConfigOwnershipTest extends TestCase
{
    /** Literal template shared by fresh-file and linked-destination scenarios. */
    private const CONFIG_TEMPLATE = <<<'PHP'
<?php
$scgi_host = "";
$tempDirectory = null;
$topDirectory = '/';
$log_file = '/tmp/errors.log';
PHP;

    public function testUpdateRutorrentConfigConvergesFreshFileOwnershipAndMode(): void
    {
        [$user, $uid, $gid] = $this->currentUserWithMatchingGroup();
        $configRoot = $this->pmssMakeTempDir('pmss-rutorrent-config-');
        $homeRoot = $this->pmssMakeTempDir('pmss-rutorrent-home-');
        $home = $this->pmssUserHomePath($homeRoot, $user);
        $confDir = $home.'/www/rutorrent/conf';

        $this->pmssEnsureDir($confDir);
        $this->pmssWriteFiles($configRoot, ['template.rutorrent.config' => self::CONFIG_TEMPLATE, 'template.rutorrent.access' => "allow = test\n"]);

        $this->pmssWithEnv(['PMSS_CONFIG_DIR' => $configRoot, 'PMSS_HOME_DIR' => $homeRoot], function () use ($user): void {
            \updateRutorrentConfig($user, 1);
        });

        foreach ([$confDir.'/config.php', $confDir.'/access.ini'] as $path) {
            $this->assertTrue(is_file($path), 'Expected ruTorrent config file to exist: '.$path);
            $this->assertSame(0750, fileperms($path) & 0777, 'Expected restricted mode on '.$path);
            $this->assertSame($uid, fileowner($path), 'Expected user owner on '.$path);
            $this->assertSame($gid, filegroup($path), 'Expected user group on '.$path);
        }

        $config = (string) file_get_contents($confDir.'/config.php');
        $this->assertStringContainsAllStrings(['$scgi_host = "unix://'.$home.'/.rtorrent.socket";',
            "\$tempDirectory = '{$home}/.tmp/';"], $config);
        $this->assertEquals("allow = test\n", (string) file_get_contents($confDir.'/access.ini'));
    }

    public function testUpdateRutorrentConfigUsesManagedWriterForBothFiles(): void
    {
        // Whichever of the two files the account has turned into a link, root writes through neither link.
        foreach (['config.php', 'access.ini'] as $linked) {
            [$user] = $this->currentUserWithMatchingGroup();
            $configRoot = $this->pmssMakeTempDir('pmss-rutorrent-config-');
            $homeRoot = $this->pmssMakeTempDir('pmss-rutorrent-home-');
            $confDir = $this->pmssUserHomePath($homeRoot, $user).'/www/rutorrent/conf';
            $this->pmssEnsureDir($confDir);
            $this->pmssWriteFiles($configRoot, ['template.rutorrent.config' => self::CONFIG_TEMPLATE, 'template.rutorrent.access' => "allow = test\n"]);
            $outside = $this->pmssWriteFile($configRoot.'/outside', 'keep');
            $this->assertTrue(symlink($outside, $confDir.'/'.$linked));

            $this->pmssWithEnv(['PMSS_CONFIG_DIR' => $configRoot, 'PMSS_HOME_DIR' => $homeRoot], function () use ($user): void {
                \updateRutorrentConfig($user, 1);
            });

            $this->assertSame('keep', (string) file_get_contents($outside), $linked.': the link target is not written');
            $this->assertTrue(is_link($confDir.'/'.$linked), $linked.': the link is not replaced');
        }
    }

    public function testUpdateRutorrentConfigLeavesLinkedConfigDestinationUntouched(): void
    {
        [$user] = $this->currentUserWithMatchingGroup();
        $configRoot = $this->pmssMakeTempDir('pmss-rutorrent-config-');
        $homeRoot = $this->pmssMakeTempDir('pmss-rutorrent-home-');
        $confDir = $this->pmssUserHomePath($homeRoot, $user).'/www/rutorrent/conf';
        $this->pmssEnsureDir($confDir);
        $this->pmssWriteFiles($configRoot, ['template.rutorrent.config' => self::CONFIG_TEMPLATE, 'template.rutorrent.access' => "allow = test\n"]);
        $outside = $this->pmssWriteFile($configRoot.'/outside', 'keep');
        $this->assertTrue(symlink($outside, $confDir.'/config.php'));

        $this->pmssWithEnv(['PMSS_CONFIG_DIR' => $configRoot, 'PMSS_HOME_DIR' => $homeRoot], function () use ($user): void {
            \updateRutorrentConfig($user, 1);
        });

        $this->assertSame('keep', (string) file_get_contents($outside));
        $this->assertTrue(is_link($confDir.'/config.php'));
        $this->assertFalse(file_exists($confDir.'/access.ini'));
    }

    /**
     * PMSS user homes assume same-named user and group accounts.
     *
     * @return array{0:string,1:int,2:int}
     */
    private function currentUserWithMatchingGroup(): array
    {
        if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid') || !function_exists('posix_getgrnam')) {
            throw new SkipTest('POSIX account helpers unavailable');
        }

        $pw = posix_getpwuid(posix_geteuid());
        if (!is_array($pw) || !isset($pw['name'], $pw['uid'])) {
            throw new SkipTest('Current user account unavailable');
        }

        $group = posix_getgrnam((string) $pw['name']);
        if (!is_array($group) || !isset($group['gid'])) {
            throw new SkipTest('Current user does not have a same-named group');
        }

        return [(string) $pw['name'], (int) $pw['uid'], (int) $group['gid']];
    }
}
