<?php
/**
 * Let an entrypoint fixture take a real lock and leave a job running behind it.
 *
 * Active only when the case names a lock file ($GLOBALS['case']['lock']); the job's PID is written to <lock>.pid.
 */
require_once dirname(__DIR__).'/runtime.php';

/** @return resource|bool the real lock, or true for a case that names none */
function pmssTestingLockTake(bool $nonBlocking, string $mode)
{
    $lock = $GLOBALS['case']['lock'] ?? null;
    return $lock === null ? true : pmssLockFileAcquire($lock, $nonBlocking, $mode);
}

/** Start one job that outlives the script, the first time a step or command runs. */
function pmssTestingLockJobStart(): void
{
    $lock = $GLOBALS['case']['lock'] ?? null;
    if ($lock === null || is_file($lock.'.pid')) return;
    exec('sleep 60 >/dev/null 2>&1 & echo $! > '.escapeshellarg($lock.'.pid'));
}
