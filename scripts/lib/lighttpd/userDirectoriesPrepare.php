<?php
/**
 * Per-user lighttpd directory, socket, and freshness helpers.
 *
 * @license GPL-3.0-only
 */

require_once __DIR__.'/../user/directories.php';
require_once __DIR__.'/userFileWrite.php';

function pmssShouldConfigureLighttpdForHome(string $homeDir): bool
{
    return is_dir($homeDir)
        && !is_link($homeDir)
        && !is_dir($homeDir.'/www-disabled')
        && is_dir($homeDir.'/www')
        && file_exists($homeDir.'/.rtorrent.rc');
}

function pmssLighttpdWatchdogSocketPaths(string $homeDir, string $configPath): array
{
    $baseSocketPath = rtrim($homeDir, '/').'/.lighttpd/php.socket';
    $config = (string) (pmssReadRegularFileContentsVerified($configPath, null, 1048576) ?? '');
    $maxProcs = preg_match('/"max-procs"\s*=>\s*([0-9]+)/', $config, $matches) === 1 ? (int) $matches[1] : 0;
    $minProcs = preg_match('/"min-procs"\s*=>\s*([0-9]+)/', $config, $matches) === 1 ? (int) $matches[1] : 0;

    if ($maxProcs <= 0) {
        return [$baseSocketPath.'-0'];
    }

    return array_map(static function ($index) use ($baseSocketPath) {
        return $baseSocketPath.'-'.$index;
    }, range(0, min($maxProcs, $minProcs > 0 ? $minProcs : $maxProcs) - 1));
}

/** The files whose change makes the running lighttpd stale: main config, custom, custom.d fragments, and custom.d itself. */
function pmssLighttpdWatchedConfigPaths(string $homeDir, string $configPath): array
{
    $lighttpdDir = rtrim($homeDir, '/').'/.lighttpd';
    $paths = array_merge([$configPath, $lighttpdDir.'/custom'], glob($lighttpdDir.'/custom.d/*.conf') ?: []);
    $paths = array_values(array_filter($paths, 'pmssRegularFilePathIsReadable'));

    // Removing a fragment cannot raise the surviving files' maximum mtime.
    // Watch the directory itself so the watchdog sees deletions too. (Refs #874)
    $customDir = $lighttpdDir.'/custom.d';
    if (is_dir($customDir) && !is_link($customDir)) {
        $paths[] = $customDir;
    }

    return $paths;
}

function pmssLighttpdNewestConfigMtime(string $homeDir, string $configPath): ?int
{
    $newest = null;
    foreach (pmssLighttpdWatchedConfigPaths($homeDir, $configPath) as $path) {
        $mtime = @filemtime($path);
        if (is_int($mtime)) {
            $newest = $newest === null ? $mtime : max($newest, $mtime);
        }
    }

    return $newest;
}

/**
 * Newest mtime of the watched files with its fraction (PHP's filemtime() drops it), read in one find call.
 * Null when it cannot be read exactly, so the caller keeps the whole-second answer.
 */
function pmssLighttpdNewestConfigMtimeExact(string $homeDir, string $configPath): ?float
{
    $paths = pmssLighttpdWatchedConfigPaths($homeDir, $configPath);
    foreach ($paths as $path) {
        // Absolute only: find would read a leading '-', '!' or '(' as an expression, and NUL breaks the shell word.
        if ($path[0] !== '/' || strpos($path, "\0") !== false) return null;
    }
    if ($paths === []) return null;

    $output = [];
    $rc = 1;
    @exec('find -P '.implode(' ', array_map('escapeshellarg', $paths))." -maxdepth 0 -printf '%T@\\n' 2>/dev/null", $output, $rc);
    if ($rc !== 0 || count($output) !== count($paths)) return null;

    $newest = null;
    foreach ($output as $line) {
        if (preg_match('/\A\d+\.\d+\z/', $line) !== 1) return null;
        $newest = max($newest ?? 0.0, (float) $line);
    }

    return $newest;
}

/**
 * True when a watched config file changed after the running process started.
 * $processStartTime is the whole-second start; $exactStartTime, when the caller has it, is the same start with its
 * fraction. Whole seconds decide unless the newest file and the start share a second: only then is the files'
 * fraction read ($exactMtime, default pmssLighttpdNewestConfigMtimeExact). Any missing fraction keeps the
 * whole-second rule, so a restart is never skipped for want of precision.
 *
 * @param null|callable(string,string):?float $exactMtime
 */
function pmssLighttpdConfigNewerThanProcess(string $homeDir, string $configPath, ?int $processStartTime, ?float $exactStartTime = null, ?callable $exactMtime = null): bool
{
    if ($processStartTime === null) {
        return false;
    }

    $configMtime = pmssLighttpdNewestConfigMtime($homeDir, $configPath);
    if ($configMtime === null) {
        return false;
    }
    $wholeSecondAnswer = $configMtime > $processStartTime;
    if ($exactStartTime === null) {
        return $wholeSecondAnswer;
    }
    $startSecond = (int) floor($exactStartTime);
    if ($configMtime !== $startSecond) {
        // Different seconds: the second alone decides, in either direction.
        return $configMtime > $startSecond;
    }

    $exactMtimeValue = ($exactMtime ?? 'pmssLighttpdNewestConfigMtimeExact')($homeDir, $configPath);
    return $exactMtimeValue === null ? $wholeSecondAnswer : $exactMtimeValue > $exactStartTime;
}

/** Prepare runtime paths; report the failed prerequisite without repairing refused links. */
function pmssPrepareLighttpdUserDirectories(string $user, string $homeDir, bool $deflateEnabled, ?string &$failureReason = null): bool
{
    $failureReason = 'Invalid username or missing/symlinked home';
    if (!pmssValidateUsername($user) || !is_dir($homeDir) || is_link($homeDir)) {
        return false;
    }

    $directories = ['.lighttpd' => 0751, '.lighttpd/custom.d' => 0750, '.lighttpd/upload' => 0751, 'www/public' => 0751];
    if ($deflateEnabled) {
        $directories['.lighttpd/compress'] = 0751;
    }
    foreach ($directories as $directory => $mode) {
        $path = $homeDir.'/'.$directory;
        if ($directory === 'www/public' && is_link($path)) {
            if (readlink($path) === '../.local/share/pmss/public'
                && is_dir($path)
                && pmssPathSegmentsAreSafe(dirname($path), false, false)) {
                continue;
            }
            $failureReason = 'Refusing unexpected symlink at www/public';
            return false;
        }
        $failureReason = 'Unable to prepare directory '.$directory;
        if (!pmssEnsureUserHomeDir($user, $homeDir, $directory, $mode)) {
            return false;
        }
    }

    $customFile = $homeDir.'/.lighttpd/custom';
    $failureReason = 'Refusing unsafe .lighttpd/custom path';
    if (!pmssLockFilePathIsSafe($customFile)) {
        return false;
    }

    if (!file_exists($customFile)) {
        $failureReason = 'Unable to create .lighttpd/custom';
        if (!pmssReplaceAccountFile($user, $homeDir, $customFile, '', 0640)) {
            return false;
        }
    } else {
        // Converge legacy file modes without rewriting customer configuration.
        pmssAccountFileApplyMetadata($user, $homeDir, $customFile, 0640);
    }

    $failureReason = null;
    return true;
}

/** True when ~/.lighttpd itself is a real directory of the home's owner, never a link root would follow. */
function pmssLighttpdAccountDirReady(string $homeDir): bool
{
    $directory = rtrim($homeDir, '/').'/.lighttpd';
    clearstatcache(true, $directory);
    $entry = @lstat($directory);
    $home = @lstat($homeDir);
    return is_array($entry) && is_array($home) && ($entry['mode'] & 0170000) === 0040000
        && ($home['mode'] & 0170000) === 0040000 && $entry['uid'] === $home['uid'];
}

function pmssEnsureWebdavLockDatabase(string $user, string $homeDir): void
{
    $lighttpdDir = $homeDir.'/.lighttpd';
    if (!is_dir($lighttpdDir) || is_link($lighttpdDir)) {
        return;
    }

    $lockFile = $lighttpdDir.'/webdav.lock.db';
    if (is_link($lockFile)) {
        return;
    }
    if (!file_exists($lockFile)) {
        if (!pmssReplaceAccountFile($user, $homeDir, $lockFile, '', 0600)) {
            return;
        }
        clearstatcache(true, $lockFile);
    }
    if (!is_file($lockFile)) {
        return;
    }

    pmssAccountFileApplyMetadata($user, $homeDir, $lockFile, 0600);
    clearstatcache(true, $lockFile);
}
