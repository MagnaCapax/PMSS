<?php
/**
 * Process discovery, snapshots, and stability checks for rTorrent.
 *
 * @license Proprietary
 */

require_once __DIR__.'/processRows.php';
require_once __DIR__.'/processReadiness.php';

/** Capture ps once; failed probes retain raw diagnostics by reference but supply no rows to decoders. */
function rtorrentProcessPsOutput(string $arguments, ?int &$rc = null, ?array &$raw = null): array
{
    $output = [];
    $status = 0;
    @exec('ps '.$arguments, $output, $status);
    $raw = $output;
    $rc = $status;
    return $status === 0 ? $output : [];
}

/**
 * Locate executor-related processes for a user.
 *
 * Parses ps output to find screen sessions and PHP processes running
 * the .rtorrentExecute.php wrapper.
 *
 * @param string $user System username.
 *
 * @return array{php:int[],screen:int[],all:int[]} PIDs grouped by type.
 */
function rtorrentProcessExecutorPids(string $user, ?int &$rc = null, ?array &$output = null): array
{
    return rtorrentProcessExecutorPidsFromPsLines(rtorrentProcessPsOutput(
        '-u '.escapeshellarg($user).' -o pid=,comm=,args=', $rc, $output
    ));
}

/**
 * Confirm the healthy shape, one rTorrent under one screen and one PHP executor, from a watchdog snapshot.
 *
 * Any other shape returns null and the caller observes live, so duplicates and missing processes are never
 * judged from the snapshot. Command lines are read now, in the row form the ps decoder classifies.
 *
 * @param array<int,array<int,string>> $snapshot Rows from pmssUserWatchdogSnapshotRead().
 *
 * @return array{executor:array{php:int[],screen:int[],all:int[]},rtorrent:int[]}|null Current PIDs, or null.
 */
function rtorrentProcessHealthyFromSnapshot(array $snapshot, string $user, string $procRoot = '/proc'): ?array
{
    $rtorrent = pmssUserWatchdogSnapshotPids($snapshot, $user, '/^rtorrent/', $procRoot);
    if (count($rtorrent) !== 1) return null;
    // Every name the decoder can classify; for a blank one it takes the first argument, as in a ps row.
    $pattern = '/^ *(?:php|\.rtorrentexecute|$)|screen/iD';
    $tasks = pmssUserWatchdogSnapshotTasks($snapshot, $user, $pattern, $procRoot);
    $lines = [];
    foreach ($tasks as $pid => $name) {
        // Bounded like the toggle-app identity read; a longer command line is left to ps.
        $args = (string) @file_get_contents($procRoot.'/'.$pid.'/cmdline', false, null, 0, 4096);
        if (strlen($args) >= 4096) return null;
        $lines[] = $pid.' '.$name.' '.str_replace("\0", ' ', $args);
    }
    // The command lines belong to these tasks only while every PID is still the same one.
    if (pmssUserWatchdogSnapshotTasks($snapshot, $user, $pattern, $procRoot) !== $tasks) return null;
    $executor = rtorrentProcessExecutorPidsFromPsLines($lines);
    return count($executor['php']) === 1 && count($executor['screen']) === 1
        ? ['executor' => $executor, 'rtorrent' => $rtorrent] : null;
}

/**
 * Capture a process snapshot for diagnostic logging.
 *
 * Returns formatted lines showing PID, PPID, state, start time, and command
 * for all processes owned by the specified user.
 *
 * @param string $user System username.
 *
 * @return string[] Process listing lines.
 */
function rtorrentProcessSnapshot(string $user): array
{
    $out = rtorrentProcessPsOutput('-u '.escapeshellarg($user).' -o pid=,ppid=,stat=,lstart=,comm=,args=', $rc);
    return $rc !== 0 ? ['[WARN] ps failed (rc='.$rc.')']
        : iterator_to_array(pmssConfigLines($out, []), false);
}

/**
 * Capture process STAT/WCHAN details for known PIDs.
 *
 * @param int[] $pids Process IDs to inspect.
 *
 * @return array<int, array{pid:int,stat:string,wchan:string}> Process states keyed by PID.
 */
function rtorrentProcessStatesForPids(array $pids): array
{
    $normalized = rtorrentProcessNormalizePids($pids);
    if (empty($normalized)) {
        return [];
    }

    return rtorrentProcessStatesFromPsLines(rtorrentProcessPsOutput(
        '-o pid=,stat=,wchan= -p '.escapeshellarg(implode(',', $normalized))
    ));
}
