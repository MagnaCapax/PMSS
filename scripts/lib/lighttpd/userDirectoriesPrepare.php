<?php
/**
 * Per-user lighttpd directory, socket, and freshness helpers.
 *
 * @license GPL-3.0-only
 */

require_once __DIR__.'/../user/directories.php';
require_once __DIR__.'/userFileWrite.php';

// Slow synchronous writes can take seconds each; schema preparation needs more than the default 120 seconds.
const PMSS_WEBDAV_LOCK_DATABASE_TIMEOUT_SEC = 300;

// lighttpd 1.4.69 src/mod_webdav.c: MOD_WEBDAV_SQLITE_CREATE_TABLE_PROPERTIES and MOD_WEBDAV_SQLITE_CREATE_TABLE_LOCKS, word for word
// except one default: ownerinfo gets DEFAULT of an empty string, because the lock INSERT of lighttpd 1.4.53 (Debian 10) names no ownerinfo and
// would fail on a NOT NULL column without one; 1.4.59 and later name it, and their own migration adds the same default to older databases.
const PMSS_WEBDAV_LOCK_DATABASE_SCHEMA_SQL = "BEGIN;\n"
    .'CREATE TABLE IF NOT EXISTS properties ('
    .'  resource TEXT NOT NULL,  prop TEXT NOT NULL,  ns TEXT NOT NULL,  value TEXT NOT NULL,'
    ."  PRIMARY KEY(resource, prop, ns));\n"
    .'CREATE TABLE IF NOT EXISTS locks ('
    .'  locktoken TEXT NOT NULL,  resource TEXT NOT NULL,  lockscope TEXT NOT NULL,'
    ."  locktype TEXT NOT NULL,  owner TEXT NOT NULL,  ownerinfo TEXT NOT NULL DEFAULT '',"
    ."  depth INT NOT NULL,  timeout TIMESTAMP NOT NULL,  PRIMARY KEY(locktoken));\n"
    ."COMMIT;\n";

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

function pmssLighttpdNewestConfigMtime(string $homeDir, string $configPath): ?float
{
    $newest = null;
    $lighttpdDir = rtrim($homeDir, '/').'/.lighttpd';
    $paths = array_merge([$configPath, $lighttpdDir.'/custom'], glob($lighttpdDir.'/custom.d/*.conf') ?: []);
    $paths = array_filter($paths, 'pmssRegularFilePathIsReadable');

    // Removing a fragment cannot raise the surviving files' maximum mtime.
    // Watch the directory itself so the watchdog sees deletions too. (Refs #874)
    $customDir = $lighttpdDir.'/custom.d';
    if (is_dir($customDir) && !is_link($customDir)) {
        $paths[] = $customDir;
    }

    // filemtime() drops the fraction that orders a write against a restart in the same second; find keeps it. (Refs #1241)
    @exec('find -P '.implode(' ', array_map('escapeshellarg', $paths))." -maxdepth 0 -printf '%T@\\n' 2>/dev/null", $out, $rc);
    if ($paths !== [] && $rc === 0 && count($out) === count($paths) && preg_grep('/\A\d+\.\d+\z/', $out) === $out) return max(array_map('floatval', $out));
    foreach ($paths as $path) {
        $mtime = @filemtime($path);
        if (is_int($mtime)) {
            // Without the fraction the write may lie anywhere in its second: count its end, so no restart is skipped.
            $newest = $newest === null ? $mtime + 1 : max($newest, $mtime + 1);
        }
    }

    return $newest;
}

function pmssLighttpdConfigNewerThanProcess(string $homeDir, string $configPath, ?float $processStartTime): bool
{
    if ($processStartTime === null) {
        return false;
    }

    $configMtime = pmssLighttpdNewestConfigMtime($homeDir, $configPath);
    return $configMtime !== null && $configMtime > $processStartTime;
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

    // Prepare both tables before the bounded start, with one commit and no root database access (ADR 0121).
    try {
        $account = pmssAccountPathIdentity($user, $homeDir);
        $target = escapeshellarg($lockFile);
        $command = 'test ! -L '.$target.' && test -f '.$target
            .' && test "$(stat -c %h -- '.$target.')" = 1'
            .' && exec sqlite3 -batch -bail -init /dev/null -cmd '.escapeshellarg('.timeout 10000').' '.$target;
        if (is_array($account) && @fileowner($lockFile) === $account['uid']
            && pmssAccountPathRun($user, $homeDir, [$lockFile], $command,
                PMSS_WEBDAV_LOCK_DATABASE_SCHEMA_SQL, PMSS_WEBDAV_LOCK_DATABASE_TIMEOUT_SEC)) {
            return;
        }
    } catch (\Throwable $error) {
        // A failed bootstrap must not abort the remaining account configuration.
    }
    error_log("Unable to initialize WebDAV lock database for {$user}: {$lockFile}");
}
