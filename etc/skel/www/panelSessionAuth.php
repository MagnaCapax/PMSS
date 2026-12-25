<?php
/**
 * Customer-side htpasswd-backed panel session authentication.
 *
 * @license GPL-3.0-only
 */

require_once __DIR__.'/panelSessionStore.php';

function pmssPanelSessionHtpasswdHashRead(array $paths, string $username): ?string
{
    $path = (string) ($paths['htpasswd'] ?? '');
    if ($path === '' || $username === '' || !is_file($path) || is_link($path)) {
        return null;
    }

    foreach (@file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $parts = explode(':', (string) $line, 2);
        if (count($parts) === 2 && $parts[0] === $username) {
            return $parts[1];
        }
    }

    return null;
}

/** Compute legacy Apache MD5-crypt for verification only; writers keep bcrypt. */
function pmssPanelSessionApr1Hash(string $password, string $salt): string
{
    $length = strlen($password);
    $context = $password.'$apr1$'.$salt;
    $digest = md5($password.$salt.$password, true);
    for ($remaining = $length; $remaining > 0; $remaining -= 16) {
        $context .= substr($digest, 0, min(16, $remaining));
    }
    // MD5-crypt mixes the password length bits, using NUL for each set bit.
    for ($bits = $length; $bits > 0; $bits >>= 1) {
        $context .= ($bits & 1) ? "\0" : $password[0];
    }
    $digest = md5($context, true);
    // Apache MD5-crypt always performs 1,000 mixing rounds.
    for ($round = 0; $round < 1000; $round++) {
        $context = ($round & 1) ? $password : $digest;
        if ($round % 3 !== 0) {
            $context .= $salt;
        }
        if ($round % 7 !== 0) {
            $context .= $password;
        }
        $context .= ($round & 1) ? $digest : $password;
        $digest = md5($context, true);
    }

    // The digest uses crypt's alphabet and byte permutation, not MIME base64.
    $alphabet = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    $encoded = '';
    foreach ([[0, 6, 12], [1, 7, 13], [2, 8, 14], [3, 9, 15], [4, 10, 5]] as $group) {
        $value = (ord($digest[$group[0]]) << 16) | (ord($digest[$group[1]]) << 8) | ord($digest[$group[2]]);
        for ($count = 0; $count < 4; $count++) {
            $encoded .= $alphabet[$value & 63];
            $value >>= 6;
        }
    }
    $encoded .= $alphabet[ord($digest[11]) & 63].$alphabet[ord($digest[11]) >> 6];
    return '$apr1$'.$salt.'$'.$encoded;
}

/** Report unusable stored formats for diagnostics only; comparison still decides access. */
function pmssPanelSessionPasswordMatchesHash(string $password, string $hash, ?bool &$unsupportedHash = null): bool
{
    $unsupportedHash = false;
    if ($hash === '' || strpbrk($hash, "\r\n\0") !== false) {
        return false;
    }

    // PHP crypt() does not implement Apache's apr1 dialect.
    if (strpos($hash, '$apr1$') === 0) {
        if (preg_match('~^\$apr1\$([./0-9A-Za-z]{1,8})\$[./0-9A-Za-z]{22}$~D', $hash, $matches) !== 1) {
            $unsupportedHash = true;
            return false;
        }
        if (strpos($password, "\0") !== false) {
            return false;
        }
        $computed = pmssPanelSessionApr1Hash($password, $matches[1]);
    } else {
        $computed = crypt($password, $hash);
        // PHP 8 returns "*0"/"*1" for a format it cannot compute; PHP 7 falls back to 13-character DES instead.
        // A checkable stored hash always yields a result of its own length, so both cases flag here.
        $unsupportedHash = !is_string($computed) || strpos($computed, '*') === 0 || strlen($computed) !== strlen($hash);
    }
    return is_string($computed) && hash_equals($hash, $computed);
}

function pmssPanelSessionPasswordValid(array $paths, string $username, string $password, ?bool &$unsupportedHash = null): bool
{
    $unsupportedHash = false;
    $hash = pmssPanelSessionHtpasswdHashRead($paths, $username);
    return $hash !== null && pmssPanelSessionPasswordMatchesHash($password, $hash, $unsupportedHash);
}

function pmssPanelSessionReturnUrl(string $username, $value): string
{
    $default = '/user-'.$username.'/';
    $value = is_scalar($value) ? (string) $value : '';
    if ($value === '' || strpbrk($value, "\r\n\0\\") !== false || strpos($value, '//') === 0) {
        return $default;
    }
    if ($value === '/user-'.$username) {
        return $default;
    }

    return strpos($value, $default) === 0 ? $value : $default;
}

function pmssPanelSessionCookieHeader(string $username, string $sessionId, int $now): string
{
    return PMSS_PANEL_SESSION_COOKIE.'='.$sessionId
        .'; Max-Age='.PMSS_PANEL_SESSION_ABSOLUTE_LIFETIME
        .'; Expires='.gmdate('D, d M Y H:i:s \G\M\T', $now + PMSS_PANEL_SESSION_ABSOLUTE_LIFETIME)
        .'; Path=/user-'.$username.'/; Secure; HttpOnly; SameSite=Lax';
}

function pmssPanelSessionCookieDeleteHeader(string $username): string
{
    return PMSS_PANEL_SESSION_COOKIE.'=deleted; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT'
        .'; Path=/user-'.$username.'/; Secure; HttpOnly; SameSite=Lax';
}

function pmssPanelSessionLoginAttempt(array $request, array $paths, string $username, ?int $now = null): array
{
    $now = $now ?? time();
    $session = pmssPanelSessionRead($paths);
    $returnUrl = pmssPanelSessionReturnUrl($username, $request['return'] ?? '');
    $csrf = isset($request['csrf']) ? (string) $request['csrf'] : '';
    $password = isset($request['password']) ? (string) $request['password'] : '';

    if (!pmssPanelSessionCsrfValid($session, $csrf)) {
        $failed = pmssPanelSessionFailedIncrement($paths, $now);
        pmssPanelSessionLog($paths, 'login status=fail reason=csrf failed='.$failed);
        return ['ok' => false, 'status' => 403, 'headers' => [], 'message' => 'Invalid request token', 'failed' => $failed];
    }
    if (!pmssPanelSessionPasswordValid($paths, $username, $password, $unsupportedHash)) {
        $failed = pmssPanelSessionFailedIncrement($paths, $now);
        pmssPanelSessionLog($paths, 'login status=fail reason=password failed='.$failed
            .($unsupportedHash ? ' reason=unsupported-hash' : ''));
        return ['ok' => false, 'status' => 401, 'headers' => [], 'message' => 'Invalid password', 'failed' => $failed];
    }

    $sessionId = pmssPanelSessionToken();
    $newSession = [
        'id' => $sessionId,
        'csrf' => pmssPanelSessionToken(),
        'created' => $now,
        'seen' => $now,
        'failed' => 0,
    ];
    // Publish under the record lock: one active session per account, and the id it replaces is the one on disk now.
    $oldSessionId = '';
    $written = false;
    $locked = pmssPanelSessionLocked($paths, function () use ($paths, $newSession, &$oldSessionId, &$written): void {
        $oldSessionId = (string) (pmssPanelSessionRead($paths)['id'] ?? '');
        $written = pmssPanelSessionWrite($paths, $newSession);
    });
    if (!$locked) {
        pmssPanelSessionLog($paths, 'login status=fail reason=lock');
        return ['ok' => false, 'status' => 503, 'headers' => [], 'message' => 'Panel login is busy, try again', 'failed' => 0];
    }
    if (!$written) {
        pmssPanelSessionLog($paths, 'login status=fail reason=session-write');
        return ['ok' => false, 'status' => 500, 'headers' => [], 'message' => 'Unable to create session', 'failed' => 0];
    }

    pmssPanelSessionLog($paths, 'login status=ok auth=cookie');
    return [
        'ok' => true,
        'status' => 302,
        'sessionId' => $sessionId,
        'oldSessionId' => $oldSessionId,
        'headers' => [
            'Set-Cookie' => pmssPanelSessionCookieHeader($username, $sessionId, $now),
            'Location' => $returnUrl,
        ],
        'message' => '',
        'failed' => 0,
    ];
}

/**
 * Decide a logout request. The login page is public, so its CSRF token is no proof of a session:
 * only a live session cookie makes the request the owner's. Without one nothing changes (and no
 * cookie is cleared, so a cross-site request cannot end the owner's browser session); a GET only
 * shows the sign-out form; a POST also needs the session's CSRF token.
 *
 * @return array{status:int,headers:array,done:bool,csrf:string}
 */
function pmssPanelSessionLogoutAttempt(string $method, array $cookies, array $request, array $paths, string $username, int $now): array
{
    $login = '/user-'.$username.'/panelSessionLogin.php';
    $session = pmssPanelSessionRead($paths);
    $cookie = isset($cookies[PMSS_PANEL_SESSION_COOKIE]) && is_string($cookies[PMSS_PANEL_SESSION_COOKIE]) ? $cookies[PMSS_PANEL_SESSION_COOKIE] : '';
    if (!pmssPanelSessionCookieValid($session, $cookie, $now)) {
        return ['status' => 302, 'headers' => ['Location' => $login], 'done' => false, 'csrf' => ''];
    }
    if ($method !== 'POST') {
        return ['status' => 200, 'headers' => [], 'done' => false, 'csrf' => pmssPanelSessionHexOrEmpty($session['csrf'] ?? '')];
    }
    $csrf = isset($request['csrf']) && is_string($request['csrf']) ? $request['csrf'] : '';
    if (!pmssPanelSessionCsrfValid($session, $csrf)) {
        pmssPanelSessionLog($paths, 'logout status=fail reason=csrf');
        return ['status' => 403, 'headers' => [], 'done' => false, 'csrf' => ''];
    }

    // Delete under the record lock and check the cookie and token against the record as it is now: a login that
    // replaced the session meanwhile makes this cookie stale, and then nothing is deleted or cleared.
    $deleted = false;
    $locked = pmssPanelSessionLocked($paths, function () use ($paths, $cookie, $csrf, $now, &$deleted): void {
        $fresh = pmssPanelSessionRead($paths);
        if (!pmssPanelSessionCookieValid($fresh, $cookie, $now) || !pmssPanelSessionCsrfValid($fresh, $csrf)) return;
        pmssPanelSessionDelete($paths);
        $deleted = true;
    });
    if (!$locked) {
        pmssPanelSessionLog($paths, 'logout status=fail reason=lock');
        return ['status' => 503, 'headers' => [], 'done' => false, 'csrf' => ''];
    }
    if (!$deleted) {
        return ['status' => 302, 'headers' => ['Location' => $login], 'done' => false, 'csrf' => ''];
    }
    pmssPanelSessionLog($paths, 'logout status=ok');
    return ['status' => 302, 'headers' => ['Set-Cookie' => pmssPanelSessionCookieDeleteHeader($username), 'Location' => $login],
        'done' => true, 'csrf' => ''];
}
