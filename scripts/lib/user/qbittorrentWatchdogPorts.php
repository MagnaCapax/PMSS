<?php
/** Native qBittorrent config convergence after root port assignment. @license GPL-3.0-only */
require_once __DIR__.'/torrentPort.php';

/** A running daemon must exit before Qt's saved port can be changed safely. */
function pmssQbittorrentWatchdogPortDiffers(string $user, string $home, int $assigned): bool
{
    $path = $home.'/.config/qBittorrent/qBittorrent.conf';
    if (!pmssTorrentPortUserHomeContextIsSafe($user, $home) || !pmssUserFilePathIsSafe($path)) return false;
    $config = pmssReadRegularFileContents($path);
    if (!is_string($config)) return false;
    $port = trim((string) pmssQbittorrentWebUiValue($config, 'Port', pmssQbittorrentBuildVersion($home)), " \t\"");
    return $port !== '' && $port !== (string) $assigned;
}
