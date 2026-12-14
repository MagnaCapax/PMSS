<?php
/**
 * Store and decode the boot-local systemd control-channel failure record.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/runtime.php';
require_once __DIR__.'/lighttpd/userFileWrite.php';

/** Share one runtime path between the cron writer and the status reader. */
function pmssSystemdControlChannelRecordPath(): string
{
    return pmssRuntimeDir().'/systemd-control-channel-failure.json';
}

/** Invalid or unreadable records cannot establish a previous failure count. */
function pmssSystemdControlChannelRecordDecode($contents): ?array
{
    if (!is_string($contents)) return null;
    $record = json_decode($contents, true);
    if (!is_array($record)) return null;
    foreach (['consecutive_failures', 'first_failed_at', 'last_failed_at'] as $field) {
        if (!is_int($record[$field] ?? null) || $record[$field] < 1) return null;
    }
    return in_array($record['reason'] ?? null, ['systemctl_version', 'loginctl_sessions'], true) ? $record : null;
}

/** An empty reason clears state; otherwise count this detection before logging. */
function pmssSystemdControlChannelRecordIo(string $reason): bool
{
    $path = pmssSystemdControlChannelRecordPath();
    if ($reason === '') return !pmssPathExistsOrLink($path) || @unlink($path);
    if (!in_array($reason, ['systemctl_version', 'loginctl_sessions'], true)) return false;
    if (!pmssDirEnsureExists(dirname($path), 0700)) return false;
    $previous = pmssSystemdControlChannelRecordDecode(@file_get_contents($path));
    $now = time();
    // Keep the counter representable even if a corrupt record contains PHP_INT_MAX.
    $count = $previous['consecutive_failures'] ?? 0;
    return pmssAtomicJsonFileWrite($path, [
        'consecutive_failures' => $count < PHP_INT_MAX ? $count + 1 : $count,
        'first_failed_at' => $previous['first_failed_at'] ?? $now,
        'last_failed_at' => $now,
        'reason' => $reason,
    ], 0644);
}

/** Record I/O is advisory and must never change recovery or exit semantics. */
function pmssSystemdControlChannelRecordUpdate(?callable $record, string $reason, callable $log): void
{
    if ($record === null) return;
    try {
        if ($record($reason) === true) return;
    } catch (\Throwable $error) {
        // The same warning covers false results and exceptions without leaking details.
    }
    $log('[WARN] control channel failure record I/O failed');
}
