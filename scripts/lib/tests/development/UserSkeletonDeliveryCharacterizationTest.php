<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 3).'/cron/checkGui.php';

/** Lock the filesystem.php facade and checkGui.php sequences without touching account files. */
class UserSkeletonDeliveryCharacterizationTest extends FunctionObservationTestCase
{
    public function testFacadeLoadsEveryMaintenanceResponsibility(): void
    {
        foreach ([
            'filesystemPaths.php' => ['pmssUserPathWithinHomeRoot', 'pmssUserDeletePathIfPresent',
                'pmssUserRemoveLegacyOpenClawInstaller', 'pmssUserEnsureWebRootSymlinks'],
            'filesystemPatch.php' => ['pmssUserPatchWritableFile', 'pmssUserPatchWritableStrings', 'pmssUserFilemanagerDownloadRows'],
            'panelCompatibility.php' => ['pmssUserPanelIndexNeedsFrameDataCompatRefresh', 'pmssUserRefreshPanelIndexForFrameDataCompat'],
            'panelFiles.php' => ['pmssUserPanelHelperFiles'],
        ] as $module => $functions) {
            foreach ($functions as $function) {
                $this->assertSame($this->pmssRepoPath('scripts/lib/update/users/'.$module),
                    (new \ReflectionFunction($function))->getFileName());
            }
        }
    }

    public function testUpdaterPreservesCompleteManifestAndMaintenanceOrder(): void
    {
        $result = $this->trace('pmssUserApplySkeletonFiles', 'pmssUserApplySkeletonFiles(["user" => "fixtur01", "home" => "/fixture/home/fixtur01"]);');
        // Pin the helpers added by 9fd9423cc separately; keep the original 161-entry digest intact.
        $this->assertSame(179, count($result['files']));
        $this->pmssAssertArraySubsetSame([5 => 'bin/mediaStackProwlarr.sh', 6 => 'bin/mediaStackRadarr.sh',
            134 => 'www/statsCgroup.php', 135 => 'www/statsServer.php', 136 => 'www/statsMemoryRender.php',
            137 => 'www/statsLiveModel.php', 138 => 'www/statsLiveVisual.php', 139 => 'www/stats.php',
            140 => 'www/statsAccountResourcesState.php', 141 => 'www/statsAccountResourcesModel.php',
            142 => 'www/statsAccountResources.php',
            153 => 'www/rutorrent/plugins/erasedata/listGuard.php', 154 => 'www/rutorrent/plugins/erasedata/shared.php',
            155 => 'www/rutorrent/plugins/erasedata/update.php', 156 => 'www/rutorrent/plugins/erasedata/fin.sh',
            157 => 'www/rutorrent/plugins/erasedata/action.php',
            158 => 'www/rutorrent/plugins/geoip/geoipdat.php', 159 => 'www/rutorrent/plugins/geoip/init.php',
            160 => 'www/rutorrent/plugins/geoip/lookup.php'], $result['files']);
        $legacyFiles = $result['files'];
        // The geoip reader and its two plugin files sit right after the erasedata files; the erasedata list guard, matcher, worker,
        // writer and action sit right after plugins/theme/conf.php.
        array_splice($legacyFiles, 158, 3);
        array_splice($legacyFiles, 153, 5);
        // The Info resources table helpers (ADR 0362) sit right after stats.php.
        array_splice($legacyFiles, 140, 3);
        array_splice($legacyFiles, 134, 5);
        array_splice($legacyFiles, 5, 2);
        $this->assertSame('b68307caf292a15ed59d04a4b075bbfc0c9e9516c8944750d6eeba1dac835b89',
            hash('sha256', implode("\n", $legacyFiles)."\n"));
        $this->assertSame(['traffic', 'panel', 'links', 'migration', 'cleanup', 'delete', 'delete', 'delete',
            'delete', 'patch', 'glob', 'counts', 'log'], array_column($result['events'], 0));
        $this->assertSame(['/fixture/home/fixtur01/www/filemanager.php', 7], array_slice($result['events'][9], 1));
        $this->assertSame(['log', '[user:fixtur01] Root-stage skeleton delivery summary: 2 delivered, 1 failed'], end($result['events']));
    }

    /** A home-level file the updater owns is never carried from a transfer source (#1350). */
    public function testTransferKeepsTargetCopiesOfEveryHomeLevelManifestFile(): void
    {
        require_once dirname(__DIR__, 2).'/userTransfer/rsyncScripts.php';
        $result = $this->trace('pmssUserApplySkeletonFiles', 'pmssUserApplySkeletonFiles(["user" => "fixtur01", "home" => "/fixture/home/fixtur01"]);');
        $homeLevel = array_values(array_filter($result['files'], static function (string $file): bool { return strpos($file, 'www/') !== 0; }));
        $targetOwned = \pmssUserTransferTargetOwnedHomeFiles();
        sort($homeLevel);
        sort($targetOwned);
        $this->assertSame($homeLevel, $targetOwned);
    }

    public function testWatchdogPreservesAllTargetSourceAndLabelArguments(): void
    {
        $result = $this->trace('pmssCheckGuiMain', '$GLOBALS["rc"] = pmssCheckGuiMain([]);');
        $this->assertSame(0, $result['rc']);
        $expected = ['toggleAppCatalog.php', 'index.php', 'scriptsInc.php', 'welcomeMessage.php', 'scriptsIncFormat.php', 'scriptsIncFiles.php',
            'scriptsIncFrontend.php', 'scriptsIncBonus.php', 'scriptsIncCgroup.php', 'scriptsIncBackup.php',
            'scriptsIncRestoreTar.php', 'scriptsIncRestore.php', 'scriptsIncAppProcess.php', 'scriptsIncAppsHtml.php',
            'scriptsIncAppsStatus.php', 'scriptsIncActionJs.php'];
        $this->assertSame($expected, array_column($result['files'], 3));
        foreach ($result['files'] as $index => $args) {
            $this->assertSame(['/fixture/home/fixtur01/www/'.$expected[$index], '/etc/skel/www/'.$expected[$index],
                'fixtur01', $expected[$index], '/fixture/home/fixtur01'], $args);
        }
        $this->assertSame(['reconcile', 'directory', 'directory'], array_column($result['events'], 0));
    }

    public function testStringPatchesRetainShieldingOrderingAndNoOpWrites(): void
    {
        $sentinel = '__PMSS_PATCHED_'.sha1('patched legacy').'__';
        foreach ([
            ['legacy', [['legacy', 'patched legacy']], 'patched legacy'],
            ['patched legacy legacy', [['legacy', 'patched legacy']], 'patched legacy patched legacy'],
            [$sentinel.' legacy patched legacy', [['legacy', 'patched legacy']], $sentinel.' patched legacy patched legacy'],
            ['abab', [['ab', 'bab']], 'abab'],
            ['legacy', [['legacy', 'middle'], ['middle', 'final']], 'final'],
            ['patched', [['legacy', 'patched']], 'patched'],
            ['', [['legacy', 'patched']], ''],
            ['legacy', [['', 'patched']], 'legacy'],
            ['legacy', [['legacy', '']], ''],
            ['legacy', [], 'legacy'],
        ] as [$content, $pairs, $expected]) {
            $replacements = array_map(static function ($pair): array { return ['legacy' => $pair[0], 'patched' => $pair[1]]; }, $pairs);
            $result = $this->trace('pmssUserPatchWritableStrings', '$GLOBALS["content"] = '.var_export($content, true).';'
                .'pmssUserPatchWritableStrings("/fixture/home/fixtur01/file", '.var_export($replacements, true).');');
            $this->pmssAssertArraySubsetSame(['content' => $expected, 'events' => $expected !== $content ? [['write']] : []], $result);
        }
    }

    /** Export the real functions; every effect below records arguments in memory. */
    private function trace(string $entry, string $call): array
    {
        $script = <<<'PHP'
$GLOBALS['files'] = $GLOBALS['events'] = [];
$GLOBALS['content'] = null;
$GLOBALS['rc'] = null;
class Logger { function __construct($path) {} function msg($message) {} }
function pmssUserContextIdentity($ctx) { return [$ctx['user'], $ctx['home']]; }
function pmssTrafficLimitHomeArtifactReconcile($user, $root, $value, $log) { $GLOBALS['events'][] = ['traffic']; }
function pmssUserRefreshPanelIndexForFrameDataCompat($ctx) { $GLOBALS['events'][] = ['panel']; }
function pmssUserEnsureWebRootSymlinks($ctx) { $GLOBALS['events'][] = ['links']; }
function pmssUserMigrateWebRootState($ctx) { $GLOBALS['events'][] = ['migration']; }
function updateUserFile($file, $user) { $GLOBALS['files'][] = $file; }
function pmssUserRemoveLegacyOpenClawInstaller($user, $home) { $GLOBALS['events'][] = ['cleanup']; }
function pmssUserDeletePathIfPresent($path) { $GLOBALS['events'][] = ['delete', $path]; }
function pmssUserPatchWritableStrings($path, $patches) { $GLOBALS['events'][] = ['patch', $path, count($patches)]; }
function pmssUserFilemanagerDownloadRows() { return [[], []]; }
function pmssSkeletonBase() { return '/fixture/skel'; }
function glob($pattern) { $GLOBALS['events'][] = ['glob', $pattern]; return []; }
function pmssUpdateUserRootStageCounts($user) { $GLOBALS['events'][] = ['counts']; return [2, 1]; }
function logMessage($message) { $GLOBALS['events'][] = ['log', $message]; }
function pmssResolvePathFromEnv($key, $default) { return '/fixture/home'; }
function pmssManagedHomeUsersList() { return ['fixtur01']; }
function pmssCheckGuiManagedUserNameNormalize($raw) { return $raw; }
function file_exists($path) { return false; }
function is_dir($path) { return true; }
function is_link($path) { return false; }
function pmssCheckGuiWebRootReconcileIfSentinelMissing($user, $home, $log) { $GLOBALS['events'][] = ['reconcile']; }
function pmssCheckGuiEnsureUserDirectory($path, $user, $label, $log, $home) { $GLOBALS['events'][] = ['directory', $label]; return true; }
function pmssCheckGuiRestoreUserFile($target, $source, $user, $label, $log, $home) { $GLOBALS['files'][] = [$target, $source, $user, $label, $home]; }
function pmssUserPathWithinHomeRoot($path) { return true; }
function pmssReadRegularFileContents($path) { return $GLOBALS['content']; }
function pmssReplaceUserFilePreservingMetadata($path, $content) { $GLOBALS['content'] = $content; $GLOBALS['events'][] = ['write']; }
PHP;
        // The patch scenario needs the implementation in place of its orchestration stub.
        if ($entry === 'pmssUserPatchWritableStrings') {
            $script = str_replace("function pmssUserPatchWritableStrings(\$path, \$patches) { \$GLOBALS['events'][] = ['patch', \$path, count(\$patches)]; }", '', $script);
        }
        return $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('UserSkeletonDeliveryFixture', array_merge($entry === 'pmssUserPatchWritableStrings'
            ? ['pmssUserPatchWritableFile'] : [], ['pmssUserPanelHelperFiles', $entry]), $script, [])
            .$call.'echo json_encode(array_intersect_key($GLOBALS, array_flip(["files", "events", "content", "rc"])));');
    }
}
