<?php
/** Private temporary workspace creation and scoped cleanup. @license GPL-3.0-only */

function pmssPrivateTempBaseDirRealpath(?string $path = null): ?string
{
    $path = $path ?? sys_get_temp_dir();
    if ($path === '' || pmssFilesystemPathHasNulByte($path)) return null;
    $real = realpath($path);
    // Canonical text and native probe success must establish the base before allocation.
    if (!is_string($real) || $real === '' || pmssFilesystemPathHasNulByte($real)
        || $real === DIRECTORY_SEPARATOR || is_dir($real) !== true || is_writable($real) !== true) return null;
    return rtrim($real, DIRECTORY_SEPARATOR);
}
// Match the entire prefix: $ also accepts a position before a final newline.
function pmssPrivateTempPrefixIsSafe(string $prefix): bool { return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $prefix) === 1; }
/** Retain a temporary file only after its existing scope checks succeed. */
function pmssCreatePrivateTempFile(string $prefix): ?string
{
    if (!pmssPrivateTempPrefixIsSafe($prefix) || ($base = pmssPrivateTempBaseDirRealpath()) === null) return null;
    $path = @tempnam($base, $prefix);
    // An empty allocation result cannot identify a candidate for probing or cleanup.
    if (!is_string($path) || $path === '' || pmssFilesystemPathHasNulByte($path)) return null;
    // Only a direct child with our prefix can enter the candidate cleanup lifetime.
    if (dirname($path) !== $base || strpos(basename($path), $prefix) !== 0) return null;
    $retained = false;
    try {
        // The first metadata probe also belongs to the candidate cleanup lifetime.
        if (is_link($path) !== false) return null;
        $real = realpath($path);
        $basePrefix = $base.DIRECTORY_SEPARATOR;
        // Malformed canonical observations cannot transfer ownership; retain guarded candidate cleanup.
        if (!is_string($real) || $real === '' || pmssFilesystemPathHasNulByte($real)
            || is_file($real) !== true || strpos($real, $basePrefix) !== 0 || strpos(basename($real), $prefix) !== 0) {
            return null;
        }
        $retained = true;
        return $path;
    } finally {
        // Metadata throwables use the same guarded cleanup as ordinary refusals.
        if (!$retained && pmssRegularFilePathIsReadable($path)) @unlink($path);
    }
}

/** Own a newly created empty directory until mode and scope verification finish. */
function pmssCreatePrivateTempDir(string $prefix): ?string
{
    if (!pmssPrivateTempPrefixIsSafe($prefix)) { logMessage('[WARN] Refusing private temporary directory with unsafe prefix'); return null; }
    $path = pmssCreatePrivateTempFile($prefix);
    if ($path === null) return null;
    $directoryCreated = false;
    $retained = false;
    try {
        // Only native mutation success authorizes the next stage or directory cleanup.
        if (@unlink($path) !== true || !($directoryCreated = @mkdir($path, 0700) === true)) return null;
        // Do not hand a caller a workspace whose private mode could not be set.
        if (is_link($path) !== false || @chmod($path, 0700) !== true) return null;
        if (pmssPrivateTempDirRealpath($path, $prefix) === null) return null;
        $retained = true;
        return $path;
    } finally {
        if (!$retained) {
            // Only our successful mkdir authorizes non-recursive empty-directory cleanup.
            if ($directoryCreated) @rmdir($path);
            elseif (pmssRegularFilePathIsReadable($path)) @unlink($path);
        }
    }
}

function pmssPrivateTempDirRealpath(string $path, string $prefix, ?callable $logger = null): ?string
{
    $log = $logger ?: 'logMessage';
    if (!pmssPrivateTempPrefixIsSafe($prefix)) { $log('[WARN] Refusing temporary directory cleanup for unsafe prefix'); return null; }
    if (pmssFilesystemPathHasNulByte($path)) { $log('[WARN] Refusing temporary directory cleanup for unsafe path'); return null; }
    $base = pmssPrivateTempBaseDirRealpath(); $real = $path !== '' && is_link($path) === false ? realpath($path) : false;
    // Require canonical text and native directory evidence before recursive removal is authorized.
    if ($base === null || !is_string($real) || $real === '' || pmssFilesystemPathHasNulByte($real)
        || is_dir($real) !== true) { $log('[WARN] Refusing temporary directory cleanup for unresolved path: '.$path); return null; }
    // tempnam() creates direct children; a matching nested name is not our workspace.
    if (dirname($real) !== $base || strpos(basename($real), $prefix) !== 0) { $log('[WARN] Refusing temporary directory cleanup outside PMSS temp scope: '.$real); return null; }
    return $real;
}

/** Remove a PMSS-owned private temporary directory after validating its scope. */
function pmssRemovePrivateTempDir(string $path, string $prefix, string $description, ?callable $logger = null, ?callable $runner = null): int
{
    $real = pmssPrivateTempDirRealpath($path, $prefix, $logger);
    if ($real === null) return 1;
    $command = 'rm -rf '.escapeshellarg($real);
    if ($runner !== null) {
        $rc = $runner($description, $command);
        // A missing or malformed status must not become successful cleanup through an integer cast.
        return is_int($rc) ? $rc : 1;
    }
    if (!function_exists('runStep')) {
        $log = $logger ?: 'logMessage';
        $log('[WARN] Unable to remove private temporary directory; runStep unavailable');
        return 1;
    }
    return runStep($description, $command);
}
