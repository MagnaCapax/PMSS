<?php
/** ruTorrent plugin cleanup, directory repair and missing theme installation.
 * @license GPL-3.0-only
 * @author PMSS Team
 */

/**
 * Keep ruTorrent plugin maintenance in the main user update module.
 */
function pmssUserEnsurePlugins(array $ctx): void
{
    [$user, $home] = pmssUserContextIdentity($ctx);

    if (file_exists("{$home}/www/rutorrent/plugins/cpuload")) {
        pmssRutorrentAccountStep($user, $home, 'Removing deprecated cpuload plugin', 'rm -rf -- '.escapeshellarg("{$home}/www/rutorrent/plugins/cpuload"));
    }

    $unpackPath = "{$home}/www/rutorrent/plugins/unpack";
    if (!file_exists($unpackPath)) {
        $source = pmssResolvePathFromEnv('PMSS_SKEL_DIR', '/etc/skel').'/www/rutorrent/plugins/unpack';
        if (pmssRutorrentInstallSkeletonTree($user, $home, $source, dirname($unpackPath), 'Installing unpack plugin')) {
            pmssRutorrentAccountStep($user, $home, 'Setting unpack plugin permissions', pmssUserEntryChmodCommand($unpackPath, 0755, true));
        }
    }

    $userShareDir = "{$home}/www/rutorrent/share/users/{$user}";
    $retrackerConfigPath = "{$userShareDir}/settings";
    $retrackerFile = "{$retrackerConfigPath}/retrackers.dat";
    $retrackerContent = pmssReadRegularFileContentsVerified($retrackerFile, null, 1048576);
    if (is_string($retrackerContent)
        && in_array(sha1(trim($retrackerContent)), ['9958caa274c2df67ea6702772821856365bc1201', 'dd10dc08de4cc9a55f554d98bc0ee8c85666b63a'], true)) {
        pmssRutorrentAccountStep($user, $home, 'Removing legacy retrackers', 'rm -f -- '.escapeshellarg($retrackerFile));
    }

    if (!file_exists($userShareDir.'/torrents') && file_exists($userShareDir)) {
        pmssRutorrentAccountStep($user, $home, 'Creating ruTorrent torrents directory', sprintf('mkdir -p %s', escapeshellarg($userShareDir.'/torrents')));
    }

    $rssDir = "{$home}/www/rutorrent/share/settings/rss";
    if (!file_exists($rssDir)) {
        pmssRutorrentAccountStep($user, $home, 'Creating ruTorrent RSS settings directory', sprintf('mkdir -p %s', escapeshellarg($rssDir)));
        echo "\t*** Created RSS Settings folder\n";
    }
}

/**
 * Refresh bundled ruTorrent theme assets from the skeleton tree.
 *
 * @param array $ctx Per-user context from pmssBuildUserContext().
 */
function pmssUserUpdateThemes(array $ctx): void
{
    [$user, $home] = pmssUserContextIdentity($ctx);

    $themesPath = "{$home}/www/rutorrent/plugins/theme/themes/";
    $skelThemesPath = pmssResolvePathFromEnv('PMSS_SKEL_DIR', '/etc/skel').'/www/rutorrent/plugins/theme/themes/';
    foreach (['Agent34','Agent46','OblivionBlue','FlatUI_Dark','FlatUI_Light','FlatUI_Material','MaterialDesign','club-QuickBox'] as $theme) {
        if (file_exists($themesPath.$theme)) {
            continue;
        }

        pmssRutorrentInstallSkeletonTree($user, $home, $skelThemesPath.$theme,
            rtrim($themesPath, '/'), "Installing ruTorrent theme {$theme}");
    }
}
