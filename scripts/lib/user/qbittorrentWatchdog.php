<?php
/** Watchdog convergence keeps refusal recovery and observations independent of launch commands. */
require_once __DIR__.'/qbittorrentRestoreAccount.php';
require_once __DIR__.'/qbittorrentThrottleWatchdog.php';
require_once __DIR__.'/qbittorrentWatchdogPorts.php';

/** Observe once while running; while stopped repair even a previously refused config. */
function pmssQbittorrentWatchdogRunning(string $user, string $home, array $ops = []): bool
{
    $runningRead = $ops['running'] ?? static function (string $user): bool {
        return pmssTorrentClientLauncherLivenessPids($user, 'qbittorrent') !== [];
    };
    $account = $ops['account'] ?? 'pmssQbittorrentRestoreAsUser';
    $port = $ops['port'] ?? 'pmssQbittorrentPortEnsure';
    $auth = $ops['auth'] ?? 'pmssQbittorrentWebUiAuthEnsure';
    $managed = $ops['managed'] ?? static function (string $user, bool $running): void {
        pmssUserWatchdogApplyManagedConfigWhenStopped($user, $running, 'pmssQbittorrentApplyManagedConfig');
    };
    $running = $runningRead($user);
    $resolve = $ops['portResolve'] ?? 'pmssQbittorrentWatchdogPortResolve';
    $assigned = $resolve($user, $home);
    if ($assigned === null) return true;
    $repairNeeded = $ops['portRepairNeeded'] ?? 'pmssQbittorrentPortRepairNeeded';
    if ($running && ($repairNeeded($user, $home) || pmssQbittorrentWatchdogPortDiffers($user, $home, $assigned))) {
        $stop = $ops['portRepairStop'] ?? static function (string $user): void { pmssTorrentClientNativeStop($user, 'qbittorrent', 15); };
        $stop($user);
        // Qt saves on exit: defer restoration, writes and start until all daemons stop.
        $running = $runningRead($user);
        if ($running) return true;
    }
    // A WebUI bind failure can leave the torrent daemon running indefinitely.
    $collision = $ops['portCollision'] ?? 'pmssQbittorrentPortCollisionObserve';
    if ($running) $collision($user, $home);
    // Account observation logs the refusal transition once, when it creates the marker.
    if ($running && !$account($user, $home, true)) return true;
    if (!$running) {
        if (!$account($user, $home)) {
            // The account subprocess's private notice is otherwise invisible to cron.
            $log = $ops['log'] ?? 'pmssUserWatchdogLogTransition';
            $log($user, 'qBittorrent start deferred for '.$user.': account configuration preparation failed; check ~/.tmp, ~/.config/qBittorrent and the panel notice.', [
                'event' => 'qbittorrent_restore_failed', 'level' => 'WARN', 'user' => $user,
            ]);
            return true;
        }
        if (!$port($user, $home, $assigned)) return true;
    }
    if ($auth($user, $home)) $running = false;
    $managed($user, $running);
    $proxy = $ops['proxy'] ?? 'pmssQbittorrentWatchdogProxyEnsure';
    if (!$proxy($user, $home, $assigned)) return true;
    // Release the marker only after the account checks what the next binary will actually read.
    if (!$running && !$account($user, $home, false, true)) return true;
    $throttle = $ops['throttle'] ?? static function (string $user, bool $running) use ($home): bool {
        return pmssQbittorrentThrottleWatchdog($user, $home, $running);
    };
    return $throttle($user, $running);
}
