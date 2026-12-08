<?php
/** Consumer executable catalogs and shared path classification. @license GPL-3.0-only */

/** Known system installation paths for consumer applications that must not run as root. */
const PMSS_ROOT_GUARD_APP_INSTALL_ROOTS = array(
    'Lidarr' => array('/opt/Lidarr/'),
    'Prowlarr' => array('/opt/Prowlarr/'),
    'Radarr' => array('/opt/Radarr/'),
    'Readarr' => array('/opt/Readarr/'),
    'Sonarr' => array('/opt/Sonarr/'),
    'Whisparr' => array('/opt/Whisparr/'),
    'qBittorrent' => array('/opt/qBittorrent/', '/usr/bin/qbittorrent-nox', '/usr/local/bin/qbittorrent-nox'),
    'Deluge' => array('/opt/Deluge/', '/usr/bin/deluged', '/usr/bin/deluge-web', '/usr/local/bin/deluged', '/usr/local/bin/deluge-web'),
    'Transmission' => array('/opt/Transmission/', '/usr/bin/transmission-daemon', '/usr/local/bin/transmission-daemon'),
    'Jellyfin' => array('/opt/Jellyfin/', '/usr/lib/jellyfin/'),
    'SABnzbd' => array('/opt/SABnzbd/', '/usr/bin/sabnzbdplus', '/usr/local/bin/sabnzbdplus'),
    'rTorrent' => array('/opt/rTorrent/', '/usr/local/bin/rtorrent', '/usr/bin/rtorrent'),
    'Syncthing' => array('/opt/Syncthing/', '/usr/bin/syncthing', '/usr/local/bin/syncthing'),
);

/** Default listeners for the supported Servarr applications. */
const PMSS_ROOT_GUARD_ARR_DEFAULT_PORTS = array(
    'Lidarr' => 8686,
    'Prowlarr' => 9696,
    'Radarr' => 7878,
    'Readarr' => 8787,
    'Sonarr' => 8989,
);

/** Paths treated as standard system locations for the alert-only unknown-process predicate. */
const PMSS_ROOT_GUARD_STANDARD_PATHS = array(
    '/usr/bin',
    '/usr/sbin',
    '/bin',
    '/sbin',
    '/usr/lib',
    '/usr/libexec',
    '/usr/local',
    '/opt',
);

/** Resolve every known consumer application path, allowing ARR tests to use a temp install root. */
function pmssRootGuardInstallPrefixes(string $installRoot = '/opt'): array
{
    $installRoot = rtrim($installRoot, '/');
    $prefixes = array();
    foreach (PMSS_ROOT_GUARD_APP_INSTALL_ROOTS as $app => $roots) {
        $prefixes[$app] = array();
        foreach ($roots as $root) {
            $prefixes[$app][] = strpos($root, '/opt/') === 0
                ? $installRoot.substr($root, 4)
                : $root;
        }
    }

    return $prefixes;
}

/** Return whether an executable path is exactly a known binary or lies under a known root. */
function pmssRootGuardPathMatchesRoot(string $exe, string $root): bool
{
    $root = rtrim($root, '/');
    return $exe === $root || strpos($exe, $root.'/') === 0;
}

/** Name any known consumer application for an executable path, or null when it is unknown. */
function pmssRootGuardAppForExe(string $exe, array $prefixes): ?string
{
    foreach ($prefixes as $app => $roots) {
        foreach ((array) $roots as $root) {
            if (pmssRootGuardPathMatchesRoot($exe, (string) $root)) {
                return (string) $app;
            }
        }
    }

    return null;
}

/** Return true when an executable path belongs to an allowed standard system location. */
function pmssRootGuardExeIsStandardPath(string $exe): bool
{
    return pmssRootGuardAppForExe($exe, ['standard' => PMSS_ROOT_GUARD_STANDARD_PATHS]) !== null;
}
