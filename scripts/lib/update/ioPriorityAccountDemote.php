<?php
/**
 * One pass per host: account tasks that hold the realtime I/O class go back to best-effort (ADR 0352).
 *
 * Only root's own shells are meant to run in the realtime class. Tasks started under the older
 * root.cron scheduling line kept it, and so did what they started. The line selects by real uid now, so
 * nothing new reaches the class and the leftovers need a single walk of /proc, run by the update.
 *
 * For each task whose real, effective, saved and filesystem uid are all account uids (at or above the
 * floor) and that is not a kernel thread, the pass reads the class with `ionice -p` and puts a
 * realtime one in best-effort level 4. Nothing else is touched. The pass looks at no more than a set
 * number of tasks and runs for no more than a set time; when it stops there it says so and the next
 * update continues after the last process it finished. A finished pass is recorded under
 * /var/lib/pmss and later updates do not repeat it. A failure here is logged and never fails the update.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../runtime/environment.php';
require_once __DIR__.'/../runtime/filesystem.php';
require_once __DIR__.'/managedPath.php';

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
    foreach ($uids as $uid) {
        if ($uid < PMSS_IO_PRIORITY_ACCOUNT_UID_FLOOR) {
            return false;
        }
    }
    return true;
}

/** True when `ionice -p` output names the realtime class ("realtime: prio 2"). */
function pmssIoPriorityOutputIsRealtime(string $output): bool
{
    return preg_match('/^realtime(:|\s|$)/', trim($output)) === 1;
}

/** Numeric directory entries of $dir in ascending order; empty when it cannot be read. */
function pmssIoPriorityNumericEntries(string $dir): array
{
    $entries = pmssDirectoryEntriesRead($dir);
    $numeric = [];
    foreach (is_array($entries) ? $entries : [] as $entry) {
        if (ctype_digit((string) $entry)) {
            $numeric[] = (int) $entry;
        }
    }
    sort($numeric);
    return $numeric;
}

/** `ionice -p` output for one task id; null when it cannot be read (the task may have exited). One id per call: the output names no id. */
function pmssIoPriorityIoniceRead(int $tid): ?string
{
    $out = [];
    $rc = 1;
    exec(pmssBuildCommand('ionice', ['-p', (string) $tid]).' 2>/dev/null', $out, $rc);
    return $rc === 0 ? implode("\n", $out) : null;
}

/** Put one task id in best-effort level 4. */
function pmssIoPriorityIoniceSet(int $tid): bool
{
    $out = [];
    $rc = 1;
    exec(pmssBuildCommand('ionice', ['-c', '2', '-n', '4', '-p', (string) $tid]).' 2>&1', $out, $rc);
    return $rc === 0;
}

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
            if ($dryRun) {
                $result['lines'][] = 'would demote task '.$tid.' of process '.$pid;
                continue;
            }
            // The id may have been reused since the first read; act only on an account task.
            $again = @file_get_contents($statusPath);
            if (!is_string($again) || !pmssIoPriorityStatusIsAccountTask($again, $tid)) {
                continue;
            }
            $after = $setClass($tid) ? $readClass($tid) : null;
            if ($after !== null && !pmssIoPriorityOutputIsRealtime($after)) {
                $result['demoted']++;
                $result['lines'][] = 'demoted task '.$tid.' of process '.$pid;
            } elseif (@file_get_contents($statusPath) !== false) {
                // A task that ended between the read and the change has nothing left to demote and is not a failure.
                $result['failed']++;
                $result['lines'][] = 'could not demote task '.$tid.' of process '.$pid;
            }
        }
        $result['lastPid'] = $pid;
    }
    return $result;
}

/** Record of the pass under /var/lib/pmss: "done", or "resume <pid>" after a pass that stopped early. */
function pmssIoPriorityAccountDemoteStatePath(): string
{
    return pmssStateDir().'/ioPriorityAccountDemote';
}

/** @return array{0:string,1:int} ['done', 0], ['resume', last finished process id] or ['none', 0]. */
function pmssIoPriorityAccountDemoteStateRead(): array
{
    $text = trim((string) pmssReadRegularFileContentsVerified(pmssIoPriorityAccountDemoteStatePath(), null, 64));
    if ($text === 'done') {
        return ['done', 0];
    }
    return preg_match('/^resume (\d+)$/', $text, $m) === 1 ? ['resume', (int) $m[1]] : ['none', 0];
}

/**
 * The update step: run the pass once per host, record it, and never fail the update.
 *
 * Dry-run (PMSS_DRY_RUN) lists and records nothing. A pass with a failed change or an unreadable task records nothing, so the
 * next update repeats it from the same place. Always returns 0; a thrown error is logged as a warning.
 *
 * @param callable(int):?string|null $readClass
 * @param callable(int):bool|null    $setClass
 * @param callable(string):void|null $log
 */
function pmssIoPriorityAccountDemoteUpdateStep(
    ?callable $readClass = null,
    ?callable $setClass = null,
    string $procRoot = '/proc',
    ?callable $log = null,
    int $maxTasks = PMSS_IO_PRIORITY_DEMOTE_MAX_TASKS,
    float $maxSeconds = PMSS_IO_PRIORITY_DEMOTE_MAX_SECONDS,
    ?callable $clock = null
): int {
    $log = $log ?? 'logmsg';
    try {
        [$state, $afterPid] = pmssIoPriorityAccountDemoteStateRead();
        if ($state === 'done') {
            return 0;
        }
        $dryRun = pmssEnvFlagEnabled('PMSS_DRY_RUN');
        $result = pmssIoPriorityAccountDemoteRun(
            $procRoot, $readClass ?? 'pmssIoPriorityIoniceRead', $setClass ?? 'pmssIoPriorityIoniceSet',
            $dryRun, $maxTasks, $maxSeconds, $afterPid, $clock
        );
        foreach (array_slice($result['lines'], 0, PMSS_IO_PRIORITY_DEMOTE_MAX_LOG_LINES) as $line) {
            $log($line);
        }
        if (count($result['lines']) > PMSS_IO_PRIORITY_DEMOTE_MAX_LOG_LINES) {
            $log('... and '.(count($result['lines']) - PMSS_IO_PRIORITY_DEMOTE_MAX_LOG_LINES).' more');
        }
        $log('I/O class pass'.($dryRun ? ' (dry run)' : '').': checked='.$result['checked'].' realtime='.$result['realtime']
            .' demoted='.$result['demoted'].' failed='.$result['failed'].' unread='.$result['unread']
            .($result['truncated'] !== '' ? ' stopped='.$result['truncated'].' after process '.$result['lastPid'] : ''));
        if ($dryRun) {
            return 0;
        }
        if ($result['failed'] > 0 || $result['unread'] > 0) {
            $log('[WARN] I/O class pass not recorded: '.$result['failed'].' task(s) could not be changed and '.$result['unread'].' could not be read; the next update repeats it');
            return 0;
        }
        $record = $result['truncated'] === '' ? 'done' : 'resume '.$result['lastPid'];
        if ($result['truncated'] !== '') {
            $log('[WARN] I/O class pass truncated ('.$result['truncated'].' limit); the next update continues after process '.$result['lastPid']);
        }
        pmssWriteManagedPathFile(pmssIoPriorityAccountDemoteStatePath(), $record."\n", 'I/O class pass record', $log, null, null, 0644);
    } catch (\Throwable $error) {
        $log('[WARN] I/O class pass failed: '.get_class($error).': '.$error->getMessage());
    }
    return 0;
}
