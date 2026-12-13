<?php
// Launch rTorrent, log diagnostics and recover evidenced custom-config failures.
if (pmssUserWatchdogBackoffActive($user, 'rtorrent') || !pmssStartRtorrentLaunch($user, $home, $executor)) exit(1);

// Output a small process snapshot so operators can see whether rTorrent or the
// wrapper stayed up, without relying on grep parsing.
$psLines = rtorrentProcessPsOutput('-u '.escapeshellarg($user).' -o pid=,ppid=,stat=,lstart=,comm=,args=');
if (!empty($psLines)) {
    logmsg('Process snapshot (rtorrent/screen/php wrapper):');
    foreach ($psLines as $line) {
        $haystack = strtolower($line);
        if (strpos($haystack, 'rtorrent') === false
            && strpos($haystack, 'screen') === false) {
            continue;
        }
        logmsg(trim($line));
    }
}

// If rTorrent did not stay up, a broken ~/.rtorrent.rc.custom can be the cause.
// Wait for the executor delay, then require the same rtorrent PID to survive a
// second health check before clearing the consecutive-failure counter.
$startupWaitSeconds = 30;
$startupStabilitySeconds = 30;
$customConfigFailureLimit = 4;
$stateDir = pmssRuntimeDir();
$legacyStateFile = $stateDir.'/startRtorrent-customrc-fail-'.$user.'.ts';
$failureStateFile = $stateDir.'/startRtorrent-customrc-fail-'.$user.'.count';

logmsg(
    "[INFO] Waiting up to {$startupWaitSeconds}s for rTorrent to appear for {$user} and {$startupStabilitySeconds}s more to confirm survival"
);
$rtorrentObserved = false;
if (pmssStartRtorrentWaitForRtorrent($user, $startupWaitSeconds, $startupStabilitySeconds, $rtorrentObserved)) {
    rtorrentProcessClearStaleState($legacyStateFile);
    rtorrentProcessClearStaleState($failureStateFile);
    exit(0);
}

// No observed rTorrent process means the failure cannot be attributed to its rc.
if (!$rtorrentObserved) {
    logmsg("[WARN] rTorrent never appeared for {$user}; leaving .rtorrent.rc.custom and its failure counter unchanged; check launcher/executor output");
    exit(0);
}

if (!is_dir($stateDir)) {
    @mkdir($stateDir, 0755, true);
}

// Drop legacy timer state so old false positives do not survive the new logic.
rtorrentProcessClearStaleState($legacyStateFile);
$state = rtorrentProcessCheckFailureCountState($failureStateFile, $customConfigFailureLimit);

if ($state['action'] !== 'stale') {
    logmsg(
        "[WARN] rTorrent not running after start for {$user}; failed launch attempt "
        .$state['count'].'/'.$customConfigFailureLimit
        .' before quarantining .rtorrent.rc.custom (launch or survival check failed)'
    );
    exit(0);
}

logmsg(
    "[WARN] rTorrent repeatedly failed to start for {$user} (attempt "
    .$state['count'].'/'.$customConfigFailureLimit
    .'); quarantining .rtorrent.rc.custom'
);
if (function_exists('pmssUserLog')) {
    pmssUserLog($user, 'startRtorrent: repeated failures; quarantining .rtorrent.rc.custom');
}

$logFn = function (string $message, bool $force = true): void {
    logmsg($message);
};
$quarantined = rtorrentCustomConfigQuarantine($home, $user, $logFn);
rtorrentProcessClearStaleState($failureStateFile);
if ($quarantined === null) {
    exit(0);
}
if (function_exists('pmssUserLog')) {
    pmssUserLog($user, 'startRtorrent: quarantined .rtorrent.rc.custom -> '.basename($quarantined));
}

// Clear any stuck wrapper/screen processes before retrying the start.
$executorPids = rtorrentProcessExecutorPids($user)['all'];
if (!empty($executorPids)) {
    rtorrentProcessKillPids($executorPids, SIGKILL);
    usleep(250000);
}

if (pmssUserWatchdogBackoffActive($user, 'rtorrent') || !pmssStartRtorrentLaunch($user, $home, $executor)) exit(1);
logmsg(
    "[INFO] Re-checking rTorrent stability for {$user} after quarantining custom config"
);
if (pmssStartRtorrentWaitForRtorrent($user, $startupWaitSeconds, $startupStabilitySeconds)) {
    logmsg("[OK] rTorrent started for {$user} after quarantining custom config");
    if (function_exists('pmssUserLog')) {
        pmssUserLog($user, 'startRtorrent: started after quarantining .rtorrent.rc.custom');
    }
} else {
    logmsg("[WARN] rTorrent still not running for {$user} after quarantining custom config");
}
