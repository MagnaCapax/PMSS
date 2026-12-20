<?php
/**
 * @domain user home maintenance — skeleton, files, permissions
 *
 * User home maintenance helpers for update-step2.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
require_once dirname(__DIR__, 2).'/pathSafety.php';
require_once dirname(__DIR__, 2).'/lighttpd/userFileWrite.php';
require_once dirname(__DIR__, 2).'/user/trafficLimit.php';
require_once dirname(__DIR__, 2).'/user/directories.php';
require_once dirname(__DIR__, 2).'/user/identity.php';

pmssRequireRelativeFiles(__DIR__, ['filesystemPaths.php', 'filesystemPatch.php', 'panelCompatibility.php', 'skeletonPanelFiles.php']);

/** Converge managed files in their historical order, then apply tenant-copy repairs. */
function pmssUserApplySkeletonFiles(array $ctx): void
{
    [$user, $home] = pmssUserContextIdentity($ctx);
    pmssTrafficLimitHomeArtifactReconcile(
        $user,
        dirname($home),
        null,
        static function (string $message) use ($user): void {
            logMessage("[user:{$user}] {$message}");
        }
    );
    pmssUserRefreshPanelIndexForFrameDataCompat($ctx);
    pmssUserEnsureWebRootSymlinks($ctx);
    pmssUserMigrateWebRootState($ctx);

    $legacyDownloadHeaderBlock = <<<'PHP'
    if (strstr($_SERVER['HTTP_USER_AGENT'], "MSIE")) {
        $fileName = preg_replace('/\./', '%2e', $fileName, substr_count($fileName, '.') - 1);
        header("Content-Disposition: $contentDisposition;filename=\"$fileName\"");
    } else {
        header("Content-Disposition: $contentDisposition;filename=\"$fileName\"");
    }
PHP;
    foreach (array_merge(pmssUserSkeletonHomeFiles(), pmssUserSkeletonPanelFiles()) as $file) {
        updateUserFile($file, $user);
    }

    pmssUserRemoveLegacyOpenClawInstaller($user, $home);

    // Remove the obsolete explorer and dead extsearch engines from tenant copies
    // until the frozen skeleton ruTorrent tree can be curated directly.
    foreach ([
        $home.'/www/phpXplorer',
        $home.'/www/rutorrent/plugins/extsearch/engines/RARbgTorrentAPI.php',
        $home.'/www/rutorrent/plugins/extsearch/engines/Demonoid.php',
        $home.'/www/rutorrent/plugins/extsearch/engines/KAT.php',
    ] as $path) {
        pmssUserDeletePathIfPresent($path);
    }

    // Patch tenant copies until the frozen skeleton filemanager source can be
    // updated upstream without touching the locked tree.
    pmssUserPatchWritableStrings(
        $home.'/www/filemanager.php',
        array_merge([
            ['legacy' => '        ob_flush();', 'patched' => '        @ob_flush();'],
            ['legacy' => 'https://ajax.googleapis.com/ajax/libs/jquery/3.5.1/jquery.slim.min.js', 'patched' => 'https://ajax.googleapis.com/ajax/libs/jquery/3.7.1/jquery.slim.min.js'],
            ['legacy' => 'https://ajax.googleapis.com/ajax/libs/jquery/3.5.1/jquery.min.js', 'patched' => 'https://ajax.googleapis.com/ajax/libs/jquery/3.7.1/jquery.min.js'],
            ['legacy' => 'https://cdn.datatables.net/1.10.21/js/jquery.dataTables.min.js', 'patched' => 'https://cdn.datatables.net/2.0.8/js/dataTables.min.js'],
            ['legacy' => $legacyDownloadHeaderBlock, 'patched' => '    header("Content-Disposition: $contentDisposition;filename=\"$fileName\"");'],
        ], pmssUserFilemanagerDownloadRows())
    );

    $skelBase = pmssSkeletonBase();
    foreach (glob($skelBase.'/www/rutorrent/plugins/hddquota/*') ?: [] as $file) {
        $relative = strpos($file, $skelBase.'/') === 0 ? substr($file, strlen($skelBase) + 1) : str_replace('/etc/skel/', '', $file);
        updateUserFile($relative, $user);
    }

    [$delivered, $failed] = pmssUpdateUserRootStageCounts($user);
    if ($delivered + $failed > 0) {
        logMessage("[user:{$user}] Root-stage skeleton delivery summary: {$delivered} delivered, {$failed} failed");
    }
}
