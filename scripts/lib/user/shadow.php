<?php
/**
 * Shadow password helpers.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../runtime.php';

/**
 * Read the active shadow hash for a managed user.
 *
 * Returns an empty string when the entry is missing, locked, or unreadable.
 */
function pmssUserShadowPasswordHashRead(string $username, string $shadowPath = '/etc/shadow'): string
{
    $username = trim($username);
    if (($parts = pmssColonRecordFieldsLookup($shadowPath, $username, 2)) === null) {
        return '';
    }

    $passwordHash = trim((string) $parts[1]);
    if (
        $passwordHash === ''
        || $passwordHash === '*'
        || $passwordHash === '!'
        || strpos($passwordHash, '!') === 0
        || strpos($passwordHash, ':') !== false
        || preg_match('/[\r\n\0]/', $passwordHash) === 1
    ) {
        return '';
    }

    return $passwordHash;
}

/**
 * Tell whether an account's login is locked and its expiry date has passed: the pair suspend.php writes.
 *
 * Only the lock prefix of the hash field and the expiry day are read. The hash itself is never returned or logged.
 * A missing, unreadable or malformed record answers false, so such an account is treated as active as before.
 * Lock and expiry are both required: unsuspend.php unlocks first and addUser sets 2100-01-01, so no account that
 * should run holds both, while `su` into an expired account is refused whatever the lock says.
 */
function pmssUserShadowLockedAndExpired(string $username, string $shadowPath = '/etc/shadow', ?int $now = null): bool
{
    // Fields: name, hash, last change, min, max, warn, inactive, expire (days since 1970-01-01, empty = never).
    if (($parts = pmssColonRecordFieldsLookup($shadowPath, trim($username), 8)) === null) {
        return false;
    }
    $expire = (string) $parts[7];
    if (strpos((string) $parts[1], '!') !== 0 || preg_match('/\A[0-9]{1,7}\z/', $expire) !== 1) {
        return false;
    }

    return (int) floor(($now ?? time()) / 86400) > (int) $expire;
}
