<?php
require_once dirname(__DIR__).'/pathSafety.php';

/** Append exactly one safe JSON audit record for a restart invocation. */
function pmssRestartUserLogWrite(array $record, string $path = '/var/log/pmss/restartUser.log'): bool
{
    // Only a successful no-match authorizes path probes or creation of an audit target.
    if (preg_match('/[\r\n\0]/', $path) !== 0 || !pmssPathSegmentsAreSafe($path, true)) return false;
    $json = json_encode($record, JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) return false;

    $dir = dirname($path);
    if (is_link($dir) || (!is_dir($dir) && @mkdir($dir, 0755, true) !== true)
        || !pmssPathSegmentsAreSafe($path, true)
        || is_link($path) || (file_exists($path) && !is_file($path))) return false;
    if ($path === '/var/log/pmss/restartUser.log') {
        if (fileowner($dir) !== 0) return false;
        $permissions = fileperms($dir);
        // A failed lookup must not become a zero writable-bit mask and authorize an append.
        if (!is_int($permissions) || ($permissions & 0022) !== 0) return false;
    }

    $created = !file_exists($path);
    $handle = pmssFileOpenWithUmask($path, 'ab', 0137);
    if ($handle === false) return false;
    try {
        clearstatcache(true, $path);
        // Metadata and I/O callbacks can retire the audit stream between operations.
        if (!pmssStreamHandleIsOpen($handle)) return false;
        $opened = fstat($handle);
        if (!pmssStreamHandleIsOpen($handle)) return false;
        $linked = @lstat($path);
        // Matching absent or coerced metadata cannot establish the append target's identity.
        if (!pmssStreamHandleIsOpen($handle) || !is_array($opened) || !is_array($linked) || !is_int($linked['mode'] ?? null)
            || ($linked['mode'] & 0170000) !== 0100000
            || !is_int($opened['dev'] ?? null) || !is_int($opened['ino'] ?? null)
            || !is_int($linked['dev'] ?? null) || !is_int($linked['ino'] ?? null)
            || !pmssFilesystemStatSameInode($opened, $linked)) return false;
        // Creation and permission changes require native success before audit output starts.
        if ($created && (@chmod($path, 0640) !== true || !pmssStreamHandleIsOpen($handle)
            || @chgrp($path, 'adm') !== true)) return false;
        // Only native success authorizes the append and confirms buffered output.
        $written = pmssStreamHandleIsOpen($handle) && flock($handle, LOCK_EX) === true
            && pmssStreamHandleIsOpen($handle) && fwrite($handle, $json."\n") === strlen($json) + 1
            && pmssStreamHandleIsOpen($handle) && fflush($handle) === true;
    } finally {
        // Never close twice or replace the original callback fault with a stale-handle error.
        $closed = pmssStreamHandleIsOpen($handle) ? fclose($handle) : false;
    }
    // Buffered audit output is complete only after native success confirms closure.
    return $written && $closed === true;
}
