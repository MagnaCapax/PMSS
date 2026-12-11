<?php
/** Customer-local support dependencies; no operator bootstrap. @license GPL-3.0-only */

/** Local copy of scripts/lib/runtime/filesystem.php::pmssDirEnsureExists; preserve its guards and behavior. */
function pmssSupportLocalDirEnsureExists(string $path, int $mode = 0755): bool
{
    if ($path === '' || pmssSupportLocalFilesystemPathHasNulByte($path)) return false;
    $exists = is_dir($path);
    // Unknown presence cannot authorize creation or certify an existing directory.
    if ($exists !== false) return $exists === true;
    $created = @mkdir($path, $mode, true);
    if ($created !== false) return $created === true;
    // Native creation failure may mean a competing creator won the race.
    return is_dir($path) === true;
}

/** Local copy of scripts/lib/runtime/filesystem.php::pmssFilesystemPathHasNulByte; preserve its guards and behavior. */
function pmssSupportLocalFilesystemPathHasNulByte(string $path): bool { return strpos($path, "\0") !== false; }

/** Local copy of scripts/lib/runtime/filesystem.php::pmssRegularFilePathIsReadable; preserve its guards and behavior. */
function pmssSupportLocalRegularFilePathIsReadable(string $path): bool
{
    // Require native file and non-link evidence before a caller reads or cleans up.
    return $path !== '' && !pmssSupportLocalFilesystemPathHasNulByte($path)
        && is_file($path) === true && is_link($path) === false;
}

/** Local copy of scripts/lib/runtime/filesystem.php::pmssLockFilePathIsSafe; preserve its guards and behavior. */
function pmssSupportLocalLockFilePathIsSafe(string $path): bool
{
    if ($path === '' || pmssSupportLocalFilesystemPathHasNulByte($path) || is_link($path) !== false) return false;
    $exists = file_exists($path);
    // Unknown occupancy proves neither an absent target nor an existing regular file.
    return $exists === false || ($exists === true && is_file($path) === true);
}

/** Local copy of scripts/lib/runtime/filesystem.php::pmssFilesystemStatSameInode; preserve its guards and behavior. */
function pmssSupportLocalFilesystemStatSameInode(array $left, array $right): bool { return ($left['dev'] ?? null) === ($right['dev'] ?? null) && ($left['ino'] ?? null) === ($right['ino'] ?? null); }

/** Local copy of scripts/lib/runtime/filesystem.php::pmssUserFileStatIsSingleRegular; preserve its guards and behavior. */
function pmssSupportLocalUserFileStatIsSingleRegular($stat): bool
{
    // Only native stat modes can establish a file type without coercion or bitwise faults.
    return is_array($stat) && is_int($stat['mode'] ?? null)
        && ($stat['mode'] & 0170000) === 0100000 && ($stat['nlink'] ?? 0) === 1;
}

/** Local copy of scripts/lib/runtime/filesystem.php::pmssLockFileHandleMatchesPath; preserve its guards and behavior. */
function pmssSupportLocalLockFileHandleMatchesPath($handle, string $path, ?array $pathStat = null, ?array &$handleStat = null): bool
{
    $handleStat = null; $validateLockPath = $pathStat === null;
    if (!pmssSupportLocalStreamHandleIsOpen($handle) || ($validateLockPath && !pmssSupportLocalLockFilePathIsSafe($path))) return false;
    // Path and metadata callbacks may retire the borrowed stream between probes.
    if (!pmssSupportLocalStreamHandleIsOpen($handle)) return false;
    $observedHandleStat = @fstat($handle);
    if (!pmssSupportLocalStreamHandleIsOpen($handle)) return false;
    $pathStat = $validateLockPath ? @stat($path) : $pathStat;
    // Never publish stale inode evidence or certify a match for a closed stream.
    if (!pmssSupportLocalStreamHandleIsOpen($handle)) return false;
    $handleStat = is_array($observedHandleStat) ? $observedHandleStat : null;
    if ($handleStat === null || !is_array($pathStat)) return false;
    if (!$validateLockPath) return pmssSupportLocalFilesystemStatSameInode($handleStat, $pathStat);
    // Native identities must establish the match; casts can make corrupt observations agree.
    return is_int($handleStat['dev'] ?? null) && is_int($handleStat['ino'] ?? null)
        && is_int($pathStat['dev'] ?? null) && is_int($pathStat['ino'] ?? null)
        && pmssSupportLocalFilesystemStatSameInode($handleStat, $pathStat);
}

/** Local copy of scripts/lib/runtime/filesystemStream.php::pmssFileOpenWithUmask; preserve its guards and behavior. */
function pmssSupportLocalFileOpenWithUmask(string $path, string $mode, int $mask)
{
    // Keep malformed opens on the false-result path before changing process state.
    if ($path === '' || $mode === '' || strpos($path, "\0") !== false || strpos($mode, "\0") !== false) return false;
    $previous = umask($mask);
    try {
        $handle = @fopen($path, $mode);
        // Only a live stream transfers ownership; leave unrelated resources untouched on refusal.
        return is_resource($handle) && get_resource_type($handle) === 'stream' ? $handle : false;
    } finally {
        umask($previous);
    }
}

/** Local copy of scripts/lib/runtime/filesystemStream.php::pmssRegularFileOpenVerified; preserve its guards and behavior. */
function pmssSupportLocalRegularFileOpenVerified(string $path, ?array $pathStat = null, ?array &$handleStat = null)
{
    $handleStat = null;
    // Supplied metadata must not bypass raw-path validation before fopen().
    if ($path === '' || pmssSupportLocalFilesystemPathHasNulByte($path)) return false;
    if ($pathStat === null) {
        clearstatcache(true, $path);
        $pathStat = @lstat($path);
    }
    // Native stat identity fields are integers; absent fields can otherwise compare equal as null.
    if (!is_array($pathStat) || !is_int($pathStat['mode'] ?? null)
        || !is_int($pathStat['dev'] ?? null) || !is_int($pathStat['ino'] ?? null)
        || ($pathStat['mode'] & 0170000) !== 0100000) return false;
    $handle = @fopen($path, 'rbn');
    if (!pmssSupportLocalStreamHandleIsOpen($handle)) return false;
    $verified = false;
    try {
        // Metadata callbacks may retire the stream; transfer only a still-live handle.
        $verified = pmssSupportLocalLockFileHandleMatchesPath($handle, $path, $pathStat, $handleStat)
            && pmssSupportLocalStreamHandleIsOpen($handle);
        return $verified ? $handle : false;
    } finally {
        if (!$verified) {
            // Rejected acquisition must not expose metadata from an unverified inode, even if close throws.
            $handleStat = null;
            if (pmssSupportLocalStreamHandleIsOpen($handle)) fclose($handle);
        }
    }
}

/** Local copy of scripts/lib/runtime/filesystemStream.php::pmssStreamHandleIsOpen; preserve its guards and behavior. */
function pmssSupportLocalStreamHandleIsOpen($handle): bool { return is_resource($handle) && get_resource_type($handle) === 'stream'; }

/** Local copy of scripts/lib/runtime/filesystemStream.php::pmssStreamWriteAll; preserve its guards and behavior. */
function pmssSupportLocalStreamWriteAll($handle, string $payload): bool
{
    $length = strlen($payload);
    for ($offset = 0; $offset < $length; $offset += $written) {
        // A wrapper may close the stream during a partial write; recheck before retrying.
        if (!pmssSupportLocalStreamHandleIsOpen($handle)) return false;
        $written = @fwrite($handle, substr($payload, $offset));
        // Impossible progress cannot certify completion or enter offset arithmetic.
        if (!is_int($written) || $written < 1 || $written > $length - $offset) return false;
    }
    // The final write can retire the stream too; empty payloads still require no live handle.
    return $length === 0 || pmssSupportLocalStreamHandleIsOpen($handle);
}

