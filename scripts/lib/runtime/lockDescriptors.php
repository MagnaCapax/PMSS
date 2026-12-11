<?php
/** Discover lock descriptors and project their child-close environment and shell prefix. @license GPL-3.0-only */

/**
 * Resolve numeric fd entries using matching native integer device/inode metadata.
 *
 * @return array<int, int>
 */
function pmssLockHandleFdList($handle, string $fdRoot = '/proc/self/fd'): array
{
    if (!pmssStreamHandleIsOpen($handle) || $fdRoot === '' || pmssFilesystemPathHasNulByte($fdRoot) || is_dir($fdRoot) !== true) return [];
    // Directory and metadata callbacks may retire the borrowed stream between observations.
    if (!pmssStreamHandleIsOpen($handle)) return [];
    $handleStat = @fstat($handle);
    if (!pmssStreamHandleIsOpen($handle) || !is_array($handleStat) || !is_int($handleStat['dev'] ?? null) || !is_int($handleStat['ino'] ?? null)) return [];

    $fds = [];
    foreach (pmssDirectoryEntriesRead($fdRoot) ?: [] as $entry) {
        if (!pmssStreamHandleIsOpen($handle)) return [];
        // Overflow must not turn a directory entry into a different descriptor number.
        $fd = pmssUnsignedDecimalIntParse($entry);
        if ($fd === null || $fd <= 2) continue;
        $fdStat = @stat(rtrim($fdRoot, '/').'/'.$entry);
        // Discard earlier matches too: none can certify a descriptor for a retired stream.
        if (!pmssStreamHandleIsOpen($handle)) return [];
        if (is_array($fdStat)
            && is_int($fdStat['dev'] ?? null) && is_int($fdStat['ino'] ?? null)
            && pmssFilesystemStatSameInode($fdStat, $handleStat)) {
            $fds[] = $fd;
        }
    }

    sort($fds);
    return array_values(array_unique($fds));
}

/** Export verified descriptors, clearing stale exports when discovery is unavailable. */
function pmssLockHandleExportChildCloseFds($handle): void
{
    $fds = pmssLockHandleFdList($handle);
    putenv($fds === [] ? PMSS_UPDATE_LOCK_FDS_ENV : PMSS_UPDATE_LOCK_FDS_ENV.'='.implode(',', $fds));
}

/** Retain the bounded decimal descriptor grammar before composing shell closures. */
function pmssLockChildClosePrefix(): string
{
    $raw = getenv(PMSS_UPDATE_LOCK_FDS_ENV);
    if (!is_string($raw) || trim($raw) === '') return '';

    $closeParts = [];
    foreach (explode(',', $raw) as $fdRaw) {
        $fd = pmssUnsignedDecimalIntParse($fdRaw, true);
        if ($fd === null || $fd < 3 || $fd > 1048576) continue;
        $closeParts[$fd] = $fd.'>&-';
    }

    return $closeParts === [] ? '' : 'exec '.implode(' ', $closeParts).'; ';
}
