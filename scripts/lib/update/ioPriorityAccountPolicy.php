<?php
/** Account task eligibility, realtime-class policy and bounded-pass constants. @license GPL-3.0-only */

/** First uid of the PMSS accounts; every lower uid is system or root and is never touched. */
const PMSS_IO_PRIORITY_ACCOUNT_UID_FLOOR = 1000;

/** Most tasks examined in one pass. */
const PMSS_IO_PRIORITY_DEMOTE_MAX_TASKS = 20000;

/** Longest a pass runs, in seconds. */
const PMSS_IO_PRIORITY_DEMOTE_MAX_SECONDS = 120;

/** Most per-task lines the update log carries; the summary line holds the totals. */
const PMSS_IO_PRIORITY_DEMOTE_MAX_LOG_LINES = 50;

/** The four uids (real, effective, saved, filesystem) of a /proc status text, or null when missing or malformed. */
function pmssIoPriorityStatusUids(string $status): ?array
{
    if (preg_match('/^Uid:\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*$/m', $status, $m) !== 1) {
        return null;
    }
    return [(int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4]];
}

/** True for an account task: all four uids at or above the floor, not pid 1 or 2, not a child of pid 2 (kernel threads). */
function pmssIoPriorityStatusIsAccountTask(string $status, int $tid): bool
{
    $uids = pmssIoPriorityStatusUids($status);
    if ($uids === null || $tid <= 2 || preg_match('/^PPid:\s+(\d+)\s*$/m', $status, $m) !== 1 || (int) $m[1] === 2) {
        return false;
    }
    // The parser always supplies all four integer UIDs; the lowest must qualify too.
    return min($uids) >= PMSS_IO_PRIORITY_ACCOUNT_UID_FLOOR;
}

/** True when `ionice -p` output names the realtime class ("realtime: prio 2"). */
function pmssIoPriorityOutputIsRealtime(string $output): bool
{
    return preg_match('/^realtime(:|\s|$)/', trim($output)) === 1;
}
