<?php
/** Managed-file convergence and installation diagnostics. @license GPL-3.0-only */

/**
 * Refresh managed file content only when it changed.
 * Returns changed separately from successful convergence through $succeeded.
 */
function pmssRefreshManagedPathFile(string $path, string $contents, string $label, callable $logger, array $options = [], ?bool &$succeeded = null): bool
{
    $succeeded = false;
    $changed = pmssReadRegularFileContents($path) !== $contents;
    if ($changed) {
        $dir = dirname($path);
        if (!pmssDirEnsureExists($dir, (int) ($options['directoryMode'] ?? 0755))) {
            $logger((string) ($options['directoryFailureMessage'] ?? '[WARN] Unable to create '.$label.' directory: '.$dir));
            return false;
        }
        // Keep mode conversion before owner/group conversion, including thrown cast diagnostics.
        $mode = (int) ($options['mode'] ?? 0644);
        if (!pmssWriteManagedPathFile($path, $contents, $label, $logger,
            isset($options['owner']) ? (string) $options['owner'] : null,
            isset($options['group']) ? (string) $options['group'] : null,
            $mode, (string) ($options['writeFailureMessage'] ?? ''))) {
            return false;
        }
    } elseif (!pmssManagedPathIsSafe($path, $label, $logger)) {
        return false;
    }

    // Both convergence outcomes commit their diagnostic and readiness together.
    $message = $options[$changed ? 'successMessage' : 'skipMessage'] ?? '';
    if ($message !== '') $logger((string) $message);
    $succeeded = true;
    return $changed;
}

/** Install with standard messages; return changed separately from successful convergence. */
function pmssInstallManagedPathFile(string $path, string $contents, string $label, callable $logger, array $overrides = [], ?bool &$succeeded = null): bool
{
    return pmssRefreshManagedPathFile($path, $contents, $label, $logger, array_replace([
        'skipMessage' => '[SKIP] '.$label.' already present and up to date', 'directoryFailureMessage' => '[WARN] Unable to create '.$label.' directory: '.dirname($path),
        'writeFailureMessage' => '[WARN] Unable to install '.$label.' at '.$path, 'successMessage' => 'Installed '.$label.' at '.$path,
    ], $overrides), $succeeded);
}

