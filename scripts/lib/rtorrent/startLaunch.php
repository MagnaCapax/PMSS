<?php
/**
 * Start rTorrent for the user (legacy direct start or executor wrapper).
 */
function pmssStartRtorrentLaunch(string $user, string $home, string $executor): bool
{
    if (!file_exists($executor)) {
        // If old version of master GUI, call rTorrent directly.
        logmsg("Starting rTorrent for {$user} (legacy mode)");
        $session = $home.'/session';
        $remove = 'for path in '.escapeshellarg($session).'/rtorrent.*; do '
            .'[ -e "$path" ] || [ -L "$path" ] || continue; '
            .'[ -f "$path" ] || [ -L "$path" ] || continue; '
            .'rm -f -- "$path" || exit 1; done';
        $timedOut = false;
        if (!pmssAccountPathRun($user, $home, [$session.'/rtorrent.lock'], $remove, null,
            pmssUserWatchdogTimeoutSeconds(15), $timedOut)) {
            if ($timedOut) pmssUserWatchdogBackoffRecord($user, 'rtorrent');
            logmsg("[WARN] Failed to clear legacy session files for {$user}");
            return false;
        }
        $cmd = pmssBuildUserServiceShellCommand($user, 'screen -S rtorrent -fa -d -m rtorrent', true);
    } else {
        // Newer versions use .rtorrentExecute.php wrapper.
        logmsg("Starting rTorrent for {$user} via .rtorrentExecute.php");
        $cmd = pmssBuildUserServiceShellCommand($user, 'screen -S rtorrent -fa -d -m ./.rtorrentExecute.php', true);
    }

    $result = pmssUserWatchdogCommandRun($cmd, 60, $user, 'rtorrent');
    $output = trim($result['stdout']."\n".$result['stderr']);
    // A failed screen/account launch is not evidence against the custom rc.
    if ($result['timed_out'] || $result['rc'] !== 0
        || preg_match('/not the owner of|Cannot make directory/i', $output)) {
        logmsg("[WARN] rTorrent launcher failed for {$user} (rc={$result['rc']}): {$output}; custom config failure counter unchanged");
        return false;
    }
    return true;
}

/**
 * Wait for rTorrent to appear, then verify the same process survives.
 *
 * The executor intentionally sleeps 2-8 seconds before starting rtorrent. A
 * later crash must not count as a healthy launch, so success requires both
 * initial appearance and a second survival check for the same PID.
 * The optional observation output distinguishes an unseen process from a crash.
 */
function pmssStartRtorrentWaitForRtorrent(
    string $user,
    int $startupTimeoutSeconds,
    int $stabilityWindowSeconds,
    ?bool &$rtorrentObserved = null
): bool {
    $rtorrentObserved = false;
    return rtorrentProcessWaitForStablePids(
        function () use ($user, &$rtorrentObserved): array {
            $pids = pmssUserWatchdogProcessPids($user, '^rtorrent');
            if (!empty($pids)) $rtorrentObserved = true;
            return $pids;
        },
        (float) max(1, $startupTimeoutSeconds),
        (float) max(1, $stabilityWindowSeconds)
    );
}
