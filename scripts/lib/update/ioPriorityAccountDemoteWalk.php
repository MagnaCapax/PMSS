<?php
/** Bounded account-task traversal and demotion outcome accounting. @license GPL-3.0-only */

/**
 * One pass over the tasks under $procRoot, in ascending process id order, after process id $afterPid.
 *
 * @param callable(int):?string $readClass `ionice -p` output for one task id, null when it cannot be read
 * @param callable(int):bool    $setClass  put one task id in best-effort level 4
 * @param callable():float|null $clock     seconds clock; defaults to microtime(true)
 * @return array{checked:int,realtime:int,demoted:int,failed:int,unread:int,truncated:string,lastPid:int,lines:string[]}
 *         unread counts tasks whose class could not be read although the task still exists. truncated is '' for a finished pass, else 'tasks' or 'time'; lastPid is the last process id finished.
 */
function pmssIoPriorityAccountDemoteRun(
    string $procRoot,
    callable $readClass,
    callable $setClass,
    bool $dryRun,
    int $maxTasks = PMSS_IO_PRIORITY_DEMOTE_MAX_TASKS,
    float $maxSeconds = PMSS_IO_PRIORITY_DEMOTE_MAX_SECONDS,
    int $afterPid = 0,
    ?callable $clock = null
): array {
    $clock = $clock ?? static function (): float { return microtime(true); };
    $deadline = $clock() + $maxSeconds;
    $result = ['checked' => 0, 'realtime' => 0, 'demoted' => 0, 'failed' => 0, 'unread' => 0, 'truncated' => '', 'lastPid' => $afterPid, 'lines' => []];
    $procRoot = rtrim($procRoot, '/');
    foreach (pmssIoPriorityNumericEntries($procRoot) as $pid) {
        if ($pid <= $afterPid) {
            continue;
        }
        foreach (pmssIoPriorityNumericEntries($procRoot.'/'.$pid.'/task') as $tid) {
            $statusPath = $procRoot.'/'.$pid.'/task/'.$tid.'/status';
            $status = @file_get_contents($statusPath);
            if (!is_string($status) || !pmssIoPriorityStatusIsAccountTask($status, $tid)) {
                continue;
            }
            // Stop before the next fork, not after it; this process is then examined again by the next pass.
            if ($result['checked'] >= $maxTasks || $clock() >= $deadline) {
                $result['truncated'] = $result['checked'] >= $maxTasks ? 'tasks' : 'time';
                return $result;
            }
            $result['checked']++;
            $before = $readClass($tid);
            if ($before === null) {
                // A task that ended is nothing to demote; one that still exists but could not be read is not "clean".
                if (@file_get_contents($statusPath) !== false) {
                    $result['unread']++;
                }
                continue;
            }
            if (!pmssIoPriorityOutputIsRealtime($before)) {
                continue;
            }
            $result['realtime']++;
            $action = 'would demote';
            if (!$dryRun) {
                // The id may have been reused since the first read; act only on an account task.
                $again = @file_get_contents($statusPath);
                if (!is_string($again) || !pmssIoPriorityStatusIsAccountTask($again, $tid)) continue;
                $after = $setClass($tid) ? $readClass($tid) : null;
                $demoted = $after !== null && !pmssIoPriorityOutputIsRealtime($after);
                // A task that ended between the read and the change is not a failure.
                if (!$demoted && @file_get_contents($statusPath) === false) continue;
                $result[$demoted ? 'demoted' : 'failed']++;
                $action = $demoted ? 'demoted' : 'could not demote';
            }
            $result['lines'][] = $action.' task '.$tid.' of process '.$pid;
        }
        $result['lastPid'] = $pid;
    }
    return $result;
}
