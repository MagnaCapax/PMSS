#!/usr/bin/env php
<?php
/**
 * checkRtorrent.php - Cron watchdog for per-user rTorrent instances.
 *
 * Monitors rTorrent health across all users and fixes missing, duplicated, or
 * SCGI-unresponsive processes. Runs from root cron and logs interventions to
 * stdout plus per-user PMSS logs.
 *
 * @author    Aleksi Ursin <123067457+MagnaCapax@users.noreply.github.com>
 * @copyright 2010-2025 Magna Capax Finland Oy
 * @license   Proprietary
 */

require_once __DIR__.'/../lib/cli/optionParser.php';
require_once __DIR__.'/../lib/runtime.php';
require_once __DIR__.'/../lib/rtorrent/watchdog.php';

[$debug] = pmssCliArgvDebugSplit($argv ?? null);

// Grace periods for transient conditions (seconds).
define('PMSS_RTORRENT_MISSING_GRACE', 180);
define('PMSS_RTORRENT_UNRESPONSIVE_GRACE', 120);
define('PMSS_RTORRENT_ACCEPT_QUEUE_WEDGE_CYCLES', 3);
define('PMSS_RTORRENT_START_FAILURE_SESSION_RESET', 3);
define('PMSS_RTORRENT_START_FAILURE_ESCALATE', 6);

// --- Main execution ---

// Keep the handle for the whole run — an unassigned handle is closed at end
// of statement, which releases the flock and voids the guard.
$pmssCheckRtorrentLock = pmssCronLockAcquire('checkRtorrent', static function (string $message) use ($debug): void {
    pmssCheckRtorrentLog($message, false, $debug);
});

pmssCheckRtorrentLog('Checking rTorrent instances', false, $debug);

$listUsersResult = pmssListManagedUsersResult('/scripts/listUsers.php');
if ((int) $listUsersResult['exitCode'] !== 0) {
    pmssCheckRtorrentLog('ERROR: listUsers.php failed (rc='.(int) $listUsersResult['exitCode'].'); aborting run', true, $debug);
    exit(1);
}
$users = $listUsersResult['users'];

$changedConfig = [];
$stateDir = '/run/pmss';
if (!pmssDirEnsureExists($stateDir, 0700)) {
    pmssCheckRtorrentLog('ERROR: failed to create runtime state directory: '.$stateDir, true, $debug);
    exit(1);
}

// Create logging callback for restart helper.
$logCallback = function (string $msg, bool $force) use ($debug): void {
    pmssCheckRtorrentLog($msg, $force, $debug);
};

// Confirms healthy accounts without two host-wide process walks each; any other shape is observed live.
$processSnapshot = pmssUserWatchdogSnapshotRead();

foreach ($users as $user) {

    $home = '/home/'.$user;
    if (!is_dir($home)) {
        pmssCheckRtorrentLog("Skipping {$user}: home missing", false, $debug);
        continue;
    }

    // Suspended or moved users: kill only rtorrent and executor — not all user processes (see GH#210).
    if (pmssUserServicesParked($user)) {
        $targets = rtorrentProcessKillManagedPids($user, SIGKILL);
        pmssCheckRtorrentLogBoth($user, "suspended or moved; cleanup signal requested (signal=KILL targets={$targets})", $debug);
        continue;
    }

    // Per-user rtorrent opt-out: the `.rtorrentDisable` marker means "stop and stay stopped"
    // (GH#470). A disabled user is NOT suspended (web root is fine), so this is a separate
    // check. Graceful TERM (not -9) lets rtorrent save its session; re-enable = remove the
    // marker and the watchdog restarts within PMSS_RTORRENT_MISSING_GRACE.
    // is_link first: root must not follow a tenant-planted link (existence oracle on root-only paths).
    if (is_link($home.'/.rtorrentDisable') || is_file($home.'/.rtorrentDisable')) {
        $targets = rtorrentProcessKillManagedPids($user, SIGTERM);
        pmssCheckRtorrentLogBoth($user, "rtorrent disabled by user (.rtorrentDisable); cleanup signal requested (signal=TERM targets={$targets})", $debug);
        // The panel route needs the rc even while rTorrent stays off (GH#1138): repair it, start nothing.
        $repair = pmssCheckRtorrentOptOutRepair(
            $user,
            $home,
            $stateDir,
            static function (string $repairUser, string $repairHome) use ($debug): bool {
                return pmssCheckRtorrentRecoverMissingConfig($repairUser, $repairHome, $debug);
            },
            static function (string $repairUser): bool {
                $route = pmssUserWatchdogCommandRun(
                    pmssBuildCommand('/scripts/util/createNginxConfig.php', ['--user', $repairUser, '--reload']),
                    120,
                    $repairUser,
                    'rtorrent'
                );
                return !$route['timed_out'] && $route['rc'] === 0;
            }
        );
        if ($repair !== 'healthy' && $repair !== 'throttled') {
            pmssCheckRtorrentLogBoth($user, "rtorrent disabled; panel route repair: {$repair}", $debug);
        }
        continue;
    }
    if (pmssUserWatchdogBackoffActive($user, 'rtorrent')) continue;

    if (!is_file($home.'/.rtorrent.rc')) {
        if (!pmssCheckRtorrentRecoverMissingConfig($user, $home, $debug)) {
            continue;
        }
    } elseif (function_exists('posix_getpwuid')) {
        // Tamper detection: provisioning writes .rtorrent.rc root-owned, so
        // user ownership means it was replaced. Collected here because every
        // process-state branch below continues out of the loop iteration.
        $owner = @posix_getpwuid(@fileowner($home.'/.rtorrent.rc'));
        if (is_array($owner) && isset($owner['name']) && $owner['name'] !== 'root') {
            $changedConfig[] = $user.' -> '.$owner['name'];
        }
    }

    $healthy = rtorrentProcessHealthyFromSnapshot($processSnapshot, $user);
    $executor = $healthy['executor'] ?? rtorrentProcessExecutorPids($user);
    $executorPhpPids = $executor['php'];
    $executorScreenPids = $executor['screen'];
    $executorAllPids = $executor['all'];
    $rtorrentPids = $healthy['rtorrent'] ?? pmssUserWatchdogProcessPids($user, '^rtorrent');
    $executorPresent = !empty($executorPhpPids);

    $state = rtorrentProcessWatchdogStatePaths($stateDir, $user);
    rtorrentProcessClearResolvedWatchdogState($state, !empty($rtorrentPids), $executorPresent);

    if (count($executorPhpPids) > 1 || count($executorScreenPids) > 1 || count($rtorrentPids) > 1) {
        pmssCheckRtorrentLogBoth(
            $user,
            'anomaly detected (php_exec='.count($executorPhpPids)
                .' screen_exec='.count($executorScreenPids)
                .' rtorrent='.count($rtorrentPids).'); restarting',
            $debug
        );
        rtorrentProcessRestart($user, $rtorrentPids, $executorAllPids, $logCallback, $debug);
        continue;
    }

    if (empty($rtorrentPids)) {
        pmssCheckRtorrentHandleMissingProcess(
            $user,
            $home,
            $executorPresent,
            $executorAllPids,
            $state,
            $logCallback,
            $debug,
            PMSS_RTORRENT_MISSING_GRACE,
            PMSS_RTORRENT_START_FAILURE_SESSION_RESET,
            PMSS_RTORRENT_START_FAILURE_ESCALATE
        );
        continue;
    }

    pmssCheckRtorrentHandleAliveProcess(
        $user,
        $executorAllPids,
        $state,
        $logCallback,
        $debug,
        PMSS_RTORRENT_UNRESPONSIVE_GRACE,
        PMSS_RTORRENT_ACCEPT_QUEUE_WEDGE_CYCLES
    );
}

pmssCheckRtorrentPublishChangedConfigReport($changedConfig, '/root/changedConfigs', $debug);
