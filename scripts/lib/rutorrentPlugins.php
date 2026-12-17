<?php
/**
 * Helpers for ruTorrent plugin maintenance scripts.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/userLifecycle.php';
require_once __DIR__.'/lighttpd/userFileWrite.php';
require_once __DIR__.'/update/users.php';

/**
 * Synchronize legacy ruTorrent plugin state for one managed user.
 *
 * Removal and installation run as the account, like the plugin steps of the regular update (update/users/rutorrentAssets.php).
 *
 * @param array<string, string> $overrides
 */
function pmssCheckRutorrentPluginsSyncUser(string $username, string $accessIni, array $overrides = array()): bool
{
    if (!pmssValidateUsername($username)) {
        fwrite(STDERR, 'Skipping invalid username: '.substr($username, 0, 20)."\n");
        return false;
    }

    $home = rtrim((string) ($overrides['homeRoot'] ?? '/home'), '/').'/'.$username;
    $source = rtrim((string) ($overrides['skelRoot'] ?? '/etc/skel'), '/').'/www/rutorrent/plugins/hddquota';
    $pluginsDir = $home.'/www/rutorrent/plugins';
    $accessIniPath = $home.'/www/rutorrent/conf/access.ini';
    if (!is_dir($pluginsDir)) {
        return false;
    }

    $ok = true;

    if (file_exists($pluginsDir.'/diskspace')) {
        echo "Disk space exists - deleting!\n";
        $ok = pmssRutorrentAccountStep($username, $home, 'Removing diskspace plugin',
            'rm -rf -- '.escapeshellarg($pluginsDir.'/diskspace')) === 0;
    }

    if (!file_exists($pluginsDir.'/hddquota')) {
        echo "HDD Quota does not exist - adding!\n";
        $ok = pmssRutorrentInstallSkeletonTree($username, $home, $source, $pluginsDir, 'Installing hddquota plugin')
            && pmssRutorrentAccountStep($username, $home, 'Setting hddquota plugin permissions',
                pmssUserEntryChmodCommand($pluginsDir.'/hddquota', 0755, true)) === 0
            && $ok;
    }

    if (!is_dir(dirname($accessIniPath))) {
        return false;
    }

    return pmssReplaceUserFilePreservingMetadata($accessIniPath, $accessIni, 0666 & ~umask()) && $ok;
}
