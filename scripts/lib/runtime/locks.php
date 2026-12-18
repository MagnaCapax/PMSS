<?php
/**
 * Runtime lock helpers shared by CLI tools and cron entrypoints.
 *
 * Handle operations accept open streams only. Other resources (including
 * stream contexts) follow the existing false/empty/no-op failure paths.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/config.php';
require_once __DIR__.'/lockDescriptors.php';
pmssConstantDefaultsDefine(['PMSS_UPDATE_LOCK_FDS_ENV' => 'PMSS_UPDATE_LOCK_FDS', 'PMSS_CRON_LOCK_BUSY_EXIT' => 75]);

function pmssLockFileAcquire(string $path, bool $nonBlocking = false, string $mode = 'c', bool $createParentDir = false, bool $closeOnBusy = true, ?bool &$busy = null)
{
    $busy = false;
    // A truncating open destroys state before flock can report contention.
    // Reject empty/NUL modes too, before either fopen or parent creation.
    if ($mode === '' || strpos($mode, "\0") !== false || $mode[0] === 'w'
        || !pmssLockFilePathIsSafe($path)
        || ($createParentDir && !pmssDirEnsureExists(dirname($path), 0755))
        || ($handle = @fopen($path, $mode)) === false) return false;
    $retained = false;
    try {
        if (!pmssLockFileHandleMatchesPath($handle, $path) || !pmssStreamHandleIsOpen($handle)) return false;
        $busy = @flock($handle, LOCK_EX | ($nonBlocking ? LOCK_NB : 0)) !== true;
        if (!pmssStreamHandleIsOpen($handle) || ($busy && $closeOnBusy)) return false;
        $retained = true;
        return $handle;
    } finally {
        // Callbacks may retire the stream; clean up only surviving, untransferred handles.
        if (!$retained && pmssStreamHandleIsOpen($handle)) @fclose($handle);
    }
}

/** Acquire a cron lock; callers must retain the stream until their work ends. */
function pmssCronLockAcquire(string $name, ?callable $onBusy = null, ?callable $acquire = null)
{
    $path = pmssRuntimeLockPath('pmss-'.$name.'.lock');
    $handle = $acquire === null ? pmssLockFileAcquire($path, true) : $acquire($path);
    // A failed or malformed acquisition cannot transfer a usable lock to the caller.
    if (pmssStreamHandleIsOpen($handle)) return $handle;
    // Preserve legacy skip output and status, including silent and alerting jobs.
    $message = $name.' already running; skipping';
    if ($onBusy !== null) exit((int) $onBusy($message));
    fwrite(STDERR, $message."\n");
    exit(0);
}

/** Legacy watchdogs send timestamped skip notices to stdout. */
function pmssCronLockSkipLog(string $message): void { echo pmssLogFormatTimestampedLine($message); }

/** Replace a locked stream only after a successful seek; callbacks must leave it live at every stage. */
function pmssLockHandleWritePayload($handle, string $payload): bool
{
    return pmssStreamHandleIsOpen($handle) && @rewind($handle) === true
        && pmssStreamHandleIsOpen($handle) && @ftruncate($handle, 0) === true
        && pmssStreamHandleIsOpen($handle) && @fwrite($handle, $payload) === strlen($payload)
        && pmssStreamHandleIsOpen($handle) && @fflush($handle) === true && pmssStreamHandleIsOpen($handle);
}

/** Record the current process id in an acquired lock handle. */
function pmssLockHandleWritePid($handle): bool
{
    $pid = getmypid();
    // Missing process identity must not truncate an existing lock payload.
    return is_int($pid) && $pid > 0 && pmssLockHandleWritePayload($handle, (string) $pid);
}

/** Normalize and validate the basename before resolving its runtime lock path. */
function pmssRuntimeLockPath(string $basename): string
{
    $basename = ltrim($basename, '/');
    // A failed forbidden-byte scan cannot authorize lock-directory setup or a lock path.
    if ($basename === '' || $basename === '.' || $basename === '..' || strpos($basename, '/') !== false || preg_match('/[\r\n\0]/', $basename) !== 0) {
        throw new RuntimeException('Unsafe runtime lock basename');
    }
    return pmssRuntimeLockDir().'/'.$basename;
}

/**
 * Directory for runtime locks: root-owned, never a world-writable shared directory.
 *
 * Every caller of the runtime lock helpers runs as root (/scripts is 0750 root). A lock
 * in a shared world-writable directory is not under root's control, so the
 * lock lives under the root-owned /run/pmss tree instead. The directory is 0700: flock()
 * does not need write access, so lock files must not even be openable by other accounts.
 * The parent is private too; customer projections live under /var/lib/pmss.
 * PMSS_RUNTIME_LOCK_DIR overrides the location for hermetic tests.
 */
function pmssRuntimeLockDir(): string
{
    $override = getenv('PMSS_RUNTIME_LOCK_DIR');
    $dir = is_string($override) && $override !== '' ? rtrim($override, '/') : '/run/pmss/locks';
    // Refuse malformed or redirected lock roots before any filesystem mutation.
    if ($dir === '' || pmssFilesystemPathHasNulByte($dir) || is_link($dir)) {
        throw new RuntimeException('Unsafe runtime lock directory');
    }
    if (!is_dir($dir)) {
        if (!is_dir(dirname($dir))) {
            @mkdir(dirname($dir), 0755, true);
        }
        @mkdir($dir, 0700);
    }
    // Keep the legacy default-path result when an unprivileged caller cannot
    // create /run; explicit overrides must resolve to a usable lock root.
    if (is_string($override) && $override !== '' && (is_link($dir) || !is_dir($dir))) {
        throw new RuntimeException('Unsafe runtime lock directory');
    }
    $perms = @fileperms($dir);
    // Never re-mode a shared sticky directory (e.g. a mistaken override pointing at /tmp).
    if (is_int($perms) && !is_link($dir) && ($perms & 01000) === 0 && ($perms & 0077) !== 0) {
        @chmod($dir, 0700);
    }
    return $dir;
}

function pmssLockHandleRelease($handle, bool $unlock = true): void
{
    if (!pmssStreamHandleIsOpen($handle)) return;
    try {
        $unlock && @flock($handle, LOCK_UN);
    } finally {
        // Close surviving streams after unlock faults, without masking a fault by closing twice.
        if (pmssStreamHandleIsOpen($handle)) @fclose($handle);
    }
}
