<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class SkeletonWebLocalAssetTest extends TestCase
{
    public function testLighttpdTemplateEnablesRemoteFrames(): void
    {
        // Reverted #601 per operator directive 2026-06-03: remote guiFrames is the
        // PRIMARY on-load GUI auto-update path, local frames are the FAILOVER. The
        // template must NOT set PMSS_DISABLE_REMOTE_FRAMES, so the per-user php-cgi
        // environment leaves remote frames enabled. (Safe re-enable precondition:
        // web4 serves current files via the daily guiv sync cron — see
        // /home/billing/scripts/sync-guiv-from-pmss.sh.)
        $this->pmssAssertRepoFileNotContainsStrings(
            'etc/seedbox/config/template.lighttpd',
            ['PMSS_DISABLE_REMOTE_FRAMES'],
            'lighttpd template must NOT disable remote frames (remote is primary, local is failover): '
        );
    }

    /** Run the real per-account skeleton delivery over the shipped skeleton into a temp home; return that home. */
    private function pmssDeliverSkeletonToTempHome(): string
    {
        $user = $this->pmssCurrentOwner();
        $this->assertTrue($user !== '', 'the delivery needs the name of the account running the test');
        $homeRoot = $this->pmssMakeTempDir('pmss-skel-delivery-', 0755);
        $home = $this->pmssEnsureDir($homeRoot.'/'.$user);
        $run = $this->pmssExecInlinePhp(
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/update.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/update/users.php'), true).';'
            .'pmssUserApplySkeletonFiles(["user" => '.var_export($user, true).', "home" => '.var_export($home, true).']);',
            ['PMSS_SKEL_DIR' => $this->pmssRepoPath('etc/skel'), 'PMSS_HOME_DIR' => $homeRoot, 'PMSS_TEST_MODE' => '1']
        );
        $this->assertSame(0, $run['rc'], 'skeleton delivery failed: '.substr($run['output'], -400));

        return $home;
    }

    /** @return array<int, string> every regular file under the home, relative to it */
    private function pmssDeliveredFiles(string $home): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($home, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $files[] = substr($file->getPathname(), strlen($home) + 1);
            }
        }
        sort($files);

        return $files;
    }

    /**
     * The delivery that update.php runs for every account must hand over the panel, its stylesheets and scripts, the ruTorrent
     * erase-data guard and the media-stack installers, and every file it delivers must be the skeleton's own bytes.
     */
    public function testUserFilesystemSyncIncludesBundledGuiAssets(): void
    {
        $home = $this->pmssDeliverSkeletonToTempHome();
        $skeleton = $this->pmssRepoPath('etc/skel');
        $delivered = $this->pmssDeliveredFiles($home);
        $this->assertTrue($delivered !== [], 'nothing was delivered');
        foreach ($delivered as $file) {
            $this->assertTrue(is_file($skeleton.'/'.$file), $file.' was delivered but is not in the skeleton');
            $this->assertSame(file_get_contents($skeleton.'/'.$file), file_get_contents($home.'/'.$file), $file.' differs from its skeleton copy');
        }

        $mustArrive = array_merge(
            array_map(static function (string $name): string { return 'www/'.$name; }, ['scriptsInc.php', 'apps.php', 'deluge.php',
                'error-503.html', 'filemanager.php', 'info.php', 'index.php', 'jquery.tabs.css', 'mediaStack.php', 'panelSessionStore.php',
                'panelSessionAuth.php', 'panelSessionPage.php', 'panelSession.php', 'panelSessionLogin.php', 'panelSessionLogout.php',
                'pmssTabs.js', 'qbittorrent.php', 'transmission.php', 'rclone.php', 'screen.css', 'stats.php', 'statsHelpers.php',
                'welcome.php', 'statsCgroup.php', 'statsServer.php', 'statsMemoryRender.php', 'statsLiveModel.php', 'statsLiveVisual.php',
                'statsAccountResources.php', 'statsAccountResourcesModel.php', 'statsAccountResourcesState.php']),
            array_map(static function (string $name): string { return 'www/rutorrent/plugins/erasedata/'.$name; },
                ['listGuard.php', 'shared.php', 'update.php', 'fin.sh', 'action.php']),
            ['bin/mediaStackProwlarr.sh', 'bin/mediaStackRadarr.sh', 'bin/mediaStackLinks.sh']
        );
        $this->assertSame([], array_values(array_diff($mustArrive, $delivered)), 'files every account must receive are not delivered');
    }

    /**
     * Self-containment safeguard (GH#423): a relative .css/.js asset that a delivered panel page loads must be in the account's
     * home after delivery, or the browser gets a 404 and the dashboard is unstyled.
     */
    public function testReferencedLocalAssetsAreDeliverableViaManifest(): void
    {
        $home = $this->pmssDeliverSkeletonToTempHome();
        $referenced = 0;
        $missing = [];
        foreach (['index.php', 'welcome.php', 'info.php'] as $page) {
            $this->assertTrue(is_file($home.'/www/'.$page), $page.' was not delivered');
            preg_match_all('/(?:src|href)="(?!https?:)(?!\/)([^"?]+\.(?:css|js))(?:\?[^"]*)?"/', (string) file_get_contents($home.'/www/'.$page), $matches);
            foreach (array_unique($matches[1]) as $asset) {
                $referenced++;
                if (!is_file($home.'/www/'.$asset)) {
                    $missing[] = $page.' loads "'.$asset.'" but the delivery did not put it in the account';
                }
            }
        }
        $this->assertTrue($referenced > 0, 'the panel pages load no local stylesheet or script, so the check proved nothing');
        $this->assertSame([], $missing);
    }
}
