<?php
/** Lock executable catalogs and path-boundary behavior in scripts/lib/arrRootGuard/catalog.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/arrRootGuard.php';

final class RootGuardCatalogCharacterizationTest extends TestCase
{
    public function testInstallOverridesPreserveApplicationsAndSystemBinaries(): void
    {
        $this->assertSame(['Lidarr', 'Prowlarr', 'Radarr', 'Readarr', 'Sonarr', 'Whisparr',
            'qBittorrent', 'Deluge', 'Transmission', 'Jellyfin', 'SABnzbd', 'rTorrent', 'Syncthing'],
            array_keys(\PMSS_ROOT_GUARD_APP_INSTALL_ROOTS));
        foreach (['/opt', '/fixture/install///', '', '/'] as $root) {
            $prefixes = \pmssRootGuardInstallPrefixes($root);
            foreach (\PMSS_ROOT_GUARD_APP_INSTALL_ROOTS as $app => $paths) {
                foreach ($paths as $index => $path) {
                    $expected = strpos($path, '/opt/') === 0 ? rtrim($root, '/').substr($path, 4) : $path;
                    $this->assertSame($expected, $prefixes[$app][$index]);
                    $this->assertSame($app, \pmssRootGuardAppForExe(rtrim($expected, '/'), $prefixes));
                }
            }
        }
    }

    /** Binary roots retain the same descendant matching as directory roots. */
    public function testPathMatchingAndFirstCatalogMatch(): void
    {
        foreach ([
            ['/opt/Radarr/', '/opt/Radarr', true], ['/opt/Radarr/', '/opt/Radarr/bin/app', true],
            ['/opt/Radarr/', '/opt/Radarr2/app', false], ['/opt/Radarr/', '/opt/radarr/app', false],
            ['/usr/bin/qbittorrent-nox', '/usr/bin/qbittorrent-nox/child', true],
            ['/usr/bin/qbittorrent-nox', '/usr/bin/qbittorrent-nox-helper', false],
            ['/', '/absolute', true], ['', '', true], ['', 'relative', false],
        ] as [$root, $exe, $expected]) {
            $this->assertSame($expected, \pmssRootGuardPathMatchesRoot($exe, $root));
        }
        $this->assertSame('first', \pmssRootGuardAppForExe('/fixture/app',
            ['first' => ['/fixture'], 'second' => ['/fixture/app']]));
        $this->assertSame(null, \pmssRootGuardAppForExe('/fixture/app', []));
    }

    public function testStandardPathsUseTheSameAnchoringWithoutSelectingLookalikes(): void
    {
        foreach (\PMSS_ROOT_GUARD_STANDARD_PATHS as $root) {
            $this->assertTrue(\pmssRootGuardExeIsStandardPath($root));
            $this->assertTrue(\pmssRootGuardExeIsStandardPath($root.'/fixture'));
        }
        foreach (['', 'usr/bin/app', '/optical/app', '/usr/library/app', '/bin-extra/app',
            '/fixture/app', '/home/fixtur01/.bin/app'] as $exe) {
            $this->assertFalse(\pmssRootGuardExeIsStandardPath($exe));
        }
    }
}
