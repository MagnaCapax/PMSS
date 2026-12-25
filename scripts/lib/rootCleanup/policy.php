<?php
/** Root cleanup path policy; every deletion retains its existing guard.
 * @license GPL-3.0-only
 */

/**
 * Absolute prefixes a deletable FILE must realpath-resolve under (the file-unlink gate).
 * NOTE: /var/tmp is deliberately NOT here — dist-upgrade scratch is handled by its own
 * dedicated prefix predicate (pmssSafeRootCleanupIsDistUpgradeTmp) + rm -rf, never this
 * per-file gate, so the gate cannot over-allow arbitrary /var/tmp files.
 */
function pmssSafeRootCleanupAllowedPrefixes(): array
{
    return [
        '/var/cache/apt/archives/',
        '/var/lib/apt/lists/partial/',
        '/var/log/',
    ];
}

/** Absolute prefixes that are NEVER touched (defense in depth; wins over allow). */
function pmssSafeRootCleanupDenyPrefixes(): array
{
    return [
        '/home/', '/var/www/', '/etc/', '/root/', '/boot/',
        '/dev/', '/proc/', '/sys/', '/var/lib/mysql/', '/var/spool/',
    ];
}

/** Live log basenames that must NEVER be deleted — only their ROTATED siblings. */
function pmssSafeRootCleanupLiveLogBasenames(): array
{
    return [
        'syslog', 'kern.log', 'messages', 'auth.log', 'daemon.log', 'user.log',
        'debug', 'mail.log', 'cron.log', 'dpkg.log', 'faillog', 'lastlog',
        'wtmp', 'btmp', 'alternatives.log', 'bootstrap.log',
    ];
}

/**
 * Basename prefixes of security logs (ADR 0357, ADR 0390): login records, the account
 * lifecycle audit and the kernel log (exploit and crash traces, a few KB a day). They are
 * kept longer than other logs on purpose, so cleanup treats them as the LAST class to
 * remove. A prefix match errs toward the last tier.
 */
function pmssSafeRootCleanupSecurityLogPrefixes(): array
{
    return ['auth.log', 'kern.log', 'wtmp', 'btmp', 'lastlog', 'faillog', 'users.log', 'users.jsonl'];
}

/** Is this path a (rotated or live) security log, judged by its basename prefix? */
function pmssSafeRootCleanupIsSecurityLog(string $path): bool
{
    $base = basename($path);
    foreach (pmssSafeRootCleanupSecurityLogPrefixes() as $prefix) {
        if (strncmp($base, $prefix, strlen($prefix)) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * Root use percent at or above which security logs may be removed (as a last resort,
 * after every other class): never below 90, whatever --min-pct says, so a low
 * --min-pct cannot turn the last tier into the first.
 */
function pmssSafeRootCleanupSecurityLogFloorPct(int $minPct): int
{
    return max($minPct, 90);
}

/** A rotated/regenerable log? *.gz, *.N, *.N.gz, *.old — never a live basename. */
function pmssSafeRootCleanupIsRotatedLog(string $path): bool
{
    $base = basename($path);
    return !in_array($base, pmssSafeRootCleanupLiveLogBasenames(), true)
        && (bool) preg_match('/(?:\.\d+)(?:\.gz)?$|\.gz$|\.old$/', $base);
}

/**
 * THE safety boundary (PURE — no filesystem access, unit-tested directly).
 * Input MUST be an absolute, already-resolved path. deny-prefix → allow-prefix →
 * for /var/log require ROTATED (or the atop_* dated-log class). deny wins over allow.
 */
function pmssSafeRootCleanupPathIsWhitelisted(string $real): bool
{
    if ($real === '' || $real[0] !== '/' || strpos($real, "\0") !== false) {
        return false;
    }
    foreach (pmssSafeRootCleanupDenyPrefixes() as $deny) {
        if (strncmp($real, $deny, strlen($deny)) === 0) {
            return false;
        }
    }
    foreach (pmssSafeRootCleanupAllowedPrefixes() as $allow) {
        if (strncmp($real, $allow, strlen($allow)) !== 0) {
            continue;
        }
        // Logs under /var/log must be ROTATED (never a live log), EXCEPT atop_* which is
        // a distinct dated-log class. Non-log allow prefixes need no log-name check.
        return strncmp($real, '/var/log/', 9) !== 0
            || strncmp($real, '/var/log/atop/atop_', 19) === 0
            || pmssSafeRootCleanupIsRotatedLog($real);
    }
    return false;
}

/**
 * May this exact path be unlinked as regenerable cruft? realpath (must exist + be a
 * regular file) → the pure whitelist predicate. This is the gate every unlink passes.
 */
function pmssSafeRootCleanupIsDeletableFile(string $path): bool
{
    // Reject malformed selectors before filesystem calls can interpret their bytes.
    if ($path === '' || strpos($path, "\0") !== false) return false;
    $real = @realpath($path);
    // Only intact native path evidence may reach the regular-file and whitelist gates.
    return is_string($real) && $real !== '' && strpos($real, "\0") === false
        && is_file($real) === true && pmssSafeRootCleanupPathIsWhitelisted($real);
}

/** A /var/tmp/mkinitramfs_* scratch dir/file (dist-upgrade leftover)? */
function pmssSafeRootCleanupIsDistUpgradeTmp(string $path): bool
{
    // Scratch removal needs the same raw-byte gate as per-file cleanup.
    if ($path === '' || strpos($path, "\0") !== false) return false;
    $real = @realpath($path);
    return is_string($real) && strpos($real, "\0") === false
        && strncmp($real, '/var/tmp/mkinitramfs_', 21) === 0;
}
