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

require_once __DIR__.'/ioPriorityAccountPolicy.php';
require_once __DIR__.'/ioPriorityAccountTasks.php';
require_once __DIR__.'/ioPriorityAccountDemoteWalk.php';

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
        if (!$dryRun && ($result['failed'] > 0 || $result['unread'] > 0)) {
            $log('[WARN] I/O class pass not recorded: '.$result['failed'].' task(s) could not be changed and '.$result['unread'].' could not be read; the next update repeats it');
        } elseif (!$dryRun) {
            $record = $result['truncated'] === '' ? 'done' : 'resume '.$result['lastPid'];
            if ($result['truncated'] !== '') {
                $log('[WARN] I/O class pass truncated ('.$result['truncated'].' limit); the next update continues after process '.$result['lastPid']);
            }
            pmssWriteManagedPathFile(pmssIoPriorityAccountDemoteStatePath(), $record."\n", 'I/O class pass record', $log, null, null, 0644);
        }
    } catch (\Throwable $error) {
        $log('[WARN] I/O class pass failed: '.get_class($error).': '.$error->getMessage());
    }
    return 0;
}
