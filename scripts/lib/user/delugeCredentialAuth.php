<?php
/** Deluge auth-file paths and bounded localclient credential editing. @license GPL-3.0-only */

/** Resolve the Deluge auth file for a user. */
function pmssDelugeAuthPath(string $username): string
{
    return dirname(pmssDelugeConfigPath($username)).'/auth';
}

/** Read the first valid localclient credential through the bounded verified reader. */
function pmssDelugeAuthLocalclientPasswordRead(string $authPath): string
{
    $content = pmssReadRegularFileContentsVerified($authPath, null, 65536);
    if ($content === null || $content === '') {
        return '';
    }

    return preg_match('/^localclient:([^:\r\n]+):[0-9]+\r?$/m', $content, $matches) === 1
        ? $matches[1]
        : '';
}

/** Write or replace the first localclient password without dropping other auth entries. */
function pmssDelugeAuthWriteLocalclientPassword(string $authPath, string $password, ?string $owner = null): bool
{
    if ($password === '' || strpos($password, ':') !== false || preg_match('/[\r\n]/', $password) === 1) {
        return false;
    }
    if (!pmssUserFilePathIsSafe($authPath)) {
        return false;
    }
    $existing = @lstat($authPath);
    if ($owner !== null && is_array($existing) && !pmssUserFileStatIsSingleRegular($existing)) {
        return false;
    }

    $content = pmssReadRegularFileContentsVerified($authPath, null, 65536);
    // A refused existing file is not an empty auth file; keep all its users.
    if ($content === null && ($existing !== false || pmssPathExistsOrLink($authPath))) return false;
    $lines = $content !== null ? explode("\n", rtrim($content, "\r\n")) : [];

    // Append and replacement share one assignment; later duplicate records retain their bytes.
    $localclientIndex = count($lines);
    foreach ($lines as $index => $line) {
        if (preg_match('/^localclient:[^:\r\n]*:[0-9]+\r?$/', $line) === 1) {
            $localclientIndex = $index;
            break;
        }
    }
    $lines[$localclientIndex] = 'localclient:'.$password.':10';

    $content = implode("\n", $lines)."\n";
    return $owner !== null
        ? pmssWriteUserFile($authPath, $content, $owner, 0600)
        : pmssAtomicWriteFile($authPath, $content, 0600);
}
