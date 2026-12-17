<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update.php';
require_once dirname(__DIR__, 2).'/update/users/context.php';
require_once dirname(__DIR__, 2).'/update/users/filesystem.php';
require_once dirname(__DIR__, 2).'/update/users/webRoot.php';

class UserPanelIndexFrameDataCompatRefreshTest extends TestCase
{
    private $homeRoot;
    private $home;
    private $user = 'panelusr';
    private $skelIndex;

    protected function setUp(): void
    {
        // The test owns its skeleton root: setUp and tearDown only ever write inside it, whatever the runner exported.
        $skelBase = $this->pmssMakeTempDir('pmss-panel-index-skel-');
        $this->pmssTrackEnvOverrides(['PMSS_SKEL_DIR' => $skelBase]);
        $this->assertSame($skelBase, \pmssSkeletonBase());

        $this->homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-panel-index-');
        $this->home = $this->pmssEnsureUserWebHome($this->homeRoot, $this->user);
        $this->skelIndex = $skelBase.'/www/index.php';

        $this->pmssWriteFile($this->skelIndex, self::FIXED_PANEL_INDEX);
    }

    protected function tearDown(): void
    {
        if (is_file($this->skelIndex)) {
            @unlink($this->skelIndex);
        }
    }

    public function testDetectorMatchesLegacyFrameDataMergeWithoutInitializer(): void
    {
        $this->assertTrue(\pmssUserPanelIndexNeedsFrameDataCompatRefresh(self::LEGACY_PANEL_INDEX));
    }

    public function testDetectorIgnoresInitializedPanelCopy(): void
    {
        $this->assertFalse(\pmssUserPanelIndexNeedsFrameDataCompatRefresh(self::CUSTOM_INITIALIZED_PANEL));
    }

    public function testRefreshReplacesLegacyPanelIndexFromSkeleton(): void
    {
        $this->pmssWriteRelativeFile($this->home, 'www/index.php', self::LEGACY_PANEL_INDEX);

        \pmssUserRefreshPanelIndexForFrameDataCompat($this->pmssUserHomeContext($this->homeRoot, $this->user));

        $this->assertEquals(self::FIXED_PANEL_INDEX, file_get_contents($this->home.'/www/index.php'));
    }

    public function testSkeletonApplyFlowRefreshesLegacyPanelIndexFromSkeleton(): void
    {
        $this->pmssWriteRelativeFile($this->home, 'www/index.php', self::LEGACY_PANEL_INDEX);

        \pmssUserApplySkeletonFiles($this->pmssUserHomeContext($this->homeRoot, $this->user));

        $this->assertEquals(self::FIXED_PANEL_INDEX, file_get_contents($this->home.'/www/index.php'));
    }

    public function testSkeletonApplyFlowRestoresDataAndWatchLinks(): void
    {
        $this->pmssEnsureDir($this->home.'/data');
        $this->pmssEnsureDir($this->home.'/watch');

        \pmssUserApplySkeletonFiles($this->pmssUserHomeContext($this->homeRoot, $this->user));

        $this->assertTrue(is_link($this->home.'/www/data'));
        $this->assertSame('../data', readlink($this->home.'/www/data'));
        $this->assertTrue(is_link($this->home.'/www/watch'));
        $this->assertSame('../watch', readlink($this->home.'/www/watch'));
    }

    public function testTargetedRefreshLeavesCustomInitializedPanelCopyAloneInIsolation(): void
    {
        $custom = self::CUSTOM_INITIALIZED_PANEL;
        $this->pmssWriteRelativeFile($this->home, 'www/index.php', $custom);

        // The full skeleton apply flow may still refresh this file via updateUserFile().
        \pmssUserRefreshPanelIndexForFrameDataCompat($this->pmssUserHomeContext($this->homeRoot, $this->user));

        $this->assertEquals($custom, file_get_contents($this->home.'/www/index.php'));
    }

    public function testRefreshSkipsSymlinkTarget(): void
    {
        // The file behind the link is a legacy panel copy, so only the link guard stands between it and a rewrite.
        $outside = $this->pmssMakeTempFile('pmss-panel-outside-');
        $this->pmssWriteFile($outside, self::LEGACY_PANEL_INDEX);
        @unlink($this->home.'/www/index.php');
        $this->pmssCreateSymlinkOrSkip($outside, $this->home.'/www/index.php');

        \pmssUserRefreshPanelIndexForFrameDataCompat($this->pmssUserHomeContext($this->homeRoot, $this->user));

        $this->assertTrue(is_link($this->home.'/www/index.php'));
        $this->assertEquals(self::LEGACY_PANEL_INDEX, file_get_contents($outside));
    }

    public function testRefreshSkipsUnrelatedFileMissingFrameDataMerge(): void
    {
        $custom = "<?php\n// User-owned custom panel.\necho 'ok';\n";
        $this->pmssWriteRelativeFile($this->home, 'www/index.php', $custom);

        \pmssUserRefreshPanelIndexForFrameDataCompat($this->pmssUserHomeContext($this->homeRoot, $this->user));

        $this->assertEquals($custom, file_get_contents($this->home.'/www/index.php'));
    }

    // Literal panel copies keep byte-for-byte expectations shared across scenarios.
    private const LEGACY_PANEL_INDEX = <<<'PHP'
<?php
$frames = array();
if (file_exists('../.customFrames')) {
    $frameArray = array('custom', 'Custom');
    $frameData[$frameArray[0]] = array('title' => $frameArray[1]);
}
$frames = array_merge($frames, $frameData);
PHP;

    private const CUSTOM_INITIALIZED_PANEL = <<<'PHP'
<?php
$frames = array();
$frameData = array();
if (file_exists('../.customFrames')) {
    $frameData['custom'] = array('title' => 'Custom');
}
$frames = array_merge($frames, $frameData);
echo 'custom';
PHP;

    private const FIXED_PANEL_INDEX = <<<'PHP'
<?php
function pmssFrameOpensInNewWindow(array $frame)
{
    return isset($frame['target']) && $frame['target'] === '_blank';
}

$frames = array();
$frameData = array();
if (file_exists('../.customFrames')) {
    $frameData['custom'] = array('title' => 'Custom');
}
$frames = array_merge($frames, $frameData);
PHP;
}
