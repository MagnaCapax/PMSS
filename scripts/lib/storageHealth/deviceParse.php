<?php
/** Pure SMART/NVMe parsing, ordered metric rules and counter-growth findings. @license GPL-3.0-only */

require_once dirname(__DIR__).'/runtime/environment.php';
require_once __DIR__.'/reportModel.php';

/**
 * Parse smartctl output into a stable metric set.
 *
 * @param array<string, mixed> $disk
 * @param array<string, mixed>|null $prevMetrics
 * @return array<string, mixed>
 */
function pmssStorageHealthParseSmartctlOutput(string $out, array $disk, ?array $prevMetrics, string $timestamp): array
{
    // Direct callers must not recover health, standby or counters from corrupt probe text.
    if (pmssFilesystemPathHasNulByte($out)) $out = '';
    $entry = pmssStorageHealthDeviceEntryBuild('smart', $disk, $timestamp, 1);

    $metrics = ['health' => 'UNKNOWN'] + array_fill_keys(['reallocated', 'pending', 'udma_crc', 'temp_c', 'power_on_hours', 'link_errors'], null);

    if (stripos($out, 'Device is in STANDBY') !== false || stripos($out, 'Device is in SLEEP') !== false) {
        $metrics['health'] = 'STANDBY';
        return pmssStorageHealthEntryFinalize($entry + ['metrics' => $metrics], ['standby']);
    }

    $health = null;
    foreach ([
        '/SMART overall-health\\s+self-assessment\\s+test\\s+result:\\s*(.+)$/im',
        '/SMART Health Status:\\s*(.+)$/im',
    ] as $healthPattern) {
        if (preg_match($healthPattern, $out, $m) !== 1) {
            continue;
        }
        // Corrupt captures leave health unknown and allow the alternate health line to recover.
        if (!is_array($m) || !is_string($m[1] ?? null)) continue;
        $metrics['health'] = $health = strtoupper(trim($m[1]));
        break;
    }

    // The first capture is always the counter; keep parser order for overlapping lines.
    $metrics = pmssStorageHealthMetricsParse(pmssTextLines($out), [
        '/\\bReallocated_Sector_Ct\\b.*?\\s(\\d+)\\s*$/' => ['reallocated'],
        '/\\bCurrent_Pending_Sector\\b.*?\\s(\\d+)\\s*$/' => ['pending'],
        '/\\bUDMA_CRC_Error_Count\\b.*?\\s(\\d+)\\s*$/' => ['udma_crc', 'link_errors'],
        '/\\bTemperature(?:_Celsius)?\\b.*?\\s(\\d+)\\s*$/' => ['temp_c'],
        '/Current\\s+Drive\\s+Temperature:\\s*([0-9]+)\\s*C/i' => ['temp_c'],
        '/Elements\\s+in\\s+grown\\s+defect\\s+list:\\s*([0-9]+)/i' => ['reallocated'],
        '/Non-medium\\s+error\\s+count:\\s*([0-9]+)/i' => ['link_errors'],
        '/\\bPower_On_Hours\\b.*?\\s(\\d+)\\s*$/' => ['power_on_hours'],
        '/Accumulated\\s+power\\s+on\\s+time.*?([0-9]+):([0-9]+):([0-9]+)/i' => ['power_on_hours'],
    ], $metrics);

    // Null distinguishes an absent health line from an explicit, unsuccessful result.
    $flags = ($health === null || (strpos($health, 'PASSED') === false && strpos($health, 'OK') !== 0)
        || strpos($health, 'FAIL') !== false || strpos($health, 'BAD') !== false)
        ? [$health === null ? 'health_unknown' : 'health_not_ok'] : [];

    return pmssStorageHealthEntryFinalize($entry + ['metrics' => $metrics], array_merge($flags, pmssStorageHealthMetricThresholdFlags($metrics, [
        'pending' => [1 => 'pending_sectors'], 'reallocated' => [1 => 'reallocated_sectors'],
        'temp_c' => [($entry['rota'] === 1 ? 50 : 70) => ($entry['rota'] === 1 ? 'hot_hdd' : 'hot_ssd')],
    ]), pmssStorageHealthMetricIncreaseFlags($metrics, $prevMetrics, ['reallocated' => 'reallocated_increase', 'pending' => 'pending_increase', 'link_errors' => 'link_errors_increase'])));
}

/** Parse one nonempty probe response; snapshots own device eligibility and command execution. */
function pmssStorageHealthParseNvmeOutput(string $out, array $disk, ?array $previous, string $timestamp): array
{
    // Keep the existing empty-input metric shape when called without acquisition guards.
    if (pmssFilesystemPathHasNulByte($out)) $out = '';
    $metrics = pmssStorageHealthMetricsParse([$out], [
        '/critical_warning\\s*:\\s*(\\d+)/i' => ['critical_warnings'],
        '/media_errors\\s*:\\s*(\\d+)/i' => ['media_errors'],
        '/num_err_log_entries\\s*:\\s*(\\d+)/i' => ['num_err_log_entries'],
        '/percentage_used\\s*:\\s*(\\d+)/i' => ['percentage_used'],
    ], array_fill_keys(['critical_warnings', 'temperature', 'media_errors', 'num_err_log_entries', 'percentage_used'], null));
    // Only native match success authorizes temperature captures and unit conversion.
    if (preg_match('/temperature\\s*:\\s*([0-9]+)\\s*([KC])?/i', $out, $matches) === 1
        && is_array($matches) && is_string($matches[1] ?? null)
        && (!isset($matches[2]) || is_string($matches[2]))) {
        // Missing optional units retain Celsius; malformed captures cannot enter scalar conversion.
        // Validate the raw sample before Kelvin conversion can hide a saturated cast.
        $temperature = pmssUnsignedDecimalIntParse($matches[1]);
        $metrics['temperature'] = $temperature === null ? null
            : $temperature - (strtoupper($matches[2] ?? 'C') === 'K' ? 273 : 0);
    }

    return pmssStorageHealthEntryFinalize(
        pmssStorageHealthDeviceEntryBuild('nvme', $disk, $timestamp, 0) + ['metrics' => $metrics],
        array_merge(pmssStorageHealthMetricThresholdFlags($metrics, [
            'critical_warnings' => [1 => 'nvme_critical_warning'], 'temperature' => [70 => 'hot_nvme'],
            'percentage_used' => [95 => 'wearout_critical', 80 => 'wearout_high'],
        ]), pmssStorageHealthMetricIncreaseFlags($metrics, $previous, ['media_errors' => 'media_errors_increase', 'num_err_log_entries' => 'err_log_increase'])));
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
        // Direct callers cannot supply counters through coercion or a corrupt text prefix.
        if (!is_string($chunk) || pmssFilesystemPathHasNulByte($chunk)) continue;
        foreach ($patterns as $pattern => $targets) {
            if (preg_match($pattern, $chunk, $matches) !== 1) continue;
            // A successful rule may omit its counter group; absent captures cannot replace metrics.
            if (!is_array($matches) || !is_string($matches[1] ?? null)) continue;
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
