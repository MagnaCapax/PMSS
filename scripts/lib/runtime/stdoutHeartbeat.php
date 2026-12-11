<?php
/** Keep a non-interactive caller's stdout readable during blocking operations. */

require_once __DIR__.'/commandProcess.php';

/** The caller supplies its TTY probe result so the decision stays testable. */
function pmssStdoutHeartbeatShouldStart(bool $stdoutIsTty): bool
{
    return !$stdoutIsTty;
}

/** Apply the shared CLI stdout policy before a blocking lifecycle command. */
function pmssStdoutHeartbeatStartForStdout(): void { if (pmssStdoutHeartbeatShouldStart(pmssStreamIsTty(STDOUT))) pmssStdoutHeartbeatStart(); }

/** Start a child that shares stdout and checks its parent's life each interval. */
function pmssStdoutHeartbeatStart(int $intervalSeconds = 5): ?int
{
    if ($intervalSeconds < 1 || isset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS'])) {
        return null;
    }

    $parentPid = getmypid();
    // A failed PID lookup must not turn kill -0 into a process-group probe.
    if (!is_int($parentPid) || $parentPid < 1) {
        return null;
    }
    $loop = 'while kill -0 '.(int) $parentPid.' 2>/dev/null; do printf "\\n"; sleep '.(int) $intervalSeconds.' 1>/dev/null; done';
    // exec makes proc_get_status() identify the loop itself, not a wrapper shell.
    // fd 1 is inherited by leaving it out: passing STDOUT would seek a redirected log file back.
    $process = @proc_open('exec /bin/sh -c '.escapeshellarg($loop), array(
        0 => array('file', '/dev/null', 'r'),
        2 => array('file', '/dev/null', 'w'),
    ), $pipes);
    // Startup and shutdown must agree on ownership; unrelated resources cannot be polled or reaped.
    if (!is_resource($process) || get_resource_type($process) !== 'process') {
        return null;
    }

    $GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS'] = $process;
    $retained = false;
    try {
        register_shutdown_function('pmssStdoutHeartbeatStop');
        // Registration callbacks can retire the owned child before the status probe.
        if (!is_resource($process) || get_resource_type($process) !== 'process') return null;
        $status = proc_get_status($process);
        // Status evidence cannot transfer a child whose handle was retired while observing it.
        if (!is_resource($process) || get_resource_type($process) !== 'process') return null;
        // Only native running evidence may retain the child; malformed status must still reap it.
        if (!is_array($status) || !is_int($status['pid'] ?? null) || $status['pid'] < 1 || ($status['running'] ?? null) !== true) {
            return null;
        }
        $retained = true;
        return $status['pid'];
    } finally {
        // Startup owns the child until shutdown registration and observation succeed.
        if (!$retained) pmssStdoutHeartbeatStop();
    }
}

/** Stop and reap the child before returning to the caller or exiting. */
function pmssStdoutHeartbeatStop(): void
{
    $process = $GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS'] ?? null;
    unset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']);
    if (!is_resource($process) || get_resource_type($process) !== 'process') {
        return;
    }
    pmssProcessTerminateAndClose($process, static function ($process): void {
        @proc_terminate($process);
    });
}
