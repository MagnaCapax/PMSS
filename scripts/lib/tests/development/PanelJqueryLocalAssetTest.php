<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/update.php';
require_once dirname(__DIR__, 2).'/update/users.php';

/** The panel serves its own jQuery 1.12.4 and reaches the CDN only as a fallback (GH #674, ADR 0339). */
class PanelJqueryLocalAssetTest extends FunctionObservationTestCase
{
    /**
     * Run the updater's skeleton delivery for a fresh account home. Its real file delivery copies from the repository skeleton;
     * only the steps outside file delivery (links, patches, traffic files) are stood in.
     *
     * @return array{0:string,1:array<int,string>,2:array<int,string>} the account home, the files delivered in order, the panel helper parts
     */
    private function deliveredSkeleton(): array
    {
        $user = $this->pmssCurrentOwner();
        $root = $this->pmssMakeTempDir('pmss-skeleton-delivery-');
        $home = $this->pmssEnsureDir($root.'/'.$user);
        $result = $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('SkeletonDeliveryRun',
            ['pmssUserApplySkeletonFiles', 'pmssUserPanelHelperFiles', 'pmssUserSkeletonHomeFiles', 'pmssUserSkeletonPanelFiles'],
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/update.php'), true).'; $GLOBALS["order"] = [];'
            .'function pmssUserContextIdentity($ctx) { return [$ctx["user"], $ctx["home"]]; }'
            .'function pmssTrafficLimitHomeArtifactReconcile($user, $root, $value, $log) {}'
            .'function pmssUserRefreshPanelIndexForFrameDataCompat($ctx) {} function pmssUserEnsureWebRootSymlinks($ctx) {} function pmssUserMigrateWebRootState($ctx) {}'
            .'function pmssUserRemoveLegacyOpenClawInstaller($user, $home) {} function pmssUserDeletePathIfPresent($path) {}'
            .'function pmssUserPatchWritableStrings($path, $patches) {} function pmssUserFilemanagerDownloadRows() { return [[], []]; }'
            .'function pmssUpdateUserRootStageCounts($user) { return [0, 0]; }'
            .'function updateUserFile($file, $user) { $GLOBALS["order"][] = $file; \updateUserFile($file, $user); }', [])
            .'\pmssTestingStdoutCapture(__NAMESPACE__."\\\\pmssUserApplySkeletonFiles", [["user" => '.var_export($user, true).', "home" => '.var_export($home, true).']]);'
            .'echo json_encode(["order" => $GLOBALS["order"], "parts" => pmssUserPanelHelperFiles("www/")]);',
            ['PMSS_SKEL_DIR' => $this->pmssRepoPath('etc/skel'), 'PMSS_HOME_DIR' => $root]);
        return [$home, $result['order'], $result['parts']];
    }

    /** The asset must reach existing accounts: an update delivers it to a home that lacks it, with the bundled bytes. */
    public function testLibraryIsDeliveredByTheUserManifest(): void
    {
        [$home] = $this->deliveredSkeleton();
        // The throttle startup helper rides the same delivery.
        foreach (['www/jquery.min.js', '.rtorrentThrottleInit.php'] as $file) {
            $this->assertTrue(is_file($home.'/'.$file), $file.' was not delivered to the account');
            $this->assertSame(sha1_file($this->pmssRepoPath('etc/skel/'.$file)), sha1_file($home.'/'.$file), $file);
        }
    }

    /** The panel page parts reach an existing account before scriptsInc.php, which requires them. */
    public function testPanelHelperPartsReachAccountsBeforeTheMonolith(): void
    {
        [$home, $order, $parts] = $this->deliveredSkeleton();
        $monolith = array_search('www/scriptsInc.php', $order, true);
        $this->assertTrue($monolith !== false, 'scriptsInc.php is not delivered');
        $this->assertTrue(count($parts) > 0);
        foreach ($parts as $part) {
            $position = array_search($part, $order, true);
            $this->assertTrue($position !== false && $position < $monolith, $part.' must be delivered before scriptsInc.php');
            $this->assertTrue(is_file($home.'/'.$part), $part.' is missing from the account');
        }
    }
}
