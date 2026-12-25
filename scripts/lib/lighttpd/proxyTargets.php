<?php
/** Where each managed per-account proxy route points right now, decided from live listener evidence. @license GPL-3.0-only */

require_once dirname(__DIR__).'/network/portOwner.php';
require_once dirname(__DIR__).'/portManager.php';
require_once __DIR__.'/delugeWebConf.php';
require_once __DIR__.'/dockerClientProxy.php';
require_once __DIR__.'/rcloneSocket.php';

/** The routes root renders, in the order their fragments are written. */
const PMSS_LIGHTTPD_PROXY_ROUTES = ['qbittorrent', 'deluge', 'rclone', 'invidious', 'transmission'];

/** The account's own on/off switch for each route's app, the same files the app watchdogs test. */
const PMSS_LIGHTTPD_PROXY_SWITCHES = ['qbittorrent' => '.qbittorrentEnable', 'deluge' => '.delugeEnable', 'rclone' => '.rcloneEnable'];

/** Where an enabled app's route points while nothing of the account listens: a socket path nothing binds, so the styled 503 page answers. */
function pmssLighttpdProxyIdleTarget(string $home, string $route): string
{
    return rtrim($home, '/').'/.lighttpd/'.$route.'-idle.sock';
}

/** A port marker holds a few digits: read at most 16 bytes of it, so the per-minute pass never loads an account-sized file. */
function pmssLighttpdProxyMarkerPort(string $path, int $min, int $max): ?int
{
    $raw = pmssReadRegularFileContentsVerified($path, null, 16);
    return $raw === null ? null : pmssNetworkPortParseDigits($raw, $min, $max);
}

/**
 * Decide each route's target: a port, a socket path, or null when the route has no fragment.
 *
 * An app the account has switched off has no route. For one switched on, a TCP route points at a port only while
 * the kernel shows the account's own uid listening on it; a port the account does not hold is not routed, and
 * until the listener is up the route is idle (a socket path nothing binds), so its page answers 503.
 * A running labelled Docker client owns its route, which holds its published port itself. Candidate ports are
 * tried in order: root's reservation for the native qBittorrent, the Deluge web config and the account's port markers.
 *
 * @return array<string, int|string|null>
 */
function pmssLighttpdProxyTargets(string $user, string $home, array $ops = []): array
{
    $targets = array_fill_keys(PMSS_LIGHTTPD_PROXY_ROUTES, null);
    $account = ($ops['account'] ?? 'posix_getpwnam')($user);
    $uid = is_array($account) && is_int($account['uid'] ?? null) ? $account['uid'] : 0;
    if ($uid < 1) return $targets;
    $holder = $ops['holder'] ?? pmssNetworkPortOwnerObserver($ops['tableRead'] ?? null);
    $portRead = $ops['port'] ?? 'pmssLighttpdProxyMarkerPort';
    // The first candidate the account itself listens on; an unreadable or foreign port is skipped.
    $firstOwn = static function (array $candidates) use ($holder, $uid): ?int {
        foreach ($candidates as $port) {
            if (is_int($port) && pmssNetworkPortInRange($port, 1024) && $holder($port, $uid) === 'own') return $port;
        }
        return null;
    };
    $docker = $ops['docker'] ?? 'pmssLighttpdDockerClientPort';
    $switched = $ops['switched'] ?? 'is_file';
    // A switched-off app has no route; a switched-on one has its live target, else its idle one.
    $route = static function (string $name, $live, bool $on) use ($home) {
        return $on ? ($live ?? pmssLighttpdProxyIdleTarget($home, $name)) : null;
    };

    $targets['qbittorrent'] = $docker($user, 'qbittorrent') ?? $route('qbittorrent', $firstOwn([
        $portRead(pmssPortManagerReservationPath().'/qbittorrent-'.$user, 1024, 65500),
        $portRead($home.'/.qbittorrentPort', 1024, 65500),
    ]), $switched($home.'/'.PMSS_LIGHTTPD_PROXY_SWITCHES['qbittorrent']));
    $webConf = ($ops['webConf'] ?? 'pmssDelugeReadWebConf')($home.'/.config/deluge/web.conf');
    $delugePort = $portRead($home.'/.delugePort', 1024, 65499);
    $targets['deluge'] = $route('deluge', $firstOwn([
        is_array($webConf) ? ($webConf['config']['port'] ?? null) : null,
        $portRead($home.'/.delugeWebPort', 1024, 65500),
        $delugePort === null ? null : $delugePort + 1,
    ]), $switched($home.'/'.PMSS_LIGHTTPD_PROXY_SWITCHES['deluge']));
    $targets['rclone'] = $route('rclone', ($ops['rcloneSocket'] ?? 'pmssLighttpdRcloneSocketLive')($home, $uid)
        ?? $firstOwn([$portRead($home.'/.rclonePort', 1024, 65500)]), $switched($home.'/'.PMSS_LIGHTTPD_PROXY_SWITCHES['rclone']));
    // The legacy private Invidious route needs a pinned port; with one it stays, idle or live.
    $pinned = $portRead($home.'/.invidiousPort', 1024, 65535);
    $targets['invidious'] = $route('invidious', $firstOwn([$pinned]), $pinned !== null);
    $targets['transmission'] = $docker($user, 'transmission');
    return $targets;
}
