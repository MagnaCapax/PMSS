<?php
/** Pure storage metrics and finding policies shared by SMART, NVMe and RAID. @license GPL-3.0-only */

require_once dirname(__DIR__).'/runtime/environment.php';

/** Identify malformed metadata without conversions; path is required, optional nulls keep defaults. */
function pmssStorageHealthDiskInvalidFields(array $disk): array
{
    $invalid = is_scalar($disk['path'] ?? null) ? [] : ['path'];
    foreach (['kname', 'model', 'serial', 'rota', 'size'] as $field) {
        if (isset($disk[$field]) && !is_scalar($disk[$field])) $invalid[] = $field;
    }
    return $invalid;
}

/** @param array<string, mixed> $disk @return array<string, mixed> */
function pmssStorageHealthDeviceEntryBuild(string $kind, array $disk, string $timestamp, int $defaultRota): array
{
    return [
        'timestamp' => $timestamp,
        'kind' => $kind,
        'device' => (string) ($disk['path'] ?? ''),
        'kname' => (string) ($disk['kname'] ?? ''),
        'model' => (string) ($disk['model'] ?? ''),
        'serial' => (string) ($disk['serial'] ?? ''),
        'rota' => (int) ($disk['rota'] ?? $defaultRota),
        'size' => (string) ($disk['size'] ?? ''),
    ];
}

/** @param array<string, mixed> $entry @param array<int, string> $flags @return array<string, mixed> */
function pmssStorageHealthEntryFinalize(array $entry, array $flags, ?string $error = null): array
{
    if ($error !== null) {
        $entry['error'] = $error;
    }
    $entry['flags'] = array_values(array_unique($flags));
    return pmssStorageHealthEntryStatusApply($entry);
}

/** Derive status without changing flag multiplicity or the entry's existing field order. */
function pmssStorageHealthEntryStatusApply(array $entry): array
{
    $entry['severity'] = pmssStorageHealthFlagsSeverity($entry['flags']);
    $entry['ok'] = $entry['severity'] === 'ok';
    return $entry;
}

/** Derive status from findings: failures win; informational flags remain OK. */
function pmssStorageHealthFlagsSeverity(array $flags): string
{
    if (array_intersect($flags, ['health_not_ok', 'nvme_critical_warning', 'degraded']) !== []) {
        return 'fail';
    }
    return array_diff($flags, ['standby', 'reallocated_increase', 'link_errors_increase', 'err_log_increase']) === [] ? 'ok' : 'warn';
}

/** Return findings only for integer counters that grew since the last snapshot. */
function pmssStorageHealthMetricIncreaseFlags(array $metrics, ?array $previous, array $metricFlags): array
{
    $flags = [];
    foreach ($metricFlags as $metric => $flag) {
        $current = $metrics[$metric] ?? null;
        $old = $previous[$metric] ?? null;
        if (!is_int($current) || !is_int($old) || $current <= $old) continue;
        $flags[] = $flag;
    }
    return $flags;
}

/** Apply ordered counter patterns; callers choose lines or one whole-output chunk. */
function pmssStorageHealthMetricsParse(array $chunks, array $patterns, array $metrics): array
{
    foreach ($chunks as $chunk) {
        foreach ($patterns as $pattern => $targets) {
            if (preg_match($pattern, $chunk, $matches) !== 1) continue;
            // Oversized probe counters are unavailable, never saturated measurements.
            $value = pmssUnsignedDecimalIntParse($matches[1]);
            foreach ($targets as $target) $metrics[$target] = $value;
        }
    }
    return $metrics;
}

/** Select the first reached threshold per metric, retaining rule and flag order. */
function pmssStorageHealthMetricThresholdFlags(array $metrics, array $rules): array
{
    $flags = [];
    foreach ($rules as $metric => $thresholds) {
        foreach ($thresholds as $threshold => $flag) {
            if (($metrics[$metric] ?? 0) < $threshold) continue;
            $flags[] = $flag;
            break;
        }
    }
    return $flags;
}
