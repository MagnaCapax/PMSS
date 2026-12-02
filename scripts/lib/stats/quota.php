<?php
require_once __DIR__.'/../quotaSnapshot.php';

/**
 * Read the quota snapshot written into the user home directory.
 *
 * @return array<string, mixed>
 * @license GPL-3.0-only
 */
function pmssStatsReadQuotaSnapshot(string $home, ?string $path = null): array
{
    $result = ['path' => $path ?? rtrim($home, '/').'/.quota', 'raw' => '', 'used_text' => 'n/a', 'soft_text' => 'n/a', 'hard_text' => 'n/a', 'used_bytes' => null, 'soft_bytes' => null, 'hard_bytes' => null];
    $raw = pmssReadRegularFileContents($result['path']);
    if ($raw === null || trim($raw) === '') return $result;
    $result['raw'] = $raw;

    if (($columns = pmssQuotaSnapshotDataRows($raw, '/dev/')[0] ?? null) !== null) {
        foreach (['used' => 1, 'soft' => 2, 'hard' => 3] as $key => $column) {
            $result[$key.'_text'] = $columns[$column];
            $result[$key.'_bytes'] = pmssParseSizeToBytes($columns[$column]);
        }
    }
    return $result;
}

/** Keep unavailable or overflowing percentages on the nullable metric path. */
function pmssStatsPercent(?float $used, ?float $limit): ?float
{
    if ($used === null || $limit === null || !is_finite($used) || !is_finite($limit) || $limit <= 0.0) return null;
    $percent = ($used / $limit) * 100.0;
    return is_finite($percent) ? $percent : null;
}
