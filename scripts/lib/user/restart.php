<?php
/** Account preflight, locks, and ordered service starts for restartUser. */
require_once __DIR__.'/restartProcesses.php';
require_once __DIR__.'/serviceLaunch.php';
require_once dirname(__DIR__).'/userLifecycle.php';
require_once dirname(__DIR__).'/rtorrent/process.php';

/** Return a refusal reason for an unsafe account home, or null when ready. */
function pmssRestartUserHomeRefusal(string $user, int $uid, string $home): ?string
{
    clearstatcache(true, $home);
    if (is_dir($home.'/www-disabled')) return 'account suspended';
    if (is_link($home) || !is_dir($home) || realpath($home) !== $home || fileowner($home) !== $uid) {
        return 'account home is missing or not owned by the account';
    }
    return null;
}

/** @return array{recreate:resource,restart:resource}|null */
function pmssRestartUserLocksAcquire(string $user, ?string &$reason): ?array
{
    $busy = false;
    // Claim restart first so a duplicate run gets its idempotent success result.
    $restart = pmssLockFileAcquire(pmssRuntimeLockPath('pmss-userRestart-'.$user.'.lock'), true, 'c', false, true, $busy);
    if ($restart === false) {
        $reason = $busy ? 'restart already running' : 'restart lock unavailable';
        return null;
    }
    try {
        $recreate = pmssLockFileAcquire(pmssRuntimeLockPath('pmss-userRecreate-'.$user.'.lock'), true, 'c', false, true, $busy);
    } catch (\Throwable $error) {
        // Until both locks transfer to the caller, this function owns restart.
        fclose($restart);
        throw $error;
    }
    if ($recreate === false) {
        fclose($restart);
        $reason = $busy ? 'rebuild in progress' : 'rebuild lock unavailable';
        return null;
    }
    return ['recreate' => $recreate, 'restart' => $restart];
}

/** Prevent detached child services from retaining either PHP lock descriptor, or an extra held lock. */
function pmssRestartUserLocksPrepareChildren(array $locks, $extra = null): void
{
    $fds = array_merge(pmssLockHandleFdList($locks['recreate']), pmssLockHandleFdList($locks['restart']));
    if ($extra !== null) $fds = array_merge($fds, pmssLockHandleFdList($extra));
    putenv($fds === [] ? PMSS_UPDATE_LOCK_FDS_ENV : PMSS_UPDATE_LOCK_FDS_ENV.'='.implode(',', array_unique($fds)));
}

/**
 * Take the account's startRtorrent lock, waiting a bounded time for a start already in flight.
 *
 * Stopping the account's processes while a startRtorrent runs kills its screen and rtorrent, which that
 * start then counts toward quarantining the customer's .rtorrent.rc.custom. Returns the held lock, or null
 * when the wait ran out or the lock is unavailable: the restart proceeds as it always did, never blocks on it.
 *
 * @return resource|null
 */
function pmssRestartUserRtorrentStartLockWait(string $user, float $waitSeconds = 90.0, float $pollSeconds = 0.25)
{
    $path = pmssRuntimeLockPath('pmss-startRtorrent-'.$user.'.lock');
    $deadline = microtime(true) + $waitSeconds;
    do {
        $busy = false;
        $handle = pmssLockFileAcquire($path, true, 'c', false, true, $busy);
        if ($handle !== false) return $handle;
        if (!$busy) return null;
        usleep((int) round($pollSeconds * 1000000));
    } while (microtime(true) < $deadline);
    return null;
}

/** Run a fixed root-owned launcher; customer-writable scripts never run as root. */
function pmssRestartUserRootStart(string $launcher, string $user): bool
{
    if (!in_array($launcher, ['startRtorrent', 'startLighttpd'], true)) return false;
    $rc = 1;
    $command = pmssLockChildClosePrefix().escapeshellarg('/scripts/'.$launcher).' '.escapeshellarg($user).' >/dev/null 2>&1';
    exec($command, $output, $rc);
    return $rc === 0;
}

/** Confirm a launcher left the expected account-owned daemon running. */
function pmssRestartUserServiceRunning(int $uid, string $comm, string $procRoot = '/proc'): bool
{
    foreach (pmssRestartUserProcessPids($uid, $procRoot) as $pid) {
        if (trim((string) @file_get_contents(rtrim($procRoot, '/').'/'.$pid.'/comm')) === $comm) return true;
    }
    return false;
}

/** Wait for the account's rTorrent PID to survive the detached launch. */
function pmssRestartUserRtorrentRunning(string $user, float $startupSeconds = 5.0, float $stableSeconds = 1.0): bool
{
    return rtorrentProcessWaitForStablePids(
        static function () use ($user): array { return pmssUserWatchdogProcessPids($user, '^rtorrent'); },
        $startupSeconds,
        $stableSeconds
    );
}

/** Bound only the account-owned media-stack start while the root locks are held. */
function pmssRestartUserMediaStackCommandBuild(string $user, string $home): string
{
    $scoped = pmssBuildUserServiceShellCommand($user, pmssMediaStackPanelRecoveryCommandBuild($home, $user));
    // Bound both slice setup and the scoped start; keep the marker on stdout.
    return pmssLockChildClosePrefix().'/usr/bin/timeout --kill-after=10s 300 '
        .pmssBuildCommand('/bin/sh', ['-c', $scoped]).' 2>/dev/null';
}

/** @return array{started:array<int,string>,failed:array<int,string>,skipped:array<int,string>} */
function pmssRestartUserServicesStart(string $user, string $home, int $uid): array
{
    $started = [];
    $failed = [];
    $skipped = [];
    // The same `.rtorrentDisable` opt-out test as checkRtorrent.php: stopped by the account stays stopped.
    // is_link first: root must not follow a tenant-planted link.
    if (is_link($home.'/.rtorrentDisable') || is_file($home.'/.rtorrentDisable')) $skipped[] = 'rtorrent';
    elseif (pmssRestartUserRootStart('startRtorrent', $user) && pmssRestartUserRtorrentRunning($user)) $started[] = 'rtorrent';
    else $failed[] = 'rtorrent';

    if (is_file($home.'/.media-stack-status.json')) {
        $rc = 1;
        $output = [];
        try {
            require_once dirname(__DIR__).'/mediaStackRecoveryCommand.php';
            $command = pmssRestartUserMediaStackCommandBuild($user, $home);
            exec($command, $output, $rc);
        } catch (\Throwable $error) {
            $rc = 1;
        }
        if ($rc === 0 && trim(implode("\n", $output)) === 'pmss-media-stack-started') $started[] = 'media-stack';
        else $failed[] = 'media-stack';
    }

    if (pmssRestartUserRootStart('startLighttpd', $user) && pmssRestartUserServiceRunning($uid, 'lighttpd')) $started[] = 'lighttpd';
    else $failed[] = 'lighttpd';
    return ['started' => $started, 'failed' => $failed, 'skipped' => $skipped];
}

/** Run one validated restart; caller retains both locks until audit logging finishes. */
function pmssRestartUserRun(int $argc, ?string $user, array &$record, &$locks): array
{
    if ($argc !== 2) return ['Usage: restartUser.php USERNAME', 1];
    if ($user === null) return ['invalid username', 1];
    if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) return ['root privileges required', 1];

    $account = pmssUserAccountLookup($user);
    if (!is_array($account) || !isset($account['uid']) || (int) $account['uid'] < 1) {
        return ['account missing or invalid', 1];
    }
    $reason = null;
    $locks = pmssRestartUserLocksAcquire($user, $reason);
    if ($locks === null) {
        if ($reason === 'restart already running') {
            $record['outcome'] = 'already_running';
            return [$reason, 0];
        }
        return [(string) $reason, 1];
    }
    pmssRestartUserLocksPrepareChildren($locks);
    $home = '/home/'.$user;
    $uid = (int) $account['uid'];
    $reason = pmssRestartUserHomeRefusal($user, $uid, $home);
    if ($reason !== null) return [$reason, 1];

    // Hold the startRtorrent lock across the stop so no start is in flight to be killed; free it before our own start.
    $startLock = pmssRestartUserRtorrentStartLockWait($user);
    try {
        if ($startLock !== null) pmssRestartUserLocksPrepareChildren($locks, $startLock);
        $stopped = pmssRestartUserProcessesStop($user, $uid);
    } finally {
        if ($startLock !== null) {
            pmssLockHandleRelease($startLock);
            pmssRestartUserLocksPrepareChildren($locks);
        }
    }
    $record['signalled_term'] = $stopped['term'];
    $record['signalled_kill'] = $stopped['kill'];
    $starts = pmssRestartUserServicesStart($user, $home, $uid);
    $record['started'] = $starts['started'];
    $record['failed'] = $starts['failed'];
    $record['skipped'] = $starts['skipped'];
    if ($stopped['remaining'] > 0) $record['failed'][] = 'stop';
    if ($record['failed'] !== []) {
        $record['outcome'] = 'failed';
        return ['restart failed: '.implode(', ', $record['failed']), 1];
    }
    $record['outcome'] = 'success';
    return ['restart completed', 0];
}
