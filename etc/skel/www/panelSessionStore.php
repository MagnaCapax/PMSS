<?php
/**
 * Customer-side flat-file panel session storage.
 *
 * @license GPL-3.0-only
 */

const PMSS_PANEL_SESSION_COOKIE = 'pmss_panel_session';
const PMSS_PANEL_SESSION_FILE = 'panel-session';
const PMSS_PANEL_SESSION_ABSOLUTE_LIFETIME = 28800;
const PMSS_PANEL_SESSION_IDLE_TIMEOUT = 1800;
const PMSS_PANEL_SESSION_LOCK_FILE = 'panel-session.lock';
const PMSS_PANEL_SESSION_LOCK_WAIT = 2.0;

function pmssPanelSessionPaths(?string $homeDir = null): array
{
    $homeDir = rtrim($homeDir ?: dirname(__DIR__), '/');
    $lighttpdDir = $homeDir.'/.lighttpd';

    return ['home' => $homeDir, 'dir' => $lighttpdDir, 'session' => $lighttpdDir.'/'.PMSS_PANEL_SESSION_FILE, 'lock' => $lighttpdDir.'/'.PMSS_PANEL_SESSION_LOCK_FILE, 'htpasswd' => $lighttpdDir.'/.htpasswd', 'log' => $lighttpdDir.'/error.log'];
}

function pmssPanelSessionUsername(?string $homeDir = null): string
{
    $user = basename(rtrim($homeDir ?: dirname(__DIR__), '/'));
    return preg_match('/^[a-z][a-z0-9]{0,7}$/D', $user) === 1 ? $user : '';
}

function pmssPanelSessionToken(): string { return bin2hex(random_bytes(32)); }

function pmssPanelSessionHexOrEmpty($value): string { $value = is_scalar($value) ? (string) $value : ''; return preg_match('/^[0-9a-f]{64}$/D', $value) === 1 ? $value : ''; }

function pmssPanelSessionIntOrZero($value): int { return is_numeric($value) && (int) $value >= 0 ? (int) $value : 0; }

function pmssPanelSessionParse(string $content): array
{
    $session = [];
    foreach (explode("\n", $content) as $line) {
        if (preg_match('/^([a-z]+)=([A-Za-z0-9]*)$/D', rtrim($line, "\r"), $matches) === 1) {
            $session[$matches[1]] = in_array($matches[1], ['created', 'seen', 'failed'], true)
                ? pmssPanelSessionIntOrZero($matches[2])
                : $matches[2];
        }
    }

    return $session;
}

function pmssPanelSessionSerialize(array $session): string
{
    $fields = [
        'id' => pmssPanelSessionHexOrEmpty($session['id'] ?? ''),
        'csrf' => pmssPanelSessionHexOrEmpty($session['csrf'] ?? ''),
        'created' => (string) pmssPanelSessionIntOrZero($session['created'] ?? 0),
        // Ten digits at a fixed width: the gate refreshes this field in place and needs the same byte count.
        'seen' => sprintf('%010d', pmssPanelSessionIntOrZero($session['seen'] ?? 0)),
        'failed' => (string) pmssPanelSessionIntOrZero($session['failed'] ?? 0),
    ];

    $content = '';
    foreach ($fields as $key => $value) {
        $content .= $key.'='.$value."\n";
    }
    return $content;
}

function pmssPanelSessionRead(array $paths): array
{
    $path = (string) ($paths['session'] ?? '');
    if ($path === '' || !is_file($path) || is_link($path) || filesize($path) > 4096) {
        return [];
    }

    $content = @file_get_contents($path);
    return is_string($content) ? pmssPanelSessionParse($content) : [];
}

/** Publish a whole record by atomic replacement; callers that read first hold pmssPanelSessionLocked(). */
function pmssPanelSessionWrite(array $paths, array $session): bool
{
    $dir = (string) ($paths['dir'] ?? '');
    $path = (string) ($paths['session'] ?? '');
    if ($dir === '' || $path === '' || is_link($path) || (file_exists($path) && !is_file($path))) {
        return false;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0751, true)) {
        return false;
    }

    $tmp = @tempnam($dir, 'panel-session-');
    if (!is_string($tmp) || $tmp === '' || is_link($tmp)) {
        return false;
    }
    @chmod($tmp, 0600);
    if (@file_put_contents($tmp, pmssPanelSessionSerialize($session), LOCK_EX) === false || !@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }

    @chmod($path, 0600);
    return is_file($path) && !is_link($path);
}

function pmssPanelSessionDelete(array $paths): void { $path = (string) ($paths['session'] ?? ''); if ($path !== '' && is_file($path) && !is_link($path)) @unlink($path); }

/**
 * Run $work while holding the record's write lock; true when it ran, its return value landing in $result.
 *
 * Every PHP writer of the record (publish, delete, token and counter updates) goes through here and reads the
 * record again inside it, so none acts on a read that another request has since replaced. The gate takes no
 * lock: it never creates, replaces or deletes the record, it only overwrites the seen digits in place.
 * Waits at most $paths['lockWait'] seconds (default PMSS_PANEL_SESSION_LOCK_WAIT), then refuses without running $work;
 * every refusal is logged with its reason. Not re-entrant: $work must not call another locked helper.
 */
function pmssPanelSessionLocked(array $paths, callable $work, &$result = null): bool
{
    $dir = (string) ($paths['dir'] ?? '');
    $path = (string) ($paths['lock'] ?? '');
    if ($dir === '' || $path === '' || is_link($path) || (file_exists($path) && !is_file($path))) {
        pmssPanelSessionLog($paths, 'lock status=fail reason=path');
        return false;
    }
    if (!is_dir($dir) && !@mkdir($dir, 0751, true)) {
        pmssPanelSessionLog($paths, 'lock status=fail reason=directory');
        return false;
    }

    // Created private from the start; the chmod covers a lock file an older run left with a wider mode.
    $umask = umask(0077);
    $lock = @fopen($path, 'c');
    umask($umask);
    if (!is_resource($lock)) {
        pmssPanelSessionLog($paths, 'lock status=fail reason=open');
        return false;
    }
    @chmod($path, 0600);
    try {
        $deadline = microtime(true) + (float) ($paths['lockWait'] ?? PMSS_PANEL_SESSION_LOCK_WAIT);
        while (!@flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                pmssPanelSessionLog($paths, 'lock status=fail reason=timeout');
                return false;
            }
            usleep(10000);
        }
        $result = $work();
        return true;
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function pmssPanelSessionLog(array $paths, string $message): void
{
    $path = (string) ($paths['log'] ?? '');
    if ($path !== '' && strpbrk($message, "\r\n\0") === false) {
        @error_log(date('c').' pmss panelSession '.$message."\n", 3, $path);
    }
}

function pmssPanelSessionCsrfEnsure(array $paths, ?int $now = null): string
{
    $now = $now ?? time();
    $csrf = pmssPanelSessionHexOrEmpty(pmssPanelSessionRead($paths)['csrf'] ?? '');
    if ($csrf !== '') return $csrf;

    // Add the token to the record as it is now, under the lock: a login or sign-out that landed meanwhile is kept.
    // An empty result means the lock was not free in time; nothing was written.
    pmssPanelSessionLocked($paths, function () use ($paths, $now, &$csrf): void {
        $session = pmssPanelSessionRead($paths);
        $csrf = pmssPanelSessionHexOrEmpty($session['csrf'] ?? '');
        if ($csrf !== '') return;

        $session['csrf'] = $csrf = pmssPanelSessionToken();
        // Preparing a form is not activity by the signed-in owner.
        if (empty($session['id'])) $session['created'] = $session['seen'] = $now;
        pmssPanelSessionWrite($paths, $session);
    });
    return $csrf;
}

function pmssPanelSessionCsrfValid(array $session, string $token): bool { $csrf = pmssPanelSessionHexOrEmpty($session['csrf'] ?? ''); return $csrf !== '' && hash_equals($csrf, $token); }

function pmssPanelSessionFailedIncrement(array $paths, ?int $now = null): int
{
    $now = $now ?? time();
    // Count on the record as it is now, under the lock; when the lock is not free in time the count stays as read.
    $failed = pmssPanelSessionIntOrZero(pmssPanelSessionRead($paths)['failed'] ?? 0);
    pmssPanelSessionLocked($paths, function () use ($paths, $now, &$failed): void {
        $session = pmssPanelSessionRead($paths);
        if (pmssPanelSessionHexOrEmpty($session['csrf'] ?? '') === '') {
            $session['csrf'] = pmssPanelSessionToken();
        }
        if (empty($session['id'])) {
            $session['created'] = pmssPanelSessionIntOrZero($session['created'] ?? $now) ?: $now;
            $session['seen'] = $now;
        }
        $session['failed'] = min(1000000, pmssPanelSessionIntOrZero($session['failed'] ?? 0) + 1);
        pmssPanelSessionWrite($paths, $session);
        $failed = (int) $session['failed'];
    });

    return $failed;
}

/**
 * True when the stored session is live for this cookie id: same id match and the same absolute
 * and idle lifetimes as the Lua gate's session_valid().
 */
function pmssPanelSessionCookieValid(array $session, string $cookieId, int $now): bool
{
    $id = pmssPanelSessionHexOrEmpty($session['id'] ?? '');
    $created = pmssPanelSessionIntOrZero($session['created'] ?? 0);
    $seen = pmssPanelSessionIntOrZero($session['seen'] ?? 0);
    if ($id === '' || $created === 0 || $seen === 0 || !hash_equals($id, $cookieId)) {
        return false;
    }

    return $now >= $created && $now >= $seen
        && $now - $created <= PMSS_PANEL_SESSION_ABSOLUTE_LIFETIME
        && $now - $seen <= PMSS_PANEL_SESSION_IDLE_TIMEOUT;
}
