<?php
/** Shared command process lifecycle; loaded through runtime/commands.php. */

/** Reap an owned child even if termination throws; callers retain handle guards and pipe cleanup. */
function pmssProcessTerminateAndClose($process, ?callable $terminate = null): void
{
    try {
        if ($terminate !== null) {
            $terminate($process);
        } elseif (function_exists('proc_terminate')) {
            @proc_terminate($process);
        }
    } finally {
        // Reaping retains normal finally precedence over termination faults.
        @proc_close($process);
    }
}

function pmssProcessCloseExitCode($process, $lastStatus = null): int
{
    $observedExitCode = is_array($lastStatus) ? ($lastStatus['exitcode'] ?? null) : null;
    $fallbackExitCode = is_int($observedExitCode) && $observedExitCode >= 0 ? $observedExitCode : null;
    // Only process resources reach proc_close(); malformed results cannot certify an exit status.
    $rc = is_resource($process) && get_resource_type($process) === 'process' ? @proc_close($process) : -1;
    return ($rc === -1 && $fallbackExitCode !== null) ? $fallbackExitCode : (is_int($rc) ? $rc : -1);
}

// Inherited-stdio commands still report the same result shape as piped capture.
function pmssCommandInheritedTtyCapture(string $bash, string $timeoutCommand, int $timeoutSec): array
{
    return pmssCommandProcessCapture($bash, $timeoutCommand, $timeoutSec, 0, false, '', 1, true, '', null, null, true);
}

/**
 * @return array{rc:int,stdout:string,stderr:string,timed_out:bool,launch_failed:bool,pipe_failed:bool}
 */
function pmssCommandPipedCapture(string $bash, string $timeoutCommand, int $timeoutSec, int $maxBuffer = 0, bool $mirrorOutput = false, string $launchError = 'proc_open failed', int $launchRc = 1, bool $retryLaunch = false, string $streamSelectError = 'stream_select failed', ?string $cwd = null, ?array $env = null): array
{
    return pmssCommandProcessCapture($bash, $timeoutCommand, $timeoutSec, $maxBuffer, $mirrorOutput, $launchError, $launchRc, $retryLaunch, $streamSelectError, $cwd, $env);
}

/** Keep launch and pipe failures on the same result contract. */
function pmssCommandProcessFailure(int $rc, string $error, bool $pipeFailed = false): array { return ['rc' => $rc, 'stdout' => '', 'stderr' => $error, 'timed_out' => false, 'launch_failed' => !$pipeFailed, 'pipe_failed' => $pipeFailed]; }

/** Launch, collect, and reap both I/O modes through one lifecycle; public wrappers keep their defaults. */
function pmssCommandProcessCapture(string $bash, string $timeoutCommand, int $timeoutSec, int $maxBuffer, bool $mirrorOutput, string $launchError, int $launchRc, bool $retryLaunch, string $streamSelectError, ?string $cwd, ?array $env, bool $inheritTty = false): array
{
    // Direct capture callers bypass shell quoting; proc_open() can truncate at a NUL.
    if (strpos($bash, "\0") !== false) {
        return pmssCommandProcessFailure($launchRc, 'unsafe proc_open command');
    }
    if ($cwd !== null && ($cwd === '' || pmssFilesystemPathHasNulByte($cwd) || is_dir($cwd) !== true)) {
        return pmssCommandProcessFailure($launchRc, 'unsafe proc_open cwd');
    }
    if ($env !== null) {
        $normalizedEnv = [];
        foreach ($env as $key => $value) {
            // Consume the entire variable name; $ also matches before a final newline.
            if (!is_string($key) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $key) !== 1
                || !is_scalar($value) || strpos((string) $value, "\0") !== false) {
                return pmssCommandProcessFailure($launchRc, 'unsafe proc_open environment');
            }
            $normalizedEnv[$key] = (string) $value;
        }
        $env = $normalizedEnv;
    }

    // Every piped command gets its own process group so a timeout reaches daemonizing
    // grandchildren. The inherited-TTY path deliberately does NOT: a separate group is not the
    // terminal's foreground group, so a child reading the TTY would stop on SIGTTIN. That path
    // is operator-supervised, where an orphan is visible; this one is the unattended path.
    $bash = $inheritTty ? $bash : pmssCommandProcessGroupWrap($bash, $timeoutSec);

    $pipes = [];
    // Inherited stdio is left out of the spec so the child gets fds 0-2 as they are. Passing the
    // STDIN/STDOUT/STDERR resources makes proc_open cast them to fds, and that cast seeks a regular
    // file back to the stream's own write position, so a redirected log loses everything that
    // echo or a child wrote after the caller's last fwrite.
    $descriptor = $inheritTty ? [] : pmssProcessPipeDescriptorSpec();
    for ($attempt = 0; $attempt < ($retryLaunch ? 2 : 1); $attempt++) {
        if ($attempt > 0) usleep(500000);
        // Inherited-terminal launch warnings remain visible as before.
        $process = $inheritTty ? proc_open($bash, $descriptor, $pipes) : @proc_open($bash, $descriptor, $pipes, $cwd, $env);
        if (is_resource($process)) break;
    }
    if (!is_resource($process)) {
        return pmssCommandProcessFailure($launchRc, $launchError);
    }
    $pipeFailed = false;
    $pipeSetupComplete = false;
    try {
        foreach ($inheritTty ? [] : [0, 1, 2] as $index) {
            if (!isset($pipes[$index]) || !is_resource($pipes[$index])) { $pipeFailed = true; break; }
        }
        if (!$inheritTty && !$pipeFailed) {
            $pipeFailed = fclose($pipes[0]) !== true; // Only native close success may transfer child ownership to capture.
            foreach ([1, 2] as $index) {
                if (@stream_set_blocking($pipes[$index], false) !== true) { $pipeFailed = true; break; }
            }
        }
        $pipeSetupComplete = !$pipeFailed;
    } finally {
        // Setup owns the child until every pipe is ready, including when setup throws.
        if (!$pipeSetupComplete) {
            try {
                pmssProcessPipesClose($pipes);
            } finally {
                pmssProcessTerminateAndClose($process);
            }
        }
    }
    if ($pipeFailed) {
        return pmssCommandProcessFailure($launchRc, 'proc_open pipes unavailable', true);
    }

    try {
        $startedAt = microtime(true);
        $lastStatus = null;
        $capture = $inheritTty ? ['stdout' => '', 'stderr' => '', 'timed_out' => false]
            : pmssCommandOutputPipesDrain($pipes, $timeoutSec, $startedAt, $maxBuffer, $mirrorOutput, $streamSelectError);
        if (!$inheritTty) pmssProcessPipesClose([$pipes[1], $pipes[2]]);
        // Both modes wait here; closed pipes do not prove a bounded child has exited.
        // Keep inherited-terminal cadence, strict deadline and failed-status behavior.
        if ($inheritTty || (!$capture['timed_out'] && $timeoutSec > 0)) {
            // A piped child is often still exiting on the first check: start short, back off to 100 ms.
            $pause = $inheritTty ? 200000 : 500;
            while (true) {
                $status = proc_get_status($process);
                $lastStatus = is_array($status) ? $status : $lastStatus;
                if (!is_array($status)) { $capture['timed_out'] = !$inheritTty; break; }
                if (empty($status['running'])) break;
                if ($timeoutSec > 0) {
                    $elapsed = microtime(true) - $startedAt;
                    if ($inheritTty ? $elapsed > $timeoutSec : $elapsed >= $timeoutSec) { $capture['timed_out'] = true; break; }
                }
                usleep($pause);
                if (!$inheritTty) $pause = min($pause * 2, 100000);
            }
        }
        $rc = $capture['timed_out']
            ? pmssCommandTimeoutClose($process, $timeoutCommand, $timeoutSec, $startedAt)
            : pmssProcessCloseExitCode($process, $lastStatus);

        return ['rc' => $rc] + $capture + ['launch_failed' => false, 'pipe_failed' => false];
    } catch (\Throwable $error) {
        // Capture owns the ready child too: observation faults must not strand it.
        try {
            pmssProcessPipesClose($pipes);
        } finally {
            // Timeout logging can throw after reaping; never signal a closed process.
            if (is_resource($process)) {
                pmssProcessTerminateAndClose($process, static function ($process): void {
                    pmssCommandTimeoutTerminate($process);
                });
            }
        }
        throw $error;
    }
}
