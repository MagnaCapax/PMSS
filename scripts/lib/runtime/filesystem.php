<?php
/**
 * Stable filesystem facade and path/inode primitives for runtime consumers.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

/**
 * Ensure a directory exists, creating it (and any missing parents) when absent.
 *
 * `$mode` is a CREATION mode only: it applies to a directory this call creates, filtered by the
 * process umask. The mode of an already-existing directory is never read or changed here; the
 * runtime trees listed by pmssCheckDirectoriesRequiredDirectories() are owned by the hourly
 * directory sweep, so a caller must request 0700 for those paths. A caller that needs a mode on
 * an existing directory calls chmod() itself and checks the result.
 */
function pmssDirEnsureExists(string $path, int $mode = 0755): bool
{
    if ($path === '' || pmssFilesystemPathHasNulByte($path)) return false;
    $exists = is_dir($path);
    // Only native false authorizes creation; malformed probes cannot establish absence or success.
    if ($exists !== false) return $exists === true;
    $created = @mkdir($path, $mode, true);
    if ($created !== false) return $created === true;
    // A competing creator may win the race; retain the final native directory check.
    return is_dir($path) === true;
}

/**
 * Read directory children, preserving scandir ordering, keys, and failure state.
 *
 * Only dot entries are removed; callers retain path and symlink policy.
 * @return array<int, string>|false
 */
function pmssDirectoryEntriesRead(string $path)
{
    // Invalid paths must keep the scan-failure result across PHP versions.
    if ($path === '' || pmssFilesystemPathHasNulByte($path)) return false;
    $entries = @scandir($path);
    if (!is_array($entries)) return false;
    // Validate the whole scan before conversion or exposing partial children to callers.
    foreach ($entries as $entry) {
        if (!is_string($entry) || $entry === '' || pmssFilesystemPathHasNulByte($entry)
            || strpos($entry, '/') !== false) return false;
    }
    return array_diff($entries, ['.', '..']);
}

// NUL bytes make PHP filesystem calls version-dependent; reject them at the
// runtime boundary and keep callers on the existing fail-soft path.
function pmssFilesystemPathHasNulByte(string $path): bool { return strpos($path, "\0") !== false; }
/** A write requires a usable path and every payload byte reaching the file. */
function pmssFileWriteComplete(string $path, string $content, int $flags = 0, ?callable $writer = null): bool
{
    // Reject empty paths before native I/O can throw or an injected writer can claim success.
    if ($path === '' || pmssFilesystemPathHasNulByte($path)) return false;
    return ($writer ? $writer($path, $content) : @file_put_contents($path, $content, $flags)) === strlen($content);
}
/** Treat dangling links and unknown probe results as occupied; only native false proves absence. */
function pmssPathExistsOrLink(string $path): bool
{
    // Unusable selectors retain the absent-path fallback without reaching filesystem calls.
    if ($path === '' || pmssFilesystemPathHasNulByte($path)) return false;
    // A corrupt falsey observation must not authorize callers to create or replace a target.
    return file_exists($path) !== false || is_link($path) !== false;
}
function pmssRegularFilePathIsReadable(string $path): bool
{
    // Only native file and non-link evidence can authorize callers to read or clean up a path.
    return $path !== '' && !pmssFilesystemPathHasNulByte($path)
        && is_file($path) === true && is_link($path) === false;
}

/** Lock and other write targets must be plain files; refuse symlinks and device paths. */
function pmssLockFilePathIsSafe(string $path): bool
{
    if ($path === '' || pmssFilesystemPathHasNulByte($path) || is_link($path) !== false) return false;
    $exists = file_exists($path);
    // An unknown observation proves neither an absent target nor an existing regular file.
    return $exists === false || ($exists === true && is_file($path) === true);
}

/** Compare inode snapshots strictly; callers retain metadata validation and all I/O. */
function pmssFilesystemStatSameInode(array $left, array $right): bool { return ($left['dev'] ?? null) === ($right['dev'] ?? null) && ($left['ino'] ?? null) === ($right['ino'] ?? null); }

/** Native inode identity evidence; signed and zero integers remain valid, with no conversion or I/O. */
function pmssFilesystemStatHasIdentity($stat): bool
{
    return is_array($stat) && is_int($stat['dev'] ?? null) && is_int($stat['ino'] ?? null);
}

/** True for lstat/fstat data describing a regular file with exactly one name. */
function pmssUserFileStatIsSingleRegular($stat): bool
{
    // Only native stat modes can establish a file type without coercion or bitwise faults.
    return is_array($stat) && is_int($stat['mode'] ?? null)
        && ($stat['mode'] & 0170000) === 0100000 && ($stat['nlink'] ?? 0) === 1;
}

/** Confirm a still-live borrowed stream points at a path or supplied path snapshot. */
function pmssLockFileHandleMatchesPath($handle, string $path, ?array $pathStat = null, ?array &$handleStat = null): bool
{
    $handleStat = null; $validateLockPath = $pathStat === null;
    if (!pmssStreamHandleIsOpen($handle) || ($validateLockPath && !pmssLockFilePathIsSafe($path))) return false;
    // Path and metadata callbacks may retire the borrowed stream between probes.
    if (!pmssStreamHandleIsOpen($handle)) return false;
    $observedHandleStat = @fstat($handle);
    if (!pmssStreamHandleIsOpen($handle)) return false;
    $pathStat = $validateLockPath ? @stat($path) : $pathStat;
    // Never publish stale inode evidence or certify a match for a closed stream.
    if (!pmssStreamHandleIsOpen($handle)) return false;
    $handleStat = is_array($observedHandleStat) ? $observedHandleStat : null;
    if ($handleStat === null || !is_array($pathStat)) return false;
    if (!$validateLockPath) return pmssFilesystemStatSameInode($handleStat, $pathStat);
    // Validate observed identities; supplied snapshots retain the legacy comparison above.
    return pmssFilesystemStatHasIdentity($handleStat) && pmssFilesystemStatHasIdentity($pathStat)
        && pmssFilesystemStatSameInode($handleStat, $pathStat);
}

require_once __DIR__.'/filesystemTemp.php';
require_once __DIR__.'/filesystemStream.php';
require_once __DIR__.'/filesystemRead.php';
require_once __DIR__.'/filesystemHost.php';
