<?php
/**
 * Oversized per-user lighttpd access log helpers.
 *
 * @license GPL-3.0-only
 */

require_once __DIR__.'/userFileWrite.php';

if (!defined('PMSS_LIGHTTPD_ACCESS_LOG_THRESHOLD_BYTES')) {
    define('PMSS_LIGHTTPD_ACCESS_LOG_THRESHOLD_BYTES', 100 * 1024 * 1024);
}

if (!defined('PMSS_LIGHTTPD_ACCESS_LOG_MAX_AGE_SECONDS')) {
    // Privacy retention cap (ADR 0337): the log holds visitor addresses and request paths.
    define('PMSS_LIGHTTPD_ACCESS_LOG_MAX_AGE_SECONDS', 30 * 86400);
}

/**
 * True when the oldest entry of a locked access log is older than the retention cap.
 *
 * The first line is the oldest entry (the log is append-only), so its own timestamp bounds retention even while
 * the log is still being written; a first line without the default `[dd/Mon/yyyy:HH:MM:SS +zzzz]` stamp falls
 * back to the file mtime, as do corrupt lines and timestamps requiring date normalization.
 * An empty log or a disabled cap is never stale.
 *
 * @param resource $handle Locked handle positioned anywhere; it is rewound to the start.
 * @param array<string, int> $handleStat fstat() of the same handle.
 */
function pmssLighttpdAccessLogIsStale($handle, array $handleStat, ?int $maxAgeSeconds, ?int $now = null): bool
{
    // Unknown or malformed size metadata cannot prove there is a log to expire.
    if ($maxAgeSeconds === null || $maxAgeSeconds <= 0
        || !is_int($handleStat['size'] ?? null) || $handleStat['size'] <= 0) return false;
    $line = @fseek($handle, 0) === 0 ? @fgets($handle, 4096) : false;
    // Failed acquisition cannot prove the first line lacks a stamp; preserve the log for a later retry.
    if (!is_string($line) || $line === '') return false;
    $stamp = strpos($line, "\0") === false
        && preg_match('~\[(\d{2}/[A-Za-z]{3}/\d{4}:\d{2}:\d{2}:\d{2} [+-]\d{4})\]~', $line, $match) === 1
        ? \DateTime::createFromFormat('d/M/Y:H:i:s O', $match[1]) : false;
    if ($stamp !== false) {
        // PHP normalizes impossible dates/times; they must not authorize truncation.
        $errors = \DateTime::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) $stamp = false;
    }
    // Missing fallback evidence must not become the epoch and authorize truncation.
    if ($stamp === false && !is_int($handleStat['mtime'] ?? null)) return false;
    $oldest = $stamp !== false ? $stamp->getTimestamp() : $handleStat['mtime'];
    return $oldest < ($now ?? time()) - $maxAgeSeconds;
}

/**
 * Truncate a regular lighttpd access log in place once it exceeds the size limit or its oldest entry exceeds the age cap.
 *
 * @return array<string, int|string>
 */
function pmssLighttpdAccessLogTrimFile(string $path, int $thresholdBytes, ?int $maxAgeSeconds = PMSS_LIGHTTPD_ACCESS_LOG_MAX_AGE_SECONDS, ?int $now = null): array
{
    if ($thresholdBytes < 0 || !pmssUserFilePathIsSafe($path) || !pmssRegularFilePathIsReadable($path)) {
        return ['status' => 'skip', 'reason' => 'unsafe_target'];
    }

    $pathStat = @lstat($path);
    // Only native file-type metadata may authorize opening a destructive target.
    if (!is_array($pathStat) || !is_int($pathStat['mode'] ?? null)
        || ($pathStat['mode'] & 0170000) !== 0100000) {
        return ['status' => 'skip', 'reason' => 'not_regular_file'];
    }

    // Open an existing log only (no creating mode); the handle must be the inode checked above.
    $handle = @fopen($path, 'r+');
    if (!is_resource($handle)) return ['status' => 'error', 'reason' => 'open_failed'];
    $result = null;
    $sizeBefore = null;
    $aged = false;
    try {
        // Each mutation requires native success evidence from the preceding operation.
        if (@flock($handle, LOCK_EX | LOCK_NB) !== true) {
            $result = ['status' => 'skip', 'reason' => 'lock_busy'];
        } else {
            $handleStat = null;
            // A matched inode still needs native size evidence before either destructive policy.
            if (!pmssLockFileHandleMatchesPath($handle, $path, $pathStat, $handleStat)
                || !is_int($handleStat['size'] ?? null) || $handleStat['size'] < 0) {
                $result = ['status' => 'skip', 'reason' => 'path_changed'];
            } elseif (($handleStat['nlink'] ?? null) !== 1) {
                $result = ['status' => 'skip', 'reason' => 'multiple_links'];
            } elseif (($sizeBefore = $handleStat['size']) <= $thresholdBytes
                && !($aged = pmssLighttpdAccessLogIsStale($handle, $handleStat, $maxAgeSeconds, $now))) {
                $result = ['status' => 'skip', 'reason' => 'below_threshold', 'sizeBefore' => $sizeBefore];
            } elseif (@ftruncate($handle, 0) !== true) {
                $result = ['status' => 'error', 'reason' => 'truncate_failed', 'sizeBefore' => $sizeBefore];
            } elseif (@fflush($handle) !== true) {
                $result = ['status' => 'error', 'reason' => 'flush_failed', 'sizeBefore' => $sizeBefore];
            } else {
                $result = ['status' => 'trimmed', 'sizeBefore' => $sizeBefore] + ($aged ? ['reason' => 'age'] : []);
            }
        }
    } finally {
        // The lock belongs to this handle; every return and throwable must release it.
        $closed = @fclose($handle);
    }

    // Only native true closure certifies completion; malformed observations keep the close failure.
    if ($closed !== true) {
        $result = ['status' => 'error', 'reason' => 'close_failed']
            + ($sizeBefore === null ? [] : ['sizeBefore' => $sizeBefore]);
    }
    if (($result['status'] ?? '') !== 'trimmed') return $result;

    clearstatcache(true, $path);
    $sizeAfter = @filesize($path);
    // A failed observation after closure cannot certify a zero-byte result.
    if (!is_int($sizeAfter) || $sizeAfter < 0) {
        return ['status' => 'error', 'reason' => 'stat_failed', 'sizeBefore' => $sizeBefore];
    }
    $result['sizeAfter'] = $sizeAfter;
    return $result;
}
