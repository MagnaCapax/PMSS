<?php
/** Finalize timed-out children through checked cleanup before logging. @license GPL-3.0-only */

require_once __DIR__.'/commandProcess.php';

/** Reap the owned child even when termination throws; log only after successful finalization. */
function pmssCommandTimeoutClose($process, string $cmd, int $timeoutSec, float $startedAt): int
{
    pmssProcessTerminateAndClose($process, static function ($process) use (&$signal): void {
        $signal = pmssCommandTimeoutTerminate($process);
    });
    $exitCode = $signal === 'SIGKILL' ? 137 : 124;
    pmssTimeoutFireLog($cmd, $timeoutSec, microtime(true) - $startedAt, $signal, $exitCode);
    return $exitCode;
}
