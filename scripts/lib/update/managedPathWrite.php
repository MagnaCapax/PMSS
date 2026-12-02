<?php
/** Managed-path validation, atomic publication and removal. @license GPL-3.0-only */

/**
 * Validate a managed file target before mutating it.
 */
function pmssManagedPathIsSafe(string $path, string $label, callable $logger): bool
{
    $targetDir = dirname($path);
    if (!is_dir($targetDir) || is_link($targetDir)) {
        $logger('[WARN] Unsafe '.$label.' directory: '.$targetDir);
        return false;
    }
    if (!pmssUserFilePathIsSafe($path)) {
        $logger('[WARN] Unsafe '.$label.' target: '.$path);
        return false;
    }
    return true;
}

/**
 * Atomically replace a managed file when the target is safe.
 */
function pmssWriteManagedPathFile(
    string $path,
    string $contents,
    string $label,
    callable $logger,
    ?string $owner = null,
    ?string $group = null,
    int $mode = 0644,
    string $writeFailureMessage = ''
): bool
{
    if (!pmssManagedPathIsSafe($path, $label, $logger)) {
        return false;
    }
    if ($owner === null ? pmssAtomicWriteFile($path, $contents, $mode) : pmssWriteManagedFile($path, $contents, $owner, $group, $mode)) {
        return true;
    }
    $logger($writeFailureMessage !== '' ? $writeFailureMessage : '[WARN] Unable to write '.$label.' at '.$path);
    return false;
}

/**
 * Remove a managed file when the target is safe.
 */
function pmssRemoveManagedPathFile(string $path, string $label, callable $logger): bool
{
    if (!pmssManagedPathIsSafe($path, $label, $logger)) return false;
    if (@unlink($path)) return true;
    $logger('[WARN] Unable to remove '.$label.' at '.$path);
    return false;
}
