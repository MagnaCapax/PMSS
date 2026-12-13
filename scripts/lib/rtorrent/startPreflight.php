<?php
// Prelaunch readiness: refresh an executor missing its lock guard from
// /etc/skel so watchdog-driven starts do not spawn duplicate rTorrent processes.
$executor = $home.'/.rtorrentExecute.php';
$skelExecutor = '/etc/skel/.rtorrentExecute.php';
if (is_file($executor) && is_file($skelExecutor) && !is_link($executor)) {
    $executorData = pmssReadRegularFileContentsVerified($executor, null, 1048576);
    $executorHasLock = is_string($executorData) && $executorData !== '' && strpos($executorData, '.rtorrentExecute.lock') !== false && strpos($executorData, 'flock(') !== false;

    $skelData = @file_get_contents($skelExecutor);
    $skelHasLock = is_string($skelData) && $skelData !== '' && strpos($skelData, '.rtorrentExecute.lock') !== false && strpos($skelData, 'flock(') !== false;
    if (!$executorHasLock && $skelHasLock) {
        if (pmssReplaceAccountFile($user, $home, $executor, $skelData, 0755, true)) {
            logmsg("[INFO] Refreshed {$executor} from {$skelExecutor} (added lock guard)");
        } else {
            logmsg("[WARN] Failed to refresh {$executor} from {$skelExecutor}");
        }
    }
}

// Probe in historical order; a discovered process takes precedence over probe status.
foreach ([
    'rTorrent' => "rTorrent already running for {$user}; skipping start",
    'executor' => "Executor already running for {$user} but rtorrent missing; refusing to start another executor",
] as $kind => $skipMessage) {
    $rc = 0;
    $output = [];
    $pids = $kind === 'rTorrent'
        ? pmssUserWatchdogProcessPids($user, '^rtorrent', [], $rc, $output)
        : rtorrentProcessExecutorPids($user, $rc, $output)['all'];
    if (!empty($pids)) {
        logmsg($skipMessage);
        exit(0);
    }
    if ($rc !== 0 && $rc !== 1) {
        logmsg("[WARN] Failed to check {$kind} process state for {$user} (rc={$rc}): ".implode(' | ', $output));
        exit(1);
    }
}

// Check that the optional localnet filter file is readable for the user.
// When it exists but is not readable rTorrent will exit with:
//   "Could not open ip filter file: /etc/seedbox/config/localnet"
$localnet = '/etc/seedbox/config/localnet';
if (file_exists($localnet)) {
    $checkCmd = pmssBuildUserShellCommand($user, 'test -r '.escapeshellarg($localnet), '/bin/sh');
    $checkResult = pmssUserWatchdogCommandRun($checkCmd, 10, $user, 'rtorrent');
    if ($checkResult['timed_out']) exit(1);
    if ($checkResult['rc'] !== 0) {
        logmsg("[WARN] {$localnet} exists but is not readable by {$user}; rTorrent will likely fail with a localnet ip filter error.");
        logmsg("[HINT] Run '/scripts/util/setupPermissions.php' as root or check: ls -ld /etc/seedbox /etc/seedbox/config {$localnet}");
    }

    if (is_file($localnet) && !is_link($localnet) && @filesize($localnet) === 0) {
        logmsg("[WARN] {$localnet} is empty; rTorrent will likely fail with a localnet ip filter error.");
    }
}

// Check if session directory exists - if not create it.
if (!is_dir($home.'/session')) {
    logmsg("Creating rTorrent session directory for {$user}");
    $sessionCommand = pmssBuildUserShellCommand($user, 'mkdir -m 755 -p -- '.escapeshellarg($home.'/session'));
    $sessionResult = pmssUserWatchdogCommandRun($sessionCommand, 15, $user, 'rtorrent');
    if ($sessionResult['timed_out']) exit(1);
    // Keep the historical start attempt, but expose a failed prerequisite to operators.
    if ($sessionResult['rc'] !== 0) {
        logmsg("[WARN] Failed to create rTorrent session directory for {$user} (rc={$sessionResult['rc']})");
    }
}
