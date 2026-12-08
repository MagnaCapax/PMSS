<?php
/**
 * Account integrity: bounded readers and line parsers for the per-account service logs and auth.log.
 *
 * Every read is capped (tail bytes per file) and nothing here writes. Timestamps of the PMSS logs are written with
 * PHP date() in the PHP default timezone, so they are parsed with strtotime() in that same timezone.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

const PMSS_ACCOUNT_INTEGRITY_WINDOW_SECONDS = 86400;
const PMSS_ACCOUNT_INTEGRITY_USER_LOG_TAIL_BYTES = 262144;
const PMSS_ACCOUNT_INTEGRITY_SHARED_LOG_TAIL_BYTES = 524288;
const PMSS_ACCOUNT_INTEGRITY_AUTH_LOG_TAIL_BYTES = 4194304;
const PMSS_ACCOUNT_INTEGRITY_STAMP_PATTERN = '(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})';

/**
 * Read at most $maxBytes from the end of a regular file (never a symlink); a cut leading partial line is dropped.
 *
 * @return array{text:string,truncated:bool,mtime:int}|null null when the file is absent, a link or unreadable
 */
function pmssAccountIntegrityTailRead(string $path, int $maxBytes): ?array
{
    // Refuse invalid caps before offset arithmetic and invalid paths before filesystem calls.
    if ($maxBytes <= 0 || $path === '' || strpos($path, "\0") !== false) return null;
    if (is_link($path) || !is_file($path) || !($handle = @fopen($path, 'rb'))) return null;
    try {
        $stat = fstat($handle);
        // Malformed sizes cannot establish a tail offset; preserve the native false fallback.
        if ($stat !== false && (!is_array($stat) || !is_int($stat['size'] ?? null) || $stat['size'] < 0)) return null;
        $size = $stat === false ? 0 : $stat['size'];
        $offset = max(0, $size - $maxBytes);
        $text = ($offset === 0 || fseek($handle, $offset) === 0) ? stream_get_contents($handle, $maxBytes) : false;
    } finally {
        // Metadata, seek and read faults still release the acquired log stream.
        fclose($handle);
    }
    if (!is_string($text)) return null;
    if ($offset > 0) {
        $newline = strpos($text, "\n");
        $text = $newline === false ? '' : substr($text, $newline + 1);
    }
    $mtime = @filemtime($path);
    // Only native timestamps establish freshness; preserve the failed-lookup zero fallback.
    if ($mtime !== false && !is_int($mtime)) return null;
    return ['text' => $text, 'truncated' => $offset > 0, 'mtime' => $mtime === false ? 0 : $mtime];
}

/** Epoch of a "Y-m-d H:i:s" stamp in the PHP default timezone, or null. */
function pmssAccountIntegrityStamp(string $stamp): ?int
{
    $ts = strtotime($stamp);
    return $ts === false ? null : $ts;
}

/** Epoch of the first "[Y-m-d H:i:s]" line of a text chunk, or null when no line carries a stamp. */
function pmssAccountIntegrityFirstStamp(string $text): ?int
{
    return preg_match('/^\['.PMSS_ACCOUNT_INTEGRITY_STAMP_PATTERN.'\]/m', $text, $m) === 1 ? pmssAccountIntegrityStamp($m[1]) : null;
}

/**
 * Count one account's repeated start failures inside the window from its per-user log text.
 *
 * @return array{restart_failed:int,rtorrent_missing:int}
 */
function pmssAccountIntegrityUserLogCounts(string $account, string $text, int $cutoff): array
{
    $counts = ['restart_failed' => 0, 'rtorrent_missing' => 0];
    $stillDown = '/ restart_attempted_still_down user='.preg_quote($account, '/').'(?: |$)/';
    foreach (explode("\n", $text) as $line) {
        if (strpos($line, 'restart_attempted_still_down') !== false) $key = preg_match($stillDown, $line) === 1 ? 'restart_failed' : null;
        elseif (strpos($line, 'checkRtorrent: rTorrent still missing after start attempt') !== false) $key = 'rtorrent_missing';
        else continue;
        if ($key === null || preg_match('/^\['.PMSS_ACCOUNT_INTEGRITY_STAMP_PATTERN.'\] /', $line, $m) !== 1) continue;
        $ts = pmssAccountIntegrityStamp($m[1]);
        if ($ts !== null && $ts >= $cutoff) $counts[$key]++;
    }
    return $counts;
}

/**
 * Count unresolved-uid launches and unsafe-home skips per account in a shared service log.
 * A stamped line must be inside the window; an unstamped line counts only when the whole log was written inside it.
 *
 * @return array<string,array{uid_unresolved:int,home_unsafe:int}> account => counts, names unfiltered
 */
function pmssAccountIntegritySharedLogCounts(string $text, int $cutoff, bool $fresh): array
{
    $accounts = [];
    $pattern = '/^(?:\['.PMSS_ACCOUNT_INTEGRITY_STAMP_PATTERN.'\] )?(?:Unable to resolve uid for user service launch: (\S+)\s*$|Skipping (\S+): home directory missing or unsafe)/';
    foreach (explode("\n", $text) as $line) {
        if (strpos($line, 'Unable to resolve uid for user service launch: ') === false && strpos($line, ': home directory missing or unsafe') === false) continue;
        if (preg_match($pattern, $line, $m) !== 1) continue;
        $ts = $m[1] === '' ? null : pmssAccountIntegrityStamp($m[1]);
        if ($ts === null ? !$fresh : $ts < $cutoff) continue;
        $isUid = isset($m[2]) && $m[2] !== '';
        $name = $isUid ? $m[2] : (string) ($m[3] ?? '');
        if (!isset($accounts[$name])) $accounts[$name] = ['uid_unresolved' => 0, 'home_unsafe' => 0];
        $accounts[$name][$isUid ? 'uid_unresolved' : 'home_unsafe']++;
    }
    return $accounts;
}

/**
 * Count "FAILED SU (to <target>)" lines inside the window by target, from ISO-8601 or classic syslog stamps.
 * The classic stamp has no year: the current year is assumed, and the previous one when that lands over a day ahead.
 *
 * @return array<string,int> target => count, names unfiltered
 */
function pmssAccountIntegrityAuthFailures(string $text, int $cutoff, int $now): array
{
    $targets = [];
    $pattern = '/^(\d{4}-\d{2}-\d{2}T\S+|[A-Z][a-z]{2} +\d{1,2} \d{2}:\d{2}:\d{2}) \S+ su(?:\[\d+\])?: FAILED SU \(to ([^)]+)\)/';
    foreach (explode("\n", $text) as $line) {
        if (strpos($line, 'FAILED SU (to ') === false || preg_match($pattern, $line, $m) !== 1) continue;
        $ts = pmssAccountIntegrityAuthStamp($m[1], $now);
        if ($ts === null || $ts < $cutoff || $ts > $now + 86400) continue;
        $targets[$m[2]] = ($targets[$m[2]] ?? 0) + 1;
    }
    return $targets;
}

/** Epoch of an auth.log stamp: ISO-8601 with offset, or the classic syslog form. */
function pmssAccountIntegrityAuthStamp(string $stamp, int $now): ?int
{
    if ($stamp === '') return null;
    if (!ctype_digit($stamp[0])) return pmssAccountIntegrityClassicStamp($stamp, $now);
    return pmssAccountIntegrityStamp($stamp);
}

/** Epoch of the first auth.log line of a chunk, or null when it carries no stamp. */
function pmssAccountIntegrityAuthFirstStamp(string $text, int $now): ?int
{
    return preg_match('/^(\d{4}-\d{2}-\d{2}T\S+|[A-Z][a-z]{2} +\d{1,2} \d{2}:\d{2}:\d{2}) /', $text, $m) === 1 ? pmssAccountIntegrityAuthStamp($m[1], $now) : null;
}

/** Epoch of a syslog "Mon d H:i:s" stamp, assuming the current year of $now, or the previous one when over a day ahead. */
function pmssAccountIntegrityClassicStamp(string $stamp, int $now): ?int
{
    $stamp = preg_replace('/\s+/', ' ', $stamp);
    $ts = strtotime($stamp.' '.date('Y', $now));
    if ($ts !== false && $ts > $now + 86400) $ts = strtotime($stamp.' '.((int) date('Y', $now) - 1));
    return $ts === false ? null : $ts;
}
