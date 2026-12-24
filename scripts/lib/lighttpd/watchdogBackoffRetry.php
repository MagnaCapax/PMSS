<?php
/**
 * One start-only retry for an account whose web stack is down inside its 15-minute timeout backoff (ADR 0035, Refs #1286).
 *
 * The backoff keeps a serial cron run from paying a start deadline for the same account every minute. An account with no
 * lighttpd process loses nothing to it but time, so one account per run gets one start per 900 s through a second marker,
 * written first and gating the start. A running daemon, a parked or disabled account and every other service keep the backoff.
 *
 * @license GPL-3.0-only
 */

require_once __DIR__.'/../user/watchdog.php';

/** Service name of the marker that bounds the retry; the shared service-name pattern accepts it. */
const PMSS_LIGHTTPD_WATCHDOG_RETRY_SERVICE = 'lighttpd-retry';

/** True while the account may run services: its web root is present, it is not moved and lighttpd is enabled. */
function pmssLighttpdWatchdogRetryAllowed(string $user, string $homeRoot): bool
{
    return !pmssUserServicesParked($user, $homeRoot) && pmssUserLighttpdEnabled($user);
}

/**
 * Choose the one account to retry in this run, from the markers present now, so an account whose start times out later in
 * the run is never retried in it. It needs an open lighttpd backoff, no open retry bound, an allowed account and no
 * lighttpd process; the oldest backoff marker goes first. Null when no account qualifies.
 *
 * @param string[] $users
 */
function pmssLighttpdWatchdogRetryChoose(array $users, string $homeRoot, ?int $now = null): ?string
{
    $since = [];
    foreach ($users as $user) {
        $at = pmssUserWatchdogBackoffSince($user, 'lighttpd', $now);
        if ($at !== null && !pmssUserWatchdogBackoffActive($user, PMSS_LIGHTTPD_WATCHDOG_RETRY_SERVICE, $now)) $since[$user] = $at;
    }
    asort($since);
    foreach (array_keys($since) as $user) {
        if (pmssLighttpdWatchdogRetryAllowed($user, $homeRoot) && !pmssUserWatchdogProcessRunning($user, 'lighttpd')) return $user;
    }
    return null;
}

/**
 * Run the retry for the chosen account: only the start, so no config regeneration, error page, nginx action, syntax probe
 * or verification runs. The bound marker is written first and the start runs only when that write succeeded, so a
 * failing runtime directory cannot turn one retry per 900 s into one per run. The starter rechecks for a running
 * daemon under its own lock. A start that fires its deadline re-arms the lighttpd backoff, which is logged.
 * $chosenAt is the time the account was chosen: a backoff that has closed, or was written since, means the loop handled
 * the account in this run, and it is not retried in it. The caller's start command is for tests; the cron runs the default.
 *
 * @return bool True when a start was attempted.
 */
function pmssLighttpdWatchdogRetryRun(string $user, string $homeRoot, int $chosenAt, ?int $now = null, string $startCommand = '/scripts/startLighttpd'): bool
{
    $now = $now ?? time();
    $since = pmssUserWatchdogBackoffSince($user, 'lighttpd', $now);
    // The account may have been parked, moved or disabled since it was chosen earlier in this run; an open bound ends the retry too.
    if ($since === null || $since >= $chosenAt || !pmssLighttpdWatchdogRetryAllowed($user, $homeRoot)
        || pmssUserWatchdogBackoffActive($user, PMSS_LIGHTTPD_WATCHDOG_RETRY_SERVICE, $now)) return false;
    if (!pmssUserWatchdogBackoffStamp($user, PMSS_LIGHTTPD_WATCHDOG_RETRY_SERVICE, $now)) {
        echo "Watchdog lighttpd retry for {$user} skipped: its retry marker could not be written\n";
        return false;
    }
    echo "Watchdog lighttpd retry for {$user}: no lighttpd process inside the 15 minute backoff; one start, next retry in 15 minutes at the earliest\n";
    pmssUserWatchdogEnsureServices($user, [pmssUserWatchdogServiceSpec('lighttpd', $startCommand.' '.$user,
        'lighttpd start requested (retry inside backoff)')], ['lighttpd' => false], true);
    // A marker stamped since the retry began means the start fired its deadline again and the window was re-armed.
    $rearmed = pmssUserWatchdogBackoffSince($user, 'lighttpd', $now);
    if ($rearmed !== null && $rearmed >= $now) echo "Watchdog lighttpd retry for {$user}: the start fired its deadline again; the backoff is re-armed for 15 minutes\n";
    return true;
}
