<?php
/** Customer-readable mount and RAID observations; loaded by storageHealthNotice.php. */

if (!function_exists('pmssStorageHealthHomeArrayResolve')) {
    /** Resolve which md array backs /home via /proc/mounts. Returns 'mdN' or null. */
    function pmssStorageHealthHomeArrayResolve(?string $mountsPath = null): ?string
    {
        $mountsPath = ($mountsPath !== null && $mountsPath !== '') ? $mountsPath : '/proc/mounts';
        // Reject corrupt paths before PHP's version-dependent filesystem handling.
        if (strpos($mountsPath, "\0") !== false) {
            return null;
        }
        if (!is_array($mounts = @file($mountsPath, FILE_IGNORE_NEW_LINES))) {
            return null;
        }
        // Validate the whole observation before an early /home row can select an array.
        foreach ($mounts as $line) {
            if (!is_string($line) || strpos($line, "\0") !== false) {
                return null;
            }
        }
        foreach ($mounts as $line) {
            $fields = preg_split('/\s+/', trim($line));
            if (!is_array($fields) || count($fields) < 2 || str_replace('\\040', ' ', (string) $fields[1]) !== '/home') {
                continue;
            }
            $mountSource = str_replace('\\040', ' ', (string) $fields[0]);
            $canonical = @realpath($mountSource);
            // Only a failed lookup permits fallback; malformed evidence cannot name an array.
            if ($canonical !== false && (!is_string($canonical) || strpos($canonical, "\0") !== false)) {
                return null;
            }
            $resolvedPath = $canonical ?: $mountSource;
            return preg_match('#/(md\d+)$#', $resolvedPath, $matches) === 1 ? $matches[1] : null;
        }
        return null;
    }
}

if (!function_exists('pmssStorageHealthSnapshotRaid')) {
    /** Read mdadm array status from /proc/mdstat (world-readable). */
    function pmssStorageHealthSnapshotRaid(string $timestamp): array
    {
        $mdstat = pmssCustomerFileRead('/proc/mdstat', true);
        if (!is_string($mdstat)) {
            return [];
        }
        $entries = [];
        foreach (preg_split('/\r?\n/', $mdstat) as $line) {
            $trimmed = trim($line);
            if (preg_match('/^(md\d+)\s*:\s*(\w+)\s+(raid\d+)\s+(.*)$/', $trimmed, $matches)) {
                $entry = [
                    'timestamp' => $timestamp,
                    'kind' => 'raid',
                    'array' => $matches[1],
                    'level' => $matches[3],
                    'state' => $matches[2],
                    'detail' => $matches[4],
                    'ok' => true,
                    'severity' => 'ok',
                    'flags' => [],
                ];
                if (
                    preg_match('/\[(\d+)\/(\d+)\]\s*\[([U_]+)\]/', $entry['detail'], $detailMatches)
                    && (strpos($detailMatches[3], '_') !== false || (int) $detailMatches[1] !== (int) $detailMatches[2])
                ) {
                    $entry['severity'] = 'fail';
                    $entry['ok'] = false;
                    $entry['flags'][] = 'degraded';
                }
                $entries[] = $entry;
                continue;
            }
            if (!empty($entries) && preg_match('/\[(\d+)\/(\d+)\]\s*\[([U_]+)\]/', $line, $summaryMatches) === 1
                && (strpos($summaryMatches[3], '_') !== false || (int) $summaryMatches[1] !== (int) $summaryMatches[2])) {
                // Real /proc/mdstat prints the member summary on the blocks
                // line below the array line, not in the array detail.
                $lastIndex = count($entries) - 1;
                $entries[$lastIndex]['severity'] = 'fail';
                $entries[$lastIndex]['ok'] = false;
                if (!in_array('degraded', $entries[$lastIndex]['flags'], true)) $entries[$lastIndex]['flags'][] = 'degraded';
            }
            if (!empty($entries) && preg_match('/\b(check|resync|recovery|reshape)\b/', $line, $operationMatches) === 1) {
                $lastIndex = count($entries) - 1;
                if ((string) $entries[$lastIndex]['severity'] === 'ok') {
                    $entries[$lastIndex]['severity'] = 'warn';
                }
                $entries[$lastIndex]['ok'] = false;
                $entries[$lastIndex]['flags'][] = 'rebuild_in_progress';
                $entries[$lastIndex]['operation'] = $operationMatches[1];
                $entries[$lastIndex]['resync'] = $trimmed;
            }
        }
        return $entries;
    }
}

if (!function_exists('pmssStorageHealthHomeRaidActivity')) {
    /**
     * Read current activity for the md array backing /home.
     * @return array<string,mixed>|null
     */
    function pmssStorageHealthHomeRaidActivity(?string $mountsPath = null, ?array $raidEntries = null): ?array
    {
        $homeArray = pmssStorageHealthHomeArrayResolve($mountsPath);
        if ($homeArray === null) {
            return null;
        }
        $raidEntries = $raidEntries ?? pmssStorageHealthSnapshotRaid(date('c'));
        $degradedNotice = null;
        foreach ($raidEntries as $entry) {
            // Supplied snapshots cannot select an array through container or object coercion.
            if (!is_array($entry) || !is_string($entry['array'] ?? null) || $entry['array'] !== $homeArray) {
                continue;
            }
            $activityLine = $entry['resync'] ?? '';
            // Unusable activity cannot hide an independently observed degraded flag.
            $activityLine = is_string($activityLine) && strpos($activityLine, "\0") === false ? trim($activityLine) : '';
            if ($activityLine !== '') {
                $summary = pmssStorageHealthRaidActivitySummaryParse($activityLine);
                if ($summary['operation'] !== '') {
                    return $summary + ['array' => $homeArray];
                }
            }
            if (in_array('degraded', (array) ($entry['flags'] ?? []), true)) {
                $degradedNotice = [
                    'array' => $homeArray,
                    'flags' => ['degraded'],
                ];
            }
        }
        return $degradedNotice;
    }
}

