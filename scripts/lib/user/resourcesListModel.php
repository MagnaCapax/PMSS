<?php
/** Configured resource entry projection and its systemd/traffic dependencies.
 * @license GPL-3.0-only
 */
require_once dirname(__DIR__).'/runtime.php';
pmssRequireRelativeFiles(__DIR__, ['../systemdSliceProperties.php', 'quotaFilesPerGiB.php', 'selection.php', 'traffic.php', 'trafficLimit.php', 'userConfigStore.php']);

/**
 * Compute quota- and suspension-derived fields from stored user config.
 *
 * @return array{disk_quota_gib:?int,disk_burst_gib:?int,inode_quota:?int,inode_burst:?int,suspended:bool}
 */
function pmssUserResourcesListQuotaState(?array $userConfig, bool $suspended): array
{
    $diskQuotaGiB = pmssNumericInt($userConfig['quota'] ?? null);
    // The enforced limits (ADR 0342): the same helper userApplyDiskQuota() uses.
    $inodeLimits = $diskQuotaGiB !== null && $diskQuotaGiB > 0 ? pmssQuotaFilesLimit($diskQuotaGiB) : null;
    return [
        'disk_quota_gib' => $diskQuotaGiB,
        // Explicit zero bursts survive; only missing/invalid values derive from the quota.
        'disk_burst_gib' => pmssNumericInt($userConfig['quotaBurst'] ?? null)
            ?? ($diskQuotaGiB === null ? null : (int) round($diskQuotaGiB * 1.25)),
        'inode_quota' => $inodeLimits['soft'] ?? null,
        'inode_burst' => $inodeLimits['hard'] ?? null,
        'suspended' => $suspended || (bool) ($userConfig['suspended'] ?? false),
    ];
}

/** Build one resource entry from systemd properties and local PMSS state. */
function pmssUserResourcesListEntryBuild(string $user, array $info, array $props, ?array $userConfig): array
{
    $quotaState = pmssUserResourcesListQuotaState($userConfig, is_dir("/home/{$user}/www-disabled"));
    $entry = ['user' => $user, 'uid' => $info['uid']];
    // Keep decoder policy and field order together; CPU quota consumes the complete snapshot.
    foreach ([
        'memory_high' => ['MemoryHigh', 'pmssSystemdPropertyTrailingInt'], 'memory_max' => ['MemoryMax', 'pmssSystemdPropertyTrailingInt'],
        'cpu_weight' => ['CPUWeight', 'pmssNumericInt'], 'cpu_quota_percent' => [null, 'pmssSystemdCpuQuotaPercent'],
        'io_weight' => ['IOWeight', 'pmssNumericInt'],
        'io_read_bandwidth' => ['IOReadBandwidthMax', 'pmssSystemdPropertyTrailingInt'], 'io_write_bandwidth' => ['IOWriteBandwidthMax', 'pmssSystemdPropertyTrailingInt'],
        'io_read_iops' => ['IOReadIOPSMax', 'pmssSystemdPropertyTrailingInt'], 'io_write_iops' => ['IOWriteIOPSMax', 'pmssSystemdPropertyTrailingInt'],
    ] as $field => [$property, $decode]) $entry[$field] = $decode($property === null ? $props : $props[$property]);
    return $entry + array_diff_key($quotaState, ['suspended' => true]) + [
        'network_limit_gib' => (($trafficLimitGiB = pmssTrafficLimitReadGiBFile(pmssIntegerSettingRuntimeUserPath('trafficLimits', $user))) > 0) ? $trafficLimitGiB : null,
        'network_used_gib' => round(pmssReadUserTrafficMonth(pmssTrafficStatsPath($user)) / 1024, 1),
        'process_max' => pmssSystemdPropertyTrailingInt($props['TasksMax']),
        'suspended' => $quotaState['suspended'],
    ];
}
