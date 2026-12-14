<?php
/**
 * Htpasswd synchronization helpers.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../runtime.php';
pmssRequireRelativeFiles(__DIR__, ['userFileWrite.php', '../user/shadow.php']);

/** Largest per-user htpasswd file root reads; a bigger file is left unread and unchanged. */
const PMSS_USER_HTPASSWD_MAX_BYTES = 65536;

/**
 * Write a crypt()-compatible htpasswd entry for a managed user.
 *
 * Existing entries for the same user are replaced atomically so repeated syncs
 * converge on one credential line without duplicating the account. Keep mode
 * preserves a populated account line, but only after the verified read succeeds.
 * Outcome is written/kept on success and null on failure.
 */
function pmssUserHtpasswdHashWrite(string $htpasswdPath, string $username, string $passwordHash, string $owner, bool $keepExisting = false, ?string &$outcome = null): bool
{
    $outcome = null;
    $username = trim($username);
    if (
        !pmssUserFilePathIsSafe($htpasswdPath)
        || $username === ''
        || $passwordHash === ''
        || $owner === ''
        || strpos($username, ':') !== false
        || strpos($passwordHash, ':') !== false
        || preg_match('/[\r\n\0]/', $username) === 1
        || preg_match('/[\r\n\0]/', $passwordHash) === 1
    ) {
        return false;
    }

    $lines = array();
    clearstatcache(true, $htpasswdPath);
    if (@lstat($htpasswdPath) !== false) {
        // Read the opened inode: a single-link regular file within the size bound. A link,
        // special file or oversize file is refused; an older owner is repaired by the writer below.
        $existing = pmssReadRegularFileContentsVerified($htpasswdPath, null, PMSS_USER_HTPASSWD_MAX_BYTES);
        if ($existing === null) {
            return false;
        }
        $lines = preg_split('/\r?\n/', $existing);
        // A trailing newline leaves one empty tail element; the file() form never had it.
        if (end($lines) === '') {
            array_pop($lines);
        }
    }

    $entry = $username.':'.$passwordHash;
    $updatedLines = array();
    $replaced = false;
    foreach ($lines as $line) {
        if (!is_string($line)) {
            continue;
        }

        if (strpos($line, $username.':') === 0) {
            if ($keepExisting && explode(':', $line, 3)[1] !== '') {
                $outcome = 'kept';
                return true;
            }
            if (!$replaced) {
                $updatedLines[] = $entry;
                $replaced = true;
            }
            continue;
        }

        $updatedLines[] = $line;
    }

    if (!$replaced) {
        $updatedLines[] = $entry;
    }

    $content = implode("\n", $updatedLines)."\n";
    $account = function_exists('posix_getpwnam') ? @posix_getpwnam($owner) : false;
    if (is_array($account) && is_file($htpasswdPath) && !is_link($htpasswdPath)
        && @fileowner($htpasswdPath) !== $account['uid']) {
        // Existing installations can carry an older owner; normalize it once.
        $written = pmssWriteUserFile($htpasswdPath, $content, $owner, 0640);
    } else {
        $written = pmssReplaceAccountFile($owner, dirname(dirname($htpasswdPath)), $htpasswdPath, $content, 0640);
    }
    $outcome = $written ? 'written' : null;
    return $written;
}

/** Shadow formats portable across lighttpd, the PHP panel and rclone (ADR 0117). */
function pmssUserHtpasswdShadowHashPortable(string $hash): bool
{
    return strpos($hash, '$2b$') === 0 || strpos($hash, '$2y$') === 0;
}

/**
 * Mirror portable shadow hashes; otherwise keep a populated account web login.
 *
 * No plaintext is available to re-hash for the PHP panel and rclone readers.
 * Missing/empty account lines still take the shadow hash, portable or otherwise.
 */
function pmssUserHtpasswdSyncFromShadow(string $username, string $shadowPath = '/etc/shadow', ?string $htpasswdPath = null, ?string &$outcome = null): bool
{
    $outcome = null;
    $homeRoot = pmssDirPathResolve(null, 'PMSS_HOME_DIR', '/home');

    $passwordHash = pmssUserShadowPasswordHashRead($username, $shadowPath);
    if ($passwordHash === '') {
        return false;
    }

    if ($htpasswdPath === null || trim($htpasswdPath) === '') {
        $htpasswdPath = $homeRoot.'/'.$username.'/.lighttpd/.htpasswd';
    }

    return pmssUserHtpasswdHashWrite($htpasswdPath, $username, $passwordHash, $username,
        !pmssUserHtpasswdShadowHashPortable($passwordHash), $outcome);
}

/**
 * Restore a missing per-user .htpasswd from the account's shadow hash.
 *
 * Panel login reads this file, and nothing else rebuilds it once lighttpd
 * support files are regenerated around it, so the account looks healthy while
 * every login is refused. Only an absent entry counts as missing: an existing
 * file, link or directory is left to the writer's own refusals, and a missing
 * .lighttpd directory is left to config regeneration. An unusable (locked or
 * empty) hash writes nothing. Returns true only when the file was written.
 */
function pmssUserHtpasswdRestoreIfMissing(string $username, string $homeDir, string $shadowPath = '/etc/shadow'): bool
{
    $htpasswdPath = rtrim($homeDir, '/').'/.lighttpd/.htpasswd';
    clearstatcache(true, $htpasswdPath);
    if (@lstat($htpasswdPath) !== false) {
        return false;
    }
    $lighttpdDir = dirname($htpasswdPath);
    if (!is_dir($lighttpdDir) || is_link($lighttpdDir)) {
        return false;
    }

    return pmssUserHtpasswdSyncFromShadow($username, $shadowPath, $htpasswdPath, $outcome)
        && $outcome === 'written';
}
