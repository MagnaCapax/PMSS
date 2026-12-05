<?php
/**
 * Live stats: 24 h ring buffers of node totals and one user's own samples.
 *
 * Per-user values come from the newest line of logs PMSS already writes
 * (resourceLog, trafficLog, trafficIngressLog), so no counter is read twice.
 * Only the node totals (/proc) are new. ADR 0126.
 *
 * @license GPL-3.0-only
 * @author  PMSS Team
 */

require_once __DIR__.'/runtime.php';
require_once __DIR__.'/resources/logCodec.php';

const PMSS_LIVESTATS_SLOTS = 288;     // 24 h at one sample per five minutes
const PMSS_LIVESTATS_MAX_LINE_AGE = 420;

/** Directional capacity in Mbit/s; shaping limits egress only, and zero means unknown. */
function pmssLiveStatsNetworkCapacity(int $detected, int $configured): array
{
    $detected = max(0, $detected);
    $configured = max(0, $configured);
    return ['tx_capacity' => $configured > 0 ? ($detected > 0 ? min($detected, $configured) : $configured) : $detected,
        'rx_capacity' => $detected];
}

/** One node counter snapshot from /proc/stat, /proc/meminfo and /proc/net/dev text. */
function pmssLiveStatsNodeCountersParse(string $stat, string $meminfo, string $netDev, string $iface): ?array
{
    // Validate whole observations before regexes can retain only a plausible prefix.
    foreach ([$stat, $meminfo, $netDev, $iface] as $raw) {
        if (pmssFilesystemPathHasNulByte($raw)) return null;
    }
    // Match complete rows: suffixes and line breaks cannot certify a numeric prefix.
    if (!preg_match('/^cpu[ \t]+(\d+(?:[ \t]+\d+){3,9})(?:[ \t]+\d+)*[ \t]*\r?$/m', $stat, $cpu)
        || !preg_match('/^MemTotal:[ \t]+(\d+) kB[ \t]*\r?$/m', $meminfo, $mt)
        || !preg_match('/^MemAvailable:[ \t]+(\d+) kB[ \t]*\r?$/m', $meminfo, $ma)) return null;
    // guest fields are already inside user/nice: only the first eight count.
    $j = array_pad(array_slice(pmssConfigLineColumns($cpu[1], 0, []), 0, 8), 8, '0');
    $total = 0;
    foreach ($j as $index => $raw) {
        $j[$index] = pmssUnsignedDecimalIntParse($raw);
        // Individually valid counters can still overflow their aggregate.
        if (($total = pmssIntAdd($total, $j[$index])) === null) return null;
    }
    if (!preg_match('/^[ \t]*'.preg_quote($iface, '/').':[ \t]*(\d+)(?:[ \t]+\d+){7}[ \t]+(\d+)(?:[ \t]+\d+)*[ \t]*\r?$/m', $netDev, $n)) return null;
    $counters = pmssUnsignedDecimalIntFieldsParse([$mt[1], $ma[1], $n[1], $n[2]]);
    if ($counters === null) return null;
    [$memoryTotal, $memoryAvailable, $rx, $tx] = $counters;
    // Keep KiB-to-byte arithmetic representable as integers as well.
    if ($memoryTotal > intdiv(PHP_INT_MAX, 1024) || $memoryAvailable > intdiv(PHP_INT_MAX, 1024)) return null;
    return ['busy' => $total - $j[3] - $j[4], 'total' => $total, 'mem_total' => $memoryTotal * 1024,
        'mem_used' => ($memoryTotal - $memoryAvailable) * 1024, 'rx' => $rx, 'tx' => $tx, 'steal' => $j[7]];
}

/** Delta of two snapshots as one ring sample; null for resets or implausible intervals. */
function pmssLiveStatsNodeSample(array $prev, array $cur, int $now): ?array
{
    // Persisted JSON must not authorize arithmetic through scalar coercion.
    if (!isset($prev['time']) || !is_int($prev['time']) || $prev['time'] < 0 || $now < $prev['time']) return null;
    $dt = $now - $prev['time'];
    if ($dt < 30 || $dt > 1800) return null;
    foreach (['busy', 'total', 'rx', 'tx'] as $k) {
        if (!isset($prev[$k], $cur[$k]) || !is_int($prev[$k]) || !is_int($cur[$k])
            || $prev[$k] < 0 || $cur[$k] < $prev[$k]) return null;
    }
    // Memory is copied, not differenced; retain signed mem_used from proc parsing.
    foreach (['mem_used', 'mem_total'] as $k) {
        if (!isset($cur[$k]) || !is_int($cur[$k])) return null;
    }
    if ($cur['mem_total'] < 0) return null;
    $sample = ['t' => $now, 'dt' => $dt, 'cb' => round(($cur['busy'] - $prev['busy']) / 100, 2),
        'ct' => round(($cur['total'] - $prev['total']) / 100, 2), 'mu' => $cur['mem_used'], 'mt' => $cur['mem_total'],
        'tx' => $cur['tx'] - $prev['tx'], 'rx' => $cur['rx'] - $prev['rx']];
    // cs = CPU-seconds the hypervisor took from this VM (steal, already inside cb). Optional: absent until both
    // snapshots carry the counter, so the first sample after an update has none.
    if (isset($prev['steal'], $cur['steal']) && is_int($prev['steal']) && is_int($cur['steal'])
        && $prev['steal'] >= 0 && $cur['steal'] >= $prev['steal']) $sample['cs'] = round(($cur['steal'] - $prev['steal']) / 100, 2);
    return $sample;
}

/** Last line of a regular, non-symlink file; read failures or non-true closure return null. */
function pmssLiveStatsLastLine(string $path): ?string
{
    if ($path === '' || pmssFilesystemPathHasNulByte($path) || is_link($path) || !is_file($path)) return null;
    if (($h = pmssRegularFileOpenVerified($path)) === false) return null;
    try {
        // Rotation can replace the pathname; position using only the verified open inode.
        $metadata = @fstat($h);
        $size = is_array($metadata) ? ($metadata['size'] ?? null) : null;
        if (!is_int($size) || $size < 0 || fseek($h, max(0, $size - 1024)) !== 0) return null;
        // Keep the tail bounded even if the log grows after the size check.
        $tail = stream_get_contents($h, 1024);
        // Only acquired text can supply lines; malformed observations keep the unavailable result.
        if (!is_string($tail)) return null;
    } finally {
        $closed = fclose($h);
    }
    if ($closed !== true) return null;
    // A line still being appended has no newline yet: ignore it rather than parse half a number.
    if ($tail !== '' && substr($tail, -1) !== "\n") $tail = ($pos = strrpos($tail, "\n")) === false ? '' : substr($tail, 0, $pos + 1);
    $lines = pmssNonEmptyStrings(explode("\n", $tail));
    return $lines === [] ? null : end($lines);
}

/** Bytes of a "Y-m-d H:i:s: <bytes>" traffic-log line that is fresh and newer than $since, else 0. */
function pmssLiveStatsTraffic(?string $line, int $now, int $since = 0): int
{
    // trim() removes edge NUL bytes, so reject corruption before normalization.
    if ($line === null || pmssFilesystemPathHasNulByte($line)
        || !preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d): (\d+)$/', trim($line), $m)) return 0;
    $at = strtotime($m[1]);
    return $at !== false && $at > $since && $now - $at <= PMSS_LIVESTATS_MAX_LINE_AGE
        ? (pmssUnsignedDecimalIntParse($m[2]) ?? 0) : 0;
}

/**
 * One user's ring sample from the existing per-user logs under $logRoot.
 * $since is the previous sample's time: a log line at or before it was already
 * counted then, so an early or repeated run never counts the same delta twice.
 */
function pmssLiveStatsUserSample(string $user, int $now, string $logRoot = '/var/log/pmss', int $since = 0): array
{
    $line = pmssLiveStatsLastLine($logRoot.'/resources/'.$user);
    $r = $line === null ? false : pmssResourceLogLineParse($line);
    $fresh = is_array($r) && $r['timestamp'] > $since && $now - $r['timestamp'] <= PMSS_LIVESTATS_MAX_LINE_AGE;
    return ['t' => $now, 'cpu' => $fresh ? round($r['cpu'] / 1e9, 2) : 0.0, 'mem' => $fresh ? (int) $r['memory'] : 0,
        'tx' => pmssLiveStatsTraffic(pmssLiveStatsLastLine($logRoot.'/traffic/'.$user), $now, $since),
        'rx' => pmssLiveStatsTraffic(pmssLiveStatsLastLine($logRoot.'/traffic-ingress/'.$user), $now, $since)];
}

/** Samples of a ring file; unreadable or malformed input yields []. */
function pmssLiveStatsRingRead(string $path): array
{
    // Refuse malformed paths before filesystem calls can warn or throw.
    if ($path === '' || pmssFilesystemPathHasNulByte($path)) return [];
    $d = is_link($path) || !is_file($path) ? null : @file_get_contents($path);
    // Do not turn failed or malformed reads into JSON through scalar or object conversion.
    $d = is_string($d) ? pmssJsonDecodeAssoc($d) : null;
    return is_array($d['samples'] ?? null) ? $d['samples'] : [];
}

/** Append a sample, drop equal/future slots (clock stepped back), keep the newest slots; returns the JSON document. */
function pmssLiveStatsRingEncode(array $samples, array $sample, int $slots = PMSS_LIVESTATS_SLOTS): string
{
    $kept = array_values(array_filter($samples, static function ($s) use ($sample) { return is_array($s) && isset($s['t']) && $s['t'] < $sample['t']; }));
    $kept[] = $sample;
    return json_encode(['v' => 1, 'samples' => array_slice($kept, -$slots)], JSON_UNESCAPED_SLASHES)."\n";
}
