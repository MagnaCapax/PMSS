<?php
/** Account convergence; loaded by the userMaintenance.php facade. */

/**
 * Run the account's lighttpd instance check, the job of the root cron that the update has removed.
 *
 * For an account whose environment step threw or returned false (a permission pass that timed out is the usual
 * case). The checker itself stops the lighttpd of a suspended or moved account, so every aborted account is safe to
 * check. A check that fails must not replace the reason the account is skipped for.
 */
function pmssUserMaintenanceLighttpdCheckAfterAbort(string $user, array $postChecks): void
{
    $helper = '/scripts/cron/checkLighttpdInstances.php';
    if (!isset($postChecks[$helper])) {
        return;
    }
    try {
        runUserStep($user, $postChecks[$helper][1], pmssBuildCommand($helper, [$user]), $postChecks[$helper][2]);
    } catch (\Throwable $ignored) {
        // The original abort is the account's recorded reason.
    }
}

/** Seconds between two lighttpd checks of one account in a run: the checker's own start backoff (user/watchdogTimeout.php), so a retry never lands inside it. */
const PMSS_USER_MAINTENANCE_LIGHTTPD_RETRY_SECONDS = 900;

/**
 * True when the account's lighttpd should run (not parked, not disabled) and no process of it does.
 *
 * A probe that fails says nothing: the answer is false, so the queue never stops on an observation.
 */
function pmssUserMaintenanceLighttpdDown(string $user): bool
{
    try {
        return pmssLighttpdWatchdogRetryAllowed($user, pmssResolvePathFromEnv('PMSS_HOME_DIR', '/home'))
            && !pmssUserWatchdogProcessRunning($user, 'lighttpd');
    } catch (\Throwable $ignored) {
        return false;
    }
}

/** Note an account whose lighttpd is still down after its turn in the queue, or drop it from the notes when it runs. */
function pmssUserMaintenanceLighttpdDownNote(array &$down, string $user, int $now): void
{
    if (pmssUserMaintenanceLighttpdDown($user)) {
        $down[$user] = $now + PMSS_USER_MAINTENANCE_LIGHTTPD_RETRY_SECONDS;
    } else {
        unset($down[$user]);
    }
}

/**
 * Check lighttpd again for every noted account that is due and still down, at most once per retry interval each.
 *
 * Update step 2 holds root cron off for the whole queue, which can run for hours, and the all-account recovery comes only
 * after the last account; a start that failed under load would otherwise stay failed that long. The check is the one the
 * account already got, so it keeps the checker's locks, suspension checks and backoff; nothing here starts a process itself.
 */
function pmssUserMaintenanceLighttpdRetryDue(array &$down, array $postChecks, int $now): void
{
    $helper = '/scripts/cron/checkLighttpdInstances.php';
    if (!isset($postChecks[$helper])) {
        return;
    }
    foreach ($down as $user => $due) {
        if ($due > $now) {
            continue;
        }
        if (!pmssUserMaintenanceLighttpdDown($user)) {
            unset($down[$user]);
            continue;
        }
        try {
            runUserStep($user, $postChecks[$helper][1], pmssBuildCommand($helper, [$user]), $postChecks[$helper][2]);
        } catch (\Throwable $ignored) {
            // A failing retry leaves the account noted; the all-account recovery after the queue is the last try.
        }
        $down[$user] = time() + PMSS_USER_MAINTENANCE_LIGHTTPD_RETRY_SECONDS;
    }
}

/** Return whether lighttpd or the media-stack path move deferred the marker; throwables remain owned by the queue. */
function pmssUserMaintenanceAccountRefresh(
    string $userTrim, string $rutorrentIndexSha, string $refreshSignature,
    bool $resumeAlreadyDone, UserConfigStore $userConfigStore, array $postChecks, float $userStart
): bool {
    if ($resumeAlreadyDone || !pmssUserCgroupSliceSelfHeal($userTrim, $userConfigStore)) {
        throw new RuntimeException('cgroup slice memory policy refresh failed');
    }

    // Environment convergence precedes linger and optional subprocess checks.
    pmssUserMaintenanceRepairLegacyCpuQuota($userTrim);
    $environmentReason = null;
    $environmentDone = false;
    try {
        $environmentDone = pmssUpdateUserEnvironment($userTrim, $rutorrentIndexSha, $environmentReason);
    } finally {
        // Update step 2 holds root cron off, so nothing else restarts this account's lighttpd until the queue ends.
        if (!$environmentDone) {
            pmssUserMaintenanceLighttpdCheckAfterAbort($userTrim, $postChecks);
        }
    }
    if (!$environmentDone) {
        $environmentMessage = 'user environment convergence failed';
        if (is_string($environmentReason) && trim($environmentReason) !== '') {
            $environmentMessage .= ': '.$environmentReason;
        }
        throw new RuntimeException($environmentMessage);
    }
    // Before the final nginx reload, so app pages never go missing between the two.
    $mediaStackPaths = pmssUserServicesParked($userTrim) ? 'none' : pmssUserMediaStackPathsConverge($userTrim);
    pmssEnsureLingerAndDocker($userTrim);

    foreach ($postChecks as $helperPath => [, $label, $skipExitCodes]) {
        $rc = runUserStep($userTrim, $label, pmssBuildCommand($helperPath, [$userTrim]), $skipExitCodes);
        if ($rc !== 0 && !in_array($rc, $skipExitCodes, true)) {
            pmssUserLog($userTrim, sprintf('[WARN] %s failed (rc=%d)', $label, $rc));
        }
    }

    $userDuration = microtime(true) - $userStart;
    pmssUserLog($userTrim, sprintf('update-step2: user maintenance finished (%.2fs)', $userDuration));
    $lighttpdFailed = pmssUserLighttpdRefreshFailed($userTrim);
    $incomplete = $lighttpdFailed || $mediaStackPaths === 'failed';
    if ($incomplete) {
        pmssUserLog($userTrim, '[WARN] Skipping user refresh marker: '.($lighttpdFailed ? 'lighttpd refresh incomplete' : 'media-stack app path move failed').'; will retry next update');
    }
    // Profile before publishing the marker so recording failures still force a retry.
    pmssCommandProfileRecord('updateUser '.$userTrim, '', $incomplete ? 'ERR' : 'OK', $incomplete ? 1 : 0, $userDuration, false);
    if (!$incomplete) pmssUserRefreshMarkDone($userTrim, $refreshSignature);
    return $incomplete;
}
