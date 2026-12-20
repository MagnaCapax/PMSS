<?php
/** Timestamped backup acquisition and backup-before-write transactions. @license GPL-3.0-only */

/** Build the timestamped backup path, adding a suffix after collisions. */
function pmssManagedPathBackupCandidate(string $path, string $timestamp, int $attempt): string
{
    return $path.'.pmss-backup-'.$timestamp.($attempt === 0 ? '' : '-'.$attempt);
}

/**
 * Create a best-effort backup without following pre-existing target symlinks.
 */
function pmssCreateManagedPathBackup(string $path, string $label, callable $logger, string $timestamp): string
{
    // Direct callers must validate the source before opening or copying it.
    if (!pmssManagedPathIsSafe($path, $label, $logger)) {
        return '';
    }
    clearstatcache(true, $path);
    // Unknown file modes cannot authorize acquisition or reach bitwise file-type checks.
    if (!pmssRegularFilePathIsReadable($path) || !is_array($entry = @lstat($path))
        || !is_int($entry['mode'] ?? null) || ($entry['mode'] & 0170000) !== 0100000) {
        $logger('[WARN] Unable to open '.$label.' for backup at '.$path);
        return '';
    }
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $backup = pmssManagedPathBackupCandidate($path, $timestamp, $attempt);
        if (pmssPathExistsOrLink($backup)) {
            continue;
        }
        if (!pmssManagedPathIsSafe($backup, $label.' backup', $logger)) {
            return '';
        }

        // A substituted FIFO must not block before the opened inode is checked.
        $source = @fopen($path, 'rbn');
        if (!pmssStreamHandleIsOpen($source)) {
            $logger('[WARN] Unable to open '.$label.' for backup at '.$path);
            return '';
        }
        $target = false;
        try {
            try {
                $sourceMatches = pmssLockFileHandleMatchesPath($source, $path, null, $opened)
                    // A reported match still needs usable opened-file metadata before copying.
                    && is_array($opened) && is_int($opened['mode'] ?? null)
                    && pmssFilesystemStatSameInode($entry, $opened)
                    && ($opened['mode'] & 0170000) === 0100000
                    && pmssStreamHandleIsOpen($source);
                if ($sourceMatches) {
                    $target = @fopen($backup, 'xb');
                    // Invalid opens transfer neither stream ownership nor permission to unlink.
                    if (!pmssStreamHandleIsOpen($target)) $target = false;
                    if ($target !== false) {
                        try {
                            $sourceStat = pmssStreamHandleIsOpen($source) ? @fstat($source) : false;
                            // Fresh metadata must still describe a regular file before copying or chmod.
                            $copied = is_array($sourceStat) && is_int($sourceStat['size'] ?? null)
                                && $sourceStat['size'] >= 0 && is_int($sourceStat['mode'] ?? null)
                                && ($sourceStat['mode'] & 0170000) === 0100000
                                && pmssStreamHandleIsOpen($source) && pmssStreamHandleIsOpen($target)
                                ? @stream_copy_to_stream($source, $target) : false;
                        } finally {
                            // The destination closes before the source, including failed copies.
                            $targetClosed = pmssStreamHandleIsOpen($target) ? @fclose($target) : false;
                        }
                    }
                }
            } finally {
                // Retired streams cannot certify closure or mask a callback's original fault.
                $sourceClosed = pmssStreamHandleIsOpen($source) ? @fclose($source) : false;
            }
            if (!$sourceMatches) {
                $logger('[WARN] Unable to open '.$label.' for backup at '.$path);
                return '';
            }

            if ($target === false) {
                if (pmssPathExistsOrLink($backup)) {
                    continue;
                }
                $logger('[WARN] Unable to create '.$label.' backup at '.$backup);
                return '';
            }

            // Only native close and permission success can certify a complete, usable backup.
            if ($copied !== false && $copied === $sourceStat['size'] && $targetClosed === true && $sourceClosed === true
                && @chmod($backup, $sourceStat['mode'] & 0777) === true) {
                // Transfer the completed copy out of this attempt's cleanup ownership.
                $target = false;
                return $backup;
            }
        } finally {
            // Only an exclusive open authorizes removing an uncompleted copy.
            if ($target !== false) @unlink($backup);
        }

        $logger('[WARN] Unable to create '.$label.' backup at '.$backup);
        return '';
    }

    $logger('[WARN] Unable to create '.$label.' backup; timestamped backup paths already exist for '.$path);
    return '';
}

/** Persist a managed file from line content while keeping a timestamped backup. */
function pmssWriteManagedPathFileWithBackup(
    string $path, array $contentLines, string $label, callable $logger, bool $logSuccess = false,
    ?string $owner = null, ?string $group = null, int $mode = 0644
): bool
{
    if (!pmssManagedPathIsSafe($path, $label, $logger)) return false;
    $backup = '';
    if (file_exists($path)) {
        $backup = pmssCreateManagedPathBackup($path, $label, $logger, date('YmdHis'));
        // Preserve the current config when its recovery copy could not be made.
        if ($backup === '') {
            $logger('[WARN] Failed writing updated '.$path);
            return false;
        }
    }
    $contents = implode(PHP_EOL, $contentLines).PHP_EOL;
    if (!pmssWriteManagedPathFile($path, $contents, $label, $logger, $owner, $group, $mode, '[WARN] Failed writing updated '.$path)) return false;
    if ($logSuccess && $backup !== '') $logger('[WARN] Wrote updated '.$path.' (backup '.$backup.')');
    return true;
}

