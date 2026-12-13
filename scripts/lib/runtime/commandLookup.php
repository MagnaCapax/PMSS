<?php
/** Checked executable discovery; loaded by environment.php. @license GPL-3.0-only */

// Consume the entire token: $ also matches before a final newline in a raw process name.
function pmssCommandBinaryNameIsSafe(string $binary): bool { return preg_match('/^[A-Za-z0-9._+-]+\z/', $binary) === 1; }
function pmssCommandPathCandidateIsSafe(string $path): bool { return strpos($path, '/') === 0 && strpbrk($path, "\0\r\n") === false; }

function pmssCommandPath(string $binary): string
{
    // trim() removes edge NULs; reject them before they can name another binary.
    if (pmssFilesystemPathHasNulByte($binary)) return '';
    $binary = trim($binary);
    if (!pmssCommandBinaryNameIsSafe($binary)) return '';
    $resolved = @shell_exec('command -v '.escapeshellarg($binary).' 2>/dev/null');
    // Reject raw NUL bytes before trim() can turn malformed output into a valid path.
    if (!is_string($resolved) || pmssFilesystemPathHasNulByte($resolved)) return '';
    $path = trim($resolved);
    // Only native executable evidence may authorize returning a command path.
    return pmssCommandPathCandidateIsSafe($path) && is_executable($path) === true ? $path : '';
}
