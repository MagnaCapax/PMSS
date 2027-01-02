<?php
/** Account integrity source collection and bounded ownership-summary decoding. @license GPL-3.0-only */

require_once __DIR__.'/logs.php';

/** Add $n to one counter of an account in a map. */
function pmssAccountIntegrityBump(array &$map, string $name, string $key, int $n): void
{
    if ($n > 0) $map[$name][$key] = ($map[$name][$key] ?? 0) + $n;
}

/**
 * Per-account start-failure counts from the per-user logs and the shared service logs.
 *
 * @return array{accounts:array<string,array<string,int>>,partial:array<int,string>}
 */
function pmssAccountIntegrityScanServiceLogs(array $o, int $cutoff, callable $expired): array
{
    $accounts = [];
    $partial = [];
    $files = is_dir($o['user_log_dir']) ? (glob($o['user_log_dir'].'/*.log') ?: []) : [];
    if ($files === []) $partial[] = 'users-logs';
    foreach ($files as $file) {
        if ($expired()) return ['accounts' => $accounts, 'partial' => array_merge($partial, ['users-logs', 'shared-logs', 'time-budget'])];
        if ((int) @filemtime($file) < $cutoff) continue;   // not written inside the window: nothing to count, nothing to read
        $read = pmssAccountIntegrityTailRead($file, PMSS_ACCOUNT_INTEGRITY_USER_LOG_TAIL_BYTES);
        if ($read === null) continue;
        $first = $read['truncated'] ? pmssAccountIntegrityFirstStamp($read['text']) : null;
        if ($first !== null && $first > $cutoff) $partial[] = 'users-logs';
        $account = basename($file, '.log');
        foreach (pmssAccountIntegrityUserLogCounts($account, $read['text'], $cutoff) as $key => $n) {
            pmssAccountIntegrityBump($accounts, $account, $key, $n);
        }
    }
    $seen = 0;
    foreach ($o['shared_logs'] as $name) {
        if ($expired()) return ['accounts' => $accounts, 'partial' => array_merge($partial, ['shared-logs', 'time-budget'])];
        $read = pmssAccountIntegrityTailRead($o['shared_log_dir'].'/'.$name.'.log', PMSS_ACCOUNT_INTEGRITY_SHARED_LOG_TAIL_BYTES);
        if ($read === null) continue;
        $seen++;
        foreach (pmssAccountIntegritySharedLogCounts($read['text'], $cutoff, $read['mtime'] >= $cutoff) as $account => $counts) {
            foreach ($counts as $key => $n) pmssAccountIntegrityBump($accounts, (string) $account, $key, $n);
        }
    }
    if ($seen === 0) $partial[] = 'shared-logs';
    return ['accounts' => $accounts, 'partial' => array_values(array_unique($partial))];
}

/**
 * FAILED SU counts per target from auth.log and its newest plain rotation.
 *
 * @return array{targets:array<string,int>,partial:array<int,string>}
 */
function pmssAccountIntegrityScanAuth(array $o, int $cutoff, callable $expired): array
{
    $targets = [];
    $partial = [];
    foreach (array_values($o['auth_logs']) as $i => $file) {
        if ($expired()) return ['targets' => $targets, 'partial' => ['auth.log', 'time-budget']];
        if (substr($file, -3) === '.gz') continue;   // compressed rotations are not read
        $read = pmssAccountIntegrityTailRead($file, PMSS_ACCOUNT_INTEGRITY_AUTH_LOG_TAIL_BYTES);
        if ($read === null) {
            if ($i === 0) $partial[] = 'auth.log';   // the live log must be readable; a missing rotation is normal
            continue;
        }
        foreach (pmssAccountIntegrityAuthFailures($read['text'], $cutoff, (int) $o['now']) as $target => $n) {
            $targets[(string) $target] = ($targets[(string) $target] ?? 0) + $n;
        }
        $first = $read['truncated'] ? pmssAccountIntegrityAuthFirstStamp($read['text'], (int) $o['now']) : null;
        if ($first !== null && $first > $cutoff) $partial[] = 'auth.log';
    }
    return ['targets' => $targets, 'partial' => array_values(array_unique($partial))];
}

/**
 * Optional ownership-scan and file-watch summaries: null when absent, else mtime and bounded decoded content.
 *
 * @return array{found:bool,value:?array}
 */
function pmssAccountIntegrityOwnershipScan(string $path): array
{
    if (is_link($path) || !is_file($path)) return ['found' => false, 'value' => null];
    $read = pmssAccountIntegrityTailRead($path, PMSS_ACCOUNT_INTEGRITY_OWNERSHIP_MAX_BYTES + 1);
    if ($read === null) return ['found' => true, 'value' => null];
    $summary = $read['truncated'] || strlen($read['text']) > PMSS_ACCOUNT_INTEGRITY_OWNERSHIP_MAX_BYTES
        ? ['error' => 'too_large'] : json_decode($read['text'], true);
    return ['found' => true, 'value' => ['mtime' => $read['mtime'], 'summary' => is_array($summary) ? $summary : ['error' => 'not_json']]];
}
