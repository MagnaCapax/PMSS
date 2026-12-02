<?php
/**
 * Refuse lifecycle signals and account deletes for any name that is not a customer account (ADR 0358).
 *
 * killall, pkill, userdel and usermod take any passwd name. A name that resolves to uid 0 or to a
 * system uid makes `killall -9 -u` signal every process of that uid, root daemons and the calling
 * script included, so each lifecycle caller asks this guard before its first usermod, signal or userdel.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

/**
 * Name why a lifecycle step may not signal or delete the processes behind a name, or '' when it may.
 *
 * The decision uses pmssUserAccountLookup(), the passwd lookup killall and userdel resolve a name
 * through, so the uid judged is the uid signalled. A customer account has a uid at or above
 * PMSS_ACCOUNT_UID_FLOOR, its passwd home at /home/<name>, and a uid that belongs to this name alone:
 * killall -u signals every process of the uid, so a second passwd entry sharing it would take its owner's
 * processes too. Root, every other uid-0 alias, system uids and service accounts homed elsewhere fail one
 * of the three, and PM's own service accounts under /home (the tenant listing's filter list) are refused by name. $allowMissing admits a name with no passwd entry: failed-provision cleanup meets an
 * account that useradd never finished, and a signal for a name that resolves to nothing reaches no
 * process. A name system lookup does not answer for is read from the local passwd file too, because an
 * unanswered lookup is not proof of absence.
 *
 * @return string '' (allowed), or 'no_account', 'service_account', 'uid_out_of_range', 'home_mismatch' or 'uid_not_exclusive'
 */
function pmssUserLifecycleSignalRefusal(string $username, bool $allowMissing = false): string
{
    if ($username === '') {
        return 'no_account';
    }
    $account = pmssUserAccountLookup($username) ?? pmssPasswdEntryLookup($username);
    if ($account === null) {
        return $allowMissing ? '' : 'no_account';
    }
    // PM's own non-tenant accounts live under /home too; the tenant listing already skips them by name.
    if (in_array($username, userFilesystem::homeFilterList(), true)) {
        return 'service_account';
    }
    // posix_getpwnam() returns an int; the passwd-file fallback is cast. Anything else fails the floor.
    $raw = $account['uid'] ?? null;
    $uid = is_int($raw) ? $raw : (is_string($raw) && ctype_digit($raw) ? (int) $raw : -1);
    if ($uid < PMSS_ACCOUNT_UID_FLOOR) {
        return 'uid_out_of_range';
    }
    if (rtrim((string) ($account['dir'] ?? ''), '/') !== '/home/'.$username) {
        return 'home_mismatch';
    }
    // The first passwd entry of the uid names its owner; a missing function or an unanswered lookup refuses.
    $owner = function_exists('posix_getpwuid') ? @posix_getpwuid($uid) : false;
    return is_array($owner) && ($owner['name'] ?? null) === $username ? '' : 'uid_not_exclusive';
}

/**
 * Exit non-zero, with an audit log line and a stderr message, unless the name may be signalled or deleted.
 *
 * Scripts call it once the name is validated and before the first usermod, signal or userdel.
 * $allowMissing is for a run that proved the name has no passwd entry and signals by that proven uid.
 */
function pmssUserLifecycleRequireSignalSafe(string $action, string $username, bool $allowMissing = false): void
{
    $reason = pmssUserLifecycleSignalRefusal($username, $allowMissing);
    if ($reason === '') {
        return;
    }
    $message = "Refusing to {$action} {$username}: not a customer account ({$reason})";
    pmssUserLifecycleContextLogStatusMessage($action, 'signal_guard', $username, 'ERR', $message, array('reason' => $reason));
    exit(pmssCliReturnWithStderr($message."\n"));
}
