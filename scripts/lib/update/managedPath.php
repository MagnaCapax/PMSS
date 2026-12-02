<?php
/** Shared managed-path safety and mutation facade for updater modules. @license GPL-3.0-only */

require_once __DIR__.'/../lighttpd/userFileWrite.php';
require_once __DIR__.'/managedPathWrite.php';
require_once __DIR__.'/managedPathRefresh.php';
require_once __DIR__.'/managedPathBackup.php';

/** Record the staged version only after phase 2 reaches its completion point. */
function pmssWriteCompletedVersionMarker(string $versionPath, string $completedPath, callable $logger): bool
{
    // Refuse corrupt paths before file I/O and corrupt observations before trim hides NULs.
    $version = $versionPath !== '' && !pmssFilesystemPathHasNulByte($versionPath)
        ? @file_get_contents($versionPath) : false;
    $version = is_string($version) && !pmssFilesystemPathHasNulByte($version) ? trim($version) : '';
    if ($version === '') {
        $logger('[WARN] Cannot write completed version marker: version file missing or empty at '.$versionPath);
        return false;
    }

    return pmssWriteManagedPathFile($completedPath, $version."\n", 'completed version marker', $logger, null, null, 0644);
}

