<?php
/**
 * addUser: conservative recovery for recent failed provisioning attempts.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../../userLifecycle.php';

/**
 * Keep failed-provision cleanup scoped to one validated /home target.
 */
function pmssAddUserCleanupFailedProvisionTargetValid(string $userName, string $homePath, ?callable $pathSafetyChecker = null): bool
{
    $pathSafetyChecker = $pathSafetyChecker ?? 'pmssPathTargetIsSafe';
    return pmssValidateUsername($userName)
        && $homePath !== ''
        && strpos($homePath, "\0") === false
        && $homePath === '/home/'.$userName
        && (bool) $pathSafetyChecker($homePath, true, false, false);
}

/**
 * Return the most recent structured addUser summary for one username.
 *
 * @return array<string,mixed>|null
 */
function pmssAddUserLatestProvisionSummary(string $userName): ?array
{
    $logPath = function_exists('pmssAddUserProvisioningLogPath')
        ? pmssAddUserProvisioningLogPath()
        : pmssResolvePathFromEnv('PMSS_ADDUSER_LOG_PATH', '/var/log/pmss/addUser.log');
    if (!pmssRegularFilePathIsReadable($logPath)) {
        return null;
    }

    $summary = null;
    $handle = pmssRegularFileOpenVerified($logPath);
    if ($handle === false) {
        return null;
    }

    try {
        while (($line = fgets($handle)) !== false) {
            $markerPos = strpos($line, '###ADDUSER_JSON:');
            if ($markerPos === false) {
                continue;
            }
            $payload = pmssJsonDecodeAssoc(substr($line, $markerPos + 16));
            if ($payload === null || ($payload['event'] ?? '') !== 'adduser_summary' || ($payload['user'] ?? '') !== $userName) {
                continue;
            }
            $payload['timestamp'] = strtotime(substr($line, 0, 19)) ?: 0;
            $summary = $payload;
        }
        // Earlier failures cannot authorize cleanup when a newer record may be unread.
        return feof($handle) ? $summary : null;
    } finally {
        fclose($handle);
    }
}

/**
 * Keep orphan recovery limited to fresh internal failures, never guard errors.
 */
function pmssAddUserProvisionSummaryRecoverable(?array $summary, ?int $now = null): bool
{
    $timestamp = (int) ($summary['timestamp'] ?? 0);
    $now = $now ?? time();
    if (!is_array($summary) || ($summary['status'] ?? '') !== 'FAIL' || $timestamp <= 0 || $timestamp > $now) {
        return false;
    }

    $window = (int) (getenv('PMSS_ADDUSER_RECOVERY_WINDOW_SECONDS') ?: 3600);
    if ($window < 60) {
        $window = 60;
    }
    if ($window > 86400) {
        $window = 86400;
    }

    return ($now - $timestamp) <= $window;
}

/**
 * Self-heal only when the latest run failed internally and no services are live.
 */
function pmssAddUserFailedProvisionCanRecover(string $userName, ?array $summary = null, ?array $serviceState = null, ?int $now = null): bool
{
    $summary = $summary ?? pmssAddUserLatestProvisionSummary($userName);
    if (!pmssAddUserProvisionSummaryRecoverable($summary, $now)) {
        return false;
    }

    if ($serviceState === null) {
        $serviceState = array(
            'rtorrent' => pmssUserWatchdogProcessRunning($userName, 'rtorrent'),
            'lighttpd' => pmssUserWatchdogProcessRunning($userName, 'lighttpd'),
        );
    }

    return empty($serviceState['rtorrent']) && empty($serviceState['lighttpd']);
}

/**
 * Run every cleanup step while retaining whether any command failed.
 *
 * @param array<int,array{0:string,1:string}> $cleanupSteps
 */
function pmssAddUserCleanupStepsRun(array $cleanupSteps, ?callable $runner = null): bool
{
    $runner = $runner ?? 'runProvisionStep';
    $succeeded = true;
    foreach ($cleanupSteps as $step) {
        if ($runner($step[0], $step[1]) !== 0) {
            $succeeded = false;
        }
    }

    return $succeeded;
}

/**
 * Remove stale resources from a known failed provisioning run.
 */
function pmssAddUserCleanupFailedProvision(users $userDb, string $userName, string $homePath): bool
{
    if (!pmssAddUserCleanupFailedProvisionTargetValid($userName, $homePath)) {
        logProvisionMessage('Refusing failed provisioning cleanup due to invalid target scope');
        return false;
    }
    // killall -u and userdel -r below take any passwd name. A name with no entry signals nothing; one that
    // resolves to a uid-0 alias or a system uid must not be reached (ADR 0358).
    $signalRefusal = pmssUserLifecycleSignalRefusal($userName, true);
    if ($signalRefusal !== '') {
        logProvisionMessage("Refusing failed provisioning cleanup: {$userName} is not a customer account ({$signalRefusal})");
        return false;
    }

    $cleanupSteps = array(
        array('Kill lingering user processes', 'killall -9 -u '.escapeshellarg($userName).' || true'),
        array('Release lighttpd port', '/scripts/util/portManager.php release '.escapeshellarg($userName).' lighttpd'),
        array('Remove nginx user config', 'rm -f -- '.escapeshellarg('/etc/nginx/users/'.$userName)),
        array('Remove runtime traffic limit', 'rm -f -- '.escapeshellarg('/etc/seedbox/runtime/trafficLimits/'.$userName)),
        array('Remove runtime IOPS limit', 'rm -f -- '.escapeshellarg('/etc/seedbox/runtime/iopsLimits/'.$userName).' '.escapeshellarg('/etc/seedbox/runtime/iopsLimitEnforced/'.$userName).' '.escapeshellarg('/etc/seedbox/runtime/iopsBudgetCap/'.$userName)),
        array('Disable systemd linger', 'if [ -e '.escapeshellarg('/var/lib/systemd/linger/'.$userName).' ]; then timeout --kill-after=5s 45s loginctl disable-linger '.escapeshellarg($userName).'; fi'),
        array('Delete user account and home', 'userdel -r '.escapeshellarg($userName).' || true'),
        array('Delete leftover home directory', 'rm -rf -- '.escapeshellarg($homePath)),
        array('Delete user group', 'groupdel '.escapeshellarg($userName).' || true'),
        array('Remove screen socket', 'rm -rf -- '.escapeshellarg('/var/run/screen/S-'.$userName)),
        array('Cleanup addUser lock files', 'rm -f -- '.escapeshellarg(pmssRuntimeLockPath('pmss-addUser-'.$userName.'.lock')).' '.escapeshellarg('/run/lock/pmss-addUser-'.$userName.'.lock').' '.escapeshellarg('/tmp/pmss-addUser-'.$userName.'.lock')),
    );

    $stepsSucceeded = pmssAddUserCleanupStepsRun($cleanupSteps);

    if (!$stepsSucceeded || pmssUserAccountLookup($userName) !== null || is_dir($homePath)) {
        return false;
    }

    $userDb->removeUser($userName);
    logProvisionMessage('Removed stale user database entry');
    return true;
}
