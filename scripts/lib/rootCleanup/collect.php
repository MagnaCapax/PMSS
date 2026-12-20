<?php
/** Read-only root cleanup discovery and byte measurements.
 * @license GPL-3.0-only
 */

require_once __DIR__.'/../runtime/values.php';

/** Recursively collect rotated logs under /var/log older than $olderThanDays. */
function pmssSafeRootCleanupCollectRotatedLogs(int $olderThanDays, int $now): array
{
    $out = [];
    $cutoff = $now - ($olderThanDays * 86400);
    // Negative retention or overflow cannot certify that a log is old enough.
    if ($olderThanDays < 0 || !is_int($cutoff)) return $out;
    $root = '/var/log';
    if (is_dir($root) !== true) {
        return $out;
    }
    // SKIP_DOTS only — RecursiveDirectoryIterator does NOT descend into symlinked
    // directories by default, so a /var/log symlink cannot escape the tree; and the
    // per-file realpath+deny-prefix gate is the final backstop regardless.
    // CATCH_GET_CHILD: a permission-denied subdir (e.g. /var/log/private, 0700) must be
    // SKIPPED, not throw — otherwise one unreadable dir aborts the whole cleanup.
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($it as $fileInfo) {
            try {
                if ($fileInfo->isFile() !== true) {
                    continue;
                }
                // Corrupt iterator selectors cannot reach string operations or deletion gates.
                if (!is_string($path = $fileInfo->getPathname()) || $path === '' || strpos($path, "\0") !== false) continue;
                // atop handled by its own class; skip here to avoid double-count.
                if (strncmp($path, '/var/log/atop/', 14) === 0
                    || !pmssSafeRootCleanupIsRotatedLog($path)
                    || !is_int($mtime = $fileInfo->getMTime()) || $mtime > $cutoff
                    || !pmssSafeRootCleanupIsDeletableFile($path)) {
                    continue;
                }
                $size = $fileInfo->getSize();
            } catch (\RuntimeException $error) {
                // A log disappearing during discovery cannot certify its age or size.
                continue;
            }
            if (is_int($size) && $size >= 0) $out[$path] = $size;
        }
    } catch (\RuntimeException $error) {
        // Acquisition or traversal failure ends this scan; keep only candidates already validated.
    }
    return $out;
}

/**
 * Split discovered rotated logs into [everything else, security logs] (ADR 0357).
 * The scan stays one pass; security logs are held back for the last-resort tier.
 */
function pmssSafeRootCleanupSplitSecurityLogs(array $rotated): array
{
    $other = $security = [];
    foreach ($rotated as $path => $size) {
        if (pmssSafeRootCleanupIsSecurityLog($path)) {
            $security[$path] = $size;
        } else {
            $other[$path] = $size;
        }
    }
    return [$other, $security];
}

/** Root use percent from free and total bytes; 0 when the capacity is unknown. */
function pmssSafeRootCleanupRootUsePct(int $free, int $total): int
{
    return $total > 0 ? (int) round((($total - $free) / $total) * 100) : 0;
}

/** Collect old atop logs (/var/log/atop/atop_* older than N days). */
function pmssSafeRootCleanupCollectAtopLogs(int $olderThanDays, int $now): array
{
    $out = [];
    $cutoff = $now - ($olderThanDays * 86400);
    // Keep the same exact-age requirement as the rotated-log scan before glob.
    if ($olderThanDays < 0 || !is_int($cutoff)) return $out;
    $paths = glob('/var/log/atop/atop_*');
    // Unknown discovery evidence cannot supply filesystem selectors.
    if (!is_array($paths)) return $out;
    foreach ($paths as $path) {
        // A failed timestamp read is unknown age, never evidence of an old log.
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false
            || is_file($path) !== true || !is_int($mtime = @filemtime($path)) || $mtime > $cutoff
            || !is_string($real = realpath($path)) || strpos($real, "\0") !== false
            || strncmp($real, '/var/log/atop/atop_', 19) !== 0) {
            continue;
        }
        $size = @filesize($path);
        if (is_int($size) && $size >= 0) $out[$path] = $size;
    }
    return $out;
}

/** Collect dist-upgrade /var/tmp/mkinitramfs_* scratch (dirs and files). */
function pmssSafeRootCleanupCollectDistUpgradeTmp(): array
{
    $out = [];
    $paths = glob('/var/tmp/mkinitramfs_*');
    // A failed discovery is empty; malformed rows cannot reach the typed path gate.
    if (!is_array($paths)) return $out;
    foreach ($paths as $path) {
        if (!is_string($path) || !pmssSafeRootCleanupIsDistUpgradeTmp($path)) {
            continue;
        }
        $out[$path] = pmssSafeRootCleanupPathBytes($path);
    }
    return $out;
}

/** Bytes for native file/directory classifications only (du -sb; bounded to one path). */
function pmssSafeRootCleanupPathBytes(string $path): int
{
    // Shell quoting does not stop du from interpreting an option-shaped selector.
    if ($path === '' || $path[0] === '-' || strpos($path, "\0") !== false) return 0;
    if (($file = is_file($path)) === true) {
        $size = @filesize($path);
        return is_int($size) && $size >= 0 ? $size : 0;
    }
    if ($file !== false || is_dir($path) !== true) {
        return 0;
    }
    $out = @shell_exec('du -sb ' . escapeshellarg($path) . ' 2>/dev/null');
    // Unknown or corrupt observations cannot supply a reclaimable byte count.
    if (!is_string($out) || strpos($out, "\0") !== false) return 0;
    return pmssUnsignedDecimalIntParse(explode("\t", $out)[0], true) ?? 0;
}

/**
 * Directory of the default journald namespace, the only one `journalctl --vacuum-size` reaches.
 * Per-user namespaces (`<machine-id>.user-<uid>`, #146) sit beside it under /var/log/journal and
 * must not count toward the journald estimate. Falls back to the whole tree without a machine id.
 */
function pmssSafeRootCleanupDefaultJournalDir(): string
{
    $raw = @file_get_contents('/etc/machine-id');
    // Corruption must not become a valid namespace selector after trimming.
    if (!is_string($raw) || strpos($raw, "\0") !== false) return '/var/log/journal';
    $id = trim($raw);
    return preg_match('/^[0-9a-f]{32}$/', $id) === 1 ? '/var/log/journal/' . $id : '/var/log/journal';
}
