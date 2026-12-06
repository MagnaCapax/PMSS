<?php
/**
 * Free Bonus Disk percent -> per-user CPU priority (systemd CPUWeight).
 *
 * The provisioning backend records the account's applied bonus percent (bonusPercent in the root
 * store) through writeHomeMarker.php. cgroupBfqWeightApply.php raises disk priority from it;
 * cgroupBonusCpuWeightApply.php raises CPU priority the same way. The account never drops below
 * the CPU weight its plan (plus bought extras) gives it.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/policy.php';
require_once __DIR__.'/ResourceSizing.php';

const PMSS_CPU_WEIGHT_MAX = 10000; // systemd CPUWeight upper bound.

/** The CPU weight userConfig gives the account: explicit CPUWeight, else the RAM-derived default. */
function pmssBonusCpuBaseWeight(array $config): ?int
{
    if (($weight = pmssCgroupPolicyPositiveIntSetting($config['CPUWeight'] ?? null)) !== null) {
        return min(PMSS_CPU_WEIGHT_MAX, $weight);
    }
    $ramMiB = pmssNumericInt($config['ramMiB'] ?? null) ?? 0;
    if ($ramMiB <= 0) {
        return null;
    }
    // userConfig passes ramMiB as --memory-high; Manager floors it at 250 MiB before deriving the weight.
    return \PMSS\Cgroup\ResourceSizing::calculateWeightFromMemory(max(250, $ramMiB));
}

/** Raise a base CPU weight by a bonus percent; never below the base, never above systemd's maximum. */
function pmssCpuApplyBonusWeight(int $baseWeight, int $bonusPct, int $max = PMSS_CPU_WEIGHT_MAX): int
{
    $base = max(1, $baseWeight);
    $boosted = (int) round($base * (1 + max(0, $bonusPct) / 100));
    return max($base, min($max, $boosted));
}

/**
 * Parse `systemctl show -p ActiveState -p CPUWeight` output.
 *
 * @return array{active:bool,weight:?int}|null null when the output is not systemctl show output
 */
function pmssBonusCpuSliceStateParse(string $output): ?array
{
    // Ignored or superseded properties cannot hide corrupt evidence before a slice write.
    if (pmssFilesystemPathHasNulByte($output)) return null;
    $props = iterator_to_array(pmssConfigAssignments(pmssTextLines($output)));
    if (!array_key_exists('ActiveState', $props)) return null;
    $weight = $props['CPUWeight'] ?? '';
    return ['active' => $props['ActiveState'] === 'active',
        'weight' => preg_match('/^[0-9]{1,5}$/', $weight) === 1 ? (int) $weight : null];
}
