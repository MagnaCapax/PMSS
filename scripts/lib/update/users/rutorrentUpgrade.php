<?php
/** ruTorrent tree replacement with configuration and share-state preservation.
 * @license GPL-3.0-only
 * @author PMSS Team
 */

/**
 * Replace stale per-user ruTorrent trees with the current skeleton copy.
 *
 * @param array $ctx Per-user context from pmssBuildUserContext().
 */
function pmssUserUpgradeRutorrent(array $ctx): void
{
    [$user, $home] = pmssUserContextIdentity($ctx);
    $expectedSha   = $ctx['rutorrent_index_sha'];
    $rutorrentPath = "{$home}/www/rutorrent";
    $legacyPath    = "{$home}/www/oldRutorrent-3";
    $sharePath     = $rutorrentPath.'/share';
    $durableShare  = "{$home}/.local/share/pmss/rutorrent/share";
    $currentIndex = pmssReadRegularFileContentsVerified($rutorrentPath.'/index.html', null, 1048576);

    if ($expectedSha === ''
        || $currentIndex === null
        || file_exists($legacyPath)
        || $expectedSha === sha1($currentIndex)) {
        return;
    }

    $shareLink = pmssUserWebRootMigrationRelativeTarget($home, $sharePath, $durableShare);
    $usesDurableShare = is_link($sharePath)
        && is_string($shareLink)
        && @readlink($sharePath) === $shareLink
        && is_dir($durableShare)
        && !is_link($durableShare)
        && pmssPathTargetIsSafe($durableShare, true);
    if (is_link($sharePath) && !$usesDurableShare) {
        throw new RuntimeException('Refusing ruTorrent upgrade with an unexpected share symlink');
    }

    echo "****** Updating ruTorrent\n";
    echo "******* Backing up old as 'oldRutorrent-3'\n";
    if (pmssRutorrentAccountStep($user, $home, 'Backing up existing ruTorrent', sprintf('mv %s %s', escapeshellarg($rutorrentPath), escapeshellarg($legacyPath))) !== 0) {
        throw new RuntimeException('Unable to back up ruTorrent before upgrade');
    }
    echo "******* Copying new ruTorrent from skel\n";
    if (!pmssRutorrentInstallSkeletonTree($user, $home,
        pmssResolvePathFromEnv('PMSS_SKEL_DIR', '/etc/skel').'/www/rutorrent', "{$home}/www", 'Copying new ruTorrent from skel')) {
        throw new RuntimeException('Unable to copy ruTorrent skeleton during upgrade');
    }
    echo "******* Configuring\n";
    if (pmssRutorrentAccountStep(
        $user,
        $home,
        'Restoring ruTorrent config.php',
        sprintf('cp %s %s', escapeshellarg($legacyPath.'/conf/config.php'), escapeshellarg($rutorrentPath.'/conf/'))
    ) !== 0) {
        throw new RuntimeException('Unable to restore ruTorrent configuration');
    }

    // ADR 0041 makes the durable store authoritative; discard only the fresh skeleton placeholder.
    if (pmssRutorrentAccountStep($user, $home,
        $usesDurableShare ? 'Restoring durable ruTorrent share link' : 'Restoring ruTorrent share directory',
        $usesDurableShare ? sprintf(
            'rm -rf -- %1$s && ln -s -- %2$s %1$s',
            escapeshellarg($sharePath),
            escapeshellarg($shareLink)
        ) : sprintf('cp -r %s %s', escapeshellarg($legacyPath.'/share/.'), escapeshellarg($sharePath.'/'))) !== 0
        || ($usesDurableShare && (!is_link($sharePath) || @readlink($sharePath) !== $shareLink))) {
        throw new RuntimeException('Unable to restore ruTorrent share state');
    }

    updateRutorrentConfig($user, 1);
    pmssRutorrentAccountStep($user, $home, 'Setting ruTorrent permissions', pmssUserEntryChmodCommand($rutorrentPath, 0751, true));
}
