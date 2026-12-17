<?php
/** Home-array resolution and activity observations. @license GPL-3.0-only */

/** Resolve the md array that backs /home, if /home is mounted directly on md. */
function pmssStorageHealthHomeArrayResolve(?string $mountsPath = null): ?string
{
    $mountsPath = ($mountsPath !== null && $mountsPath !== '') ? $mountsPath : '/proc/mounts';
    if (pmssFilesystemPathHasNulByte($mountsPath)) {
        return null;
    }
    if (!is_array($mounts = @file($mountsPath, FILE_IGNORE_NEW_LINES))) {
        return null;
    }
    // Require text throughout before normalization or selecting an early /home row.
    foreach ($mounts as $line) {
        if (!is_string($line) || pmssFilesystemPathHasNulByte($line)) {
            return null;
        }
    }
    foreach (pmssConfigRows($mounts, 2, []) as $fields) {
        if (str_replace('\\040', ' ', (string) $fields[1]) !== '/home') {
            continue;
        }
        $source = str_replace('\\040', ' ', (string) $fields[0]);
        // A malformed mount source cannot be passed safely to realpath().
        if (pmssFilesystemPathHasNulByte($source)) {
            return null;
        }
        $canonical = @realpath($source);
        // A failed lookup keeps the direct-md fallback; malformed observations cannot name an array.
        if ($canonical !== false && (!is_string($canonical) || pmssFilesystemPathHasNulByte($canonical))) {
            return null;
        }
        // A successful status alone cannot supply a missing or non-text array capture.
        return preg_match('#/(md\d+)$#', $canonical ?: $source, $matches) === 1
            && is_array($matches) && is_string($matches[1] ?? null) ? $matches[1] : null;
    }
    return null;
}

/**
 * Read current activity for the md array backing /home.
 *
 * @param array<int, array<string,mixed>>|null $raidEntries
 * @return array<string,mixed>|null
 */
function pmssStorageHealthHomeRaidActivity(?string $mountsPath = null, ?array $raidEntries = null): ?array
{
    $homeArray = pmssStorageHealthHomeArrayResolve($mountsPath);
    if ($homeArray === null) {
        return null;
    }

    $degradedNotice = null;
    foreach ($raidEntries ?? pmssStorageHealthSnapshotRaid(date('c')) as $entry) {
        // Supplied snapshots cannot select an array through container or object coercion.
        if (!is_array($entry) || !is_string($entry['array'] ?? null) || $entry['array'] !== $homeArray) {
            continue;
        }
        $activityLine = $entry['resync'] ?? '';
        // Unusable activity cannot hide an independently observed degraded flag.
        $activityLine = is_string($activityLine) && strpos($activityLine, "\0") === false ? trim($activityLine) : '';
        $summary = pmssStorageHealthRaidActivitySummaryParse($activityLine);
        if ($summary['operation'] !== '') {
            return $summary + ['array' => $homeArray];
        }
        if (in_array('degraded', (array) ($entry['flags'] ?? []), true)) {
            $degradedNotice = ['array' => $homeArray, 'flags' => ['degraded']];
        }
    }
    return $degradedNotice;
}
