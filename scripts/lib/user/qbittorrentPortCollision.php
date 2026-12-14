<?php
/** Read-only evidence of another account occupying a native qBittorrent WebUI port.
 * @license GPL-3.0-only
 */
require_once __DIR__.'/../userLifecycle.php';
require_once __DIR__.'/../network/portHolder.php';

/** Match only IPv4 listeners reachable through the existing loopback proxy. */
function pmssQbittorrentPortHasForeignListener(string $table, int $port, int $uid): bool
{
    return pmssNetworkPortForeignListenerUid($table, $port, $uid) !== null;
}

/** One snapshot per watchdog process avoids a kernel table read per account. */
function pmssQbittorrentPortSocketTableRead(): ?string
{
    return pmssNetworkPortSocketTableRead();
}

/** Log positive foreign-owner evidence without changing ports, configs or process state. */
function pmssQbittorrentPortCollisionObserve(string $user, string $home, array $ops = []): bool
{
    if (!pmssTorrentPortUserHomeContextIsSafe($user, $home)) return false;
    $port = pmssTorrentPortExpectedRead($home.'/.qbittorrentPort');
    $accountRead = $ops['account'] ?? 'posix_getpwnam';
    $account = $accountRead($user);
    if ($port === null || !is_array($account) || !is_int($account['uid'] ?? null) || $account['uid'] < 1) return false;
    $read = $ops['read'] ?? 'pmssQbittorrentPortSocketTableRead';
    $table = $read();
    // Missing proc access (including tenant socket-table privacy) is inconclusive.
    if (!is_string($table) || !pmssQbittorrentPortHasForeignListener($table, $port, $account['uid'])) return false;
    $log = $ops['log'] ?? static function (string $user, int $port): void {
        pmssUserLifecycleContextLog('port', 'collision', $user, [
            'status' => 'WARN', 'service' => 'qbittorrent', 'port' => $port,
            'message' => 'Assigned qBittorrent WebUI port has a foreign IPv4 listener; automatic reassignment is unavailable.',
        ]);
    };
    $log($user, $port);
    return true;
}
