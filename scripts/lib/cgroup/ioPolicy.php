<?php
/** Positive policy values and ordered systemd IO-property projection. @license GPL-3.0-only */
require_once dirname(__DIR__).'/runtime.php';

/** Return a positive integer setting or null without coercing invalid policy. */
function pmssCgroupPolicyPositiveIntSetting($value): ?int
{
    $integer = pmssNumericInt($value);
    return $integer !== null && $integer > 0 ? $integer : null;
}

/** Map policy IO limit keys to systemd property names and value validation mode. */
function pmssCgroupPolicyIoPairSpecs(bool $includeWeight = true): array
{
    $limits = ['readBw' => ['IOReadBandwidthMax', false], 'writeBw' => ['IOWriteBandwidthMax', false], 'readIops' => ['IOReadIOPSMax', true], 'writeIops' => ['IOWriteIOPSMax', true]];
    return $includeWeight ? ['ioWeight' => ['IODeviceWeight', true]] + $limits : $limits;
}

/** Read one positive policy value, preserving skip-on-invalid behavior. */
function pmssCgroupPolicyPositiveValue(array $source, string $key, bool $numeric): ?string
{
    if (!is_scalar($source[$key] ?? null)) return null;
    // Reject corrupt policy bytes before trimming can conceal them in a property value.
    if (is_string($source[$key]) && strpos($source[$key], "\0") !== false) return null;
    if ($numeric) return ($value = pmssCgroupPolicyPositiveIntSetting($source[$key])) !== null ? (string) $value : null;
    $value = trim((string) $source[$key]);
    return $value === '' ? null : $value;
}

/**
 * Render IO policy pairs for one resolved device.
 */
function pmssCgroupPolicyIoPairs(array $source, string $devicePath, bool $includeWeight = true, bool $rejectLimitWhitespace = false, ?array &$skippedUnsafeKeys = null): array
{
    $pairs = [];
    $skippedUnsafeKeys = [];

    foreach (pmssCgroupPolicyIoPairSpecs($includeWeight) as $policyKey => $mapping) {
        $value = pmssCgroupPolicyPositiveValue($source, $policyKey, (bool) $mapping[1]);
        if ($value === null) continue;
        if ($rejectLimitWhitespace && !$mapping[1] && preg_match('/\s/', $value) === 1) {
            $skippedUnsafeKeys[] = $policyKey;
            continue;
        }

        $pairs[] = $mapping[0].'='.$devicePath.' '.$value;
    }
    return $pairs;
}
