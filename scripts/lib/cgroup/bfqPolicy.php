<?php
/** BFQ weight sizing, bonus policy and kernel-value decoding. @license GPL-3.0-only */
require_once dirname(__DIR__).'/runtime.php';

const PMSS_BFQ_KERNEL_MAX = 1000;
const PMSS_BFQ_FALLBACK_MAX_BONUS_PERCENT = 300;
const PMSS_BFQ_FALLBACK_BASE_MAX = 250;
const PMSS_BFQ_FALLBACK_REFERENCE_MEMORY_MIB = 131072; // 128 GiB.
const PMSS_BFQ_FALLBACK_COEFFICIENT = 0.690533966002; // 250 / sqrt(131072).

/**
 * Derive a bonus-headroom bfq.weight base from a memory baseline.
 *
 * The default curve maps 128 GiB to 250 so the documented 300% bonus
 * multiplier can reach, but not exceed, the kernel bfq.weight cap of 1000.
 * This is the cgroup-v1 direct BFQ kernel fallback curve; systemd slice
 * MemoryHigh-derived CPU defaults remain separate.
 */
function pmssBfqFormulaWeight(
    int $memoryMiB,
    float $coefficient = PMSS_BFQ_FALLBACK_COEFFICIENT,
    int $customerMax = PMSS_BFQ_FALLBACK_BASE_MAX
): int
{
    if ($memoryMiB <= 0) {
        return 1;
    }
    return max(1, min(max(1, $customerMax), (int) round($coefficient * sqrt($memoryMiB))));
}

/**
 * Free Bonus Disk percent from the account's root store record, or 0 (ADR 0213).
 *
 * The one reader of the bonus for every enforcement cron (disk priority, CPU priority). The
 * provisioning backend records it with writeHomeMarker.php .bonus; a missing value or one
 * outside 0..PMSS_BFQ_FALLBACK_MAX_BONUS_PERCENT means no bonus.
 */
function pmssUserBonusPercentFromConfig(array $config): int
{
    $value = $config['bonusPercent'] ?? null;
    return is_int($value) && $value >= 0 && $value <= PMSS_BFQ_FALLBACK_MAX_BONUS_PERCENT ? $value : 0;
}

/**
 * Apply a non-negative BFQ bonus percent and clamp to the kernel range.
 */
function pmssBfqApplyBonusWeight(int $baseWeight, int $bonusPct, int $kernelMax = PMSS_BFQ_KERNEL_MAX): int
{
    return max(1, min(max(1, $kernelMax), (int) round($baseWeight * (1 + max(0, $bonusPct) / 100))));
}

/** Share the direct BFQ cron's explicit/RAM fallback and bonus calculation. */
function pmssBfqUserWeight(array $json): int
{
    $base = pmssNumericInt($json['IOWeight'] ?? null) ?? pmssBfqFormulaWeight(pmssNumericInt($json['ramMiB'] ?? null) ?? 0);
    return pmssBfqApplyBonusWeight($base, pmssUserBonusPercentFromConfig($json));
}

/** Parse one kernel bfq.weight sysfs payload without silently coercing errors. */
function pmssBfqKernelWeightParse($raw): ?int
{
    // Whitespace normalization must not turn a corrupt kernel observation into a weight.
    if (!is_string($raw) || strpos($raw, "\0") !== false
        || ($value = trim($raw)) === '' || preg_match('/^\d+$/', $value) !== 1) {
        return null;
    }

    $weight = (int) $value;
    return $weight >= 1 && $weight <= PMSS_BFQ_KERNEL_MAX ? $weight : null;
}
