<?php
/** Snapshot log primitives loaded by the shared runtime facade. */

/** Resolve env log path, stamp time once, and run a snapshot callback returning an integer exit code. */
function pmssRunSnapshotLogTask(string $scriptName, string $envKey, string $defaultLogPath, callable $callback): int
{
    $timestamp = date('Y-m-d\\TH:i:s'); $oldUmask = null; $handle = false; $result = 1;
    try {
        if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
            return pmssCliReturnWithStderr(basename($scriptName)." must be run as root.\n");
        }
        $oldUmask = umask(0077);
        $logPath = pmssResolvePathFromEnv($envKey, $defaultLogPath);
        // Reject malformed filenames before creating parents or reaching fopen().
        if (!pmssPathSegmentsAreSafe($logPath, true, true, true, false)
            || !pmssLockFilePathIsSafe($logPath)) {
            return 1;
        }
        if (!pmssDirEnsureExists(dirname($logPath), 0755)
            || !pmssPathSegmentsAreSafe($logPath, true, true, true, false)
            || !pmssLockFilePathIsSafe($logPath)) {
            return 1;
        }
        $handle = @fopen($logPath, 'ab');
        if (!pmssStreamHandleIsOpen($handle)) {
            return 1;
        }
        // Append opens must still refer to the checked regular path before chmod.
        if (!pmssLockFileHandleMatchesPath($handle, $logPath) || !pmssStreamHandleIsOpen($handle)) {
            return 1;
        }
        // Only native success confirms the log's private mode before collection.
        if (@chmod($logPath, 0600) !== true || !pmssStreamHandleIsOpen($handle)) {
            return 1;
        }
        // Only native success establishes serialization; malformed observations cannot authorize collection.
        if (function_exists('flock') && @flock($handle, LOCK_EX) !== true) {
            return 1;
        }
        // Setup callbacks can retire the stream; transfer only a still-live handle to collection.
        if (!pmssStreamHandleIsOpen($handle)) return 1;
        $status = $callback($handle, $timestamp);
        // Only an integer callback status can certify completion; coercion can turn failure into zero.
        $result = is_int($status) ? $status : 1;
        // A successful callback cannot certify buffered output that failed to flush.
        // Callbacks that close their stream retain responsibility for its completion.
        // A flush that retires the stream cannot transfer it to successful cleanup.
        if ($result === 0 && pmssStreamHandleIsOpen($handle)
            && (@fflush($handle) !== true || !pmssStreamHandleIsOpen($handle))) $result = 1;
    } finally {
        try {
            // Skip callback-closed streams; a failed close only replaces a successful callback status.
            if (pmssStreamHandleIsOpen($handle) && @fclose($handle) !== true && $result === 0) $result = 1;
        } finally {
            // Stream cleanup can throw too; always restore the caller's creation mask.
            if ($oldUmask !== null) umask($oldUmask);
        }
    }
    return $result;
}

// Append one newline-terminated line to a snapshot log.
function pmssSnapshotWriteLine($handle, string $line): void
{
    // Keep invalid or closed handles on the legacy best-effort no-op path.
    if (!pmssStreamHandleIsOpen($handle)) return;
    pmssStreamWriteAll($handle, $line.PHP_EOL);
}

/** Keep warning codes and field keys as single log tokens. */
function pmssSnapshotWarnToken(string $value, string $fallback = 'field'): string
{
    $token = preg_replace('/[^A-Za-z0-9_.-]+/', '_', trim($value));
    // Only replacement text may become a token; failed observations retain the caller's fallback.
    $token = is_string($token) ? trim($token, '_') : '';
    if ($token === '') {
        $token = $fallback;
    }

    return substr($token, 0, 64);
}

// Append a normalized warning line to a snapshot log.
function pmssSnapshotWriteWarn($handle, string $timestamp, string $code, array $fields = [], array $output = []): void
{
    if ($output !== []) {
        $excerpt = trim(pmssLogWhitespaceCollapse(implode(' ', array_slice($output, 0, 5))));
        if ($excerpt !== '') {
            $fields['msg'] = substr($excerpt, 0, 300);
        }
    }

    $line = $timestamp.' WARN '.pmssSnapshotWarnToken($code, 'warn');
    foreach ($fields as $key => $value) {
        $value = substr(pmssLogLineCompact((string) $value), 0, 300);
        if ($value === '') {
            continue;
        }

        $line .= ' '.pmssSnapshotWarnToken((string) $key).'='.$value;
    }

    pmssSnapshotWriteLine($handle, $line);
}
