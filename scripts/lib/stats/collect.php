<?php
/**
 * Data collection for per-account terminal stats.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/quota.php';
pmssRequireRelativeFiles(__DIR__, ['cgroup.php', 'rtorrent.php', '../traffic/storage.php']);

/**
 * Build a complete user-scoped stats payload for text or JSON rendering.
 *
 * @param array<string, string> $overrides
 * @return array<string, mixed>
 */
function pmssStatsCollect(array $overrides = [], ?callable $rtorrentCaller = null): array
{
    $context = pmssStatsResolveContext($overrides);
    $home = $context['home'];
    $config = (new UserConfigStore($context['config_dir']))->get($context['user']);
    $config = is_array($config) ? $config : [];
    $quota = pmssStatsReadQuotaSnapshot($home);
    $traffic = pmssReadSerializedArrayFile($home.'/.trafficData') ?: [];
    $trafficIngress = pmssReadSerializedArrayFile($home.'/.trafficDataIngress') ?: [];
    $resource = pmssReadSerializedArrayFile($home.'/.resourceData') ?: [];
    $trafficLimitState = pmssTrafficLimitStateRead($home.'/.trafficLimit', $home.'/.bonusTraffic');
    $cgroup = pmssStatsReadCgroupStats($context['cgroup_dir']);
    $uptimeSeconds = null;
    $uptimeRaw = pmssReadRegularFileContents('/proc/uptime');
    if (is_string($uptimeRaw) && preg_match('/^(\d+(?:\.\d+)?)/', trim($uptimeRaw), $matches) === 1) $uptimeSeconds = (int) floor((float) $matches[1]);

    $rtorrent = pmssStatsReadRtorrentStats($rtorrentCaller ?: 'rtorrentScgiCall', $context['socket_path']);
    $diskLimitBytes = $quota['soft_bytes'];
    if ($diskLimitBytes === null && is_numeric($config['quota'] ?? null)) $diskLimitBytes = ((float) $config['quota']) * 1024 * 1024 * 1024;
    // Serialized arrays can retain object placeholders where the memory metric belongs.
    $memoryCurrentBytes = is_array($resource['memory'] ?? null) && is_numeric($resource['memory']['current'] ?? null)
        ? (float) $resource['memory']['current']
        : (is_int($cgroup['memory_current'] ?? null) ? (float) $cgroup['memory_current'] : null);
    $memoryLimitBytes = is_numeric($config['ramMiB'] ?? null) ? ((float) $config['ramMiB']) * 1024 * 1024 : (is_int($cgroup['memory_limit'] ?? null) ? (float) $cgroup['memory_limit'] : null);
    $trafficLimitMiB = $trafficLimitState['effectiveLimitGiB'] > 0 ? $trafficLimitState['effectiveLimitGiB'] * 1024.0 : null;
    $trafficUsedMiB = pmssTrafficRawMonthMiB($traffic);

    return [
        'context' => $context,
        'product' => (string) ($config['product'] ?? 'PMSS'),
        'pmss_version' => getPmssVersion($context['version_file']),
        'uptime_seconds' => $uptimeSeconds,
        'quota' => $quota,
        'disk' => [
            'used_bytes' => $quota['used_bytes'], 'limit_bytes' => $diskLimitBytes,
            'used_text' => (string) $quota['used_text'],
            'limit_text' => $diskLimitBytes !== null ? pmssFormatBytes((float) $diskLimitBytes) : (string) $quota['soft_text'],
            'percent' => pmssStatsPercent($quota['used_bytes'], $diskLimitBytes),
        ],
        'memory' => ['current_bytes' => $memoryCurrentBytes, 'limit_bytes' => $memoryLimitBytes, 'percent' => pmssStatsPercent($memoryCurrentBytes, $memoryLimitBytes)],
        'traffic' => [
            'upload_month_mib' => $trafficUsedMiB,
            'download_month_mib' => pmssTrafficRawMonthMiB($trafficIngress),
            'limit_mib' => $trafficLimitMiB,
            'bonus_gib' => $trafficLimitState['bonusGiB'],
            'percent' => pmssStatsPercent($trafficUsedMiB, $trafficLimitMiB),
        ],
        'resource' => $resource,
        'cgroup' => $cgroup,
        'rtorrent' => $rtorrent,
    ];
}
