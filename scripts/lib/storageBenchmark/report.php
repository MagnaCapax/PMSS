<?php
/**
 * Last-run report renderer for the storage benchmark JSONL log.
 *
 * The benchmark executor writes entries; this module owns read-only summary
 * display so the CLI does not mix execution branches with presentation rules.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once dirname(__DIR__).'/log.php';
require_once dirname(__DIR__).'/runtime/cli.php';
require_once dirname(__DIR__).'/runtime/environment.php';

/** Convert untrusted JSONL values to scalar text, using the caller's empty-value fallback. */
function storageBenchmarkScalarDisplay($value, string $default = ''): string
{
    return is_scalar($value) && ($value = (string) $value) !== '' ? $value : $default;
}

/** Read a numeric metric from untrusted JSONL entries without PHP coercion warnings. */
function storageBenchmarkMetricFloat(array $metrics, string $key): float
{
    $value = $metrics[$key] ?? 0;
    // Numeric JSON tokens and strings can overflow during decoding or casting.
    return pmssFiniteFloat(is_string($value) ? trim($value) : $value) ?? 0.0;
}

/** Project a saved row's metrics in printf argument order, retaining malformed-container defaults. */
function storageBenchmarkEntryMetricValues(array $entry, array $keys): array
{
    $metrics = is_array($entry['metrics'] ?? null) ? $entry['metrics'] : [];
    return array_map(static function (string $key) use ($metrics): float { return storageBenchmarkMetricFloat($metrics, $key); }, $keys);
}

/** Return a safe device grouping key from an untrusted benchmark entry. */
function storageBenchmarkEntryDeviceName(array $entry): ?string
{
    $device = storageBenchmarkScalarDisplay($entry['device'] ?? null);
    return ($device !== '' && $device !== '0') ? $device : null;
}

/** Render the selected run in encounter order without executing benchmarks. */
function storageBenchmarkShowLast(string $jsonLog): int
{
    // Only native file evidence authorizes reading; malformed paths retain the missing-log diagnostic.
    if ($jsonLog === '' || pmssFilesystemPathHasNulByte($jsonLog) || is_file($jsonLog) !== true) {
        return pmssCliReturnWithStderr("No log at {$jsonLog}\n", 1);
    }

    // Select the latest timestamp while retaining every row of that run.
    $runs = [];
    $latest = [];
    foreach (pmssJsonLineFileRead($jsonLog) as $entry) {
        if (!is_string($entry['run_id'] ?? null) || $entry['run_id'] === '') continue;
        $runs[$entry['run_id']][] = $entry;
        if (is_string($entry['run_ts'] ?? null) && $entry['run_ts'] > ($latest['run_ts'] ?? '')) $latest = $entry;
    }

    $lastId = $latest['run_id'] ?? '';
    if ($lastId === '') {
        echo "No runs found.\n";
        return 0;
    }

    $run = $runs[$lastId];
    unset($runs); // Release other runs before rendering, as the former reader did.
    $label = storageBenchmarkScalarDisplay($run[0]['label'] ?? '');
    echo "\n== Storage benchmark (last run) ==\nRun ID: {$lastId}  Time: ".storageBenchmarkScalarDisplay($run[0]['run_ts'] ?? '').($label !== '' ? '  Label: '.$label : '')."\n\n";

    // Print only the first preflight recorded in the selected run.
    foreach ($run as $entry) {
        if (storageBenchmarkScalarDisplay($entry['test'] ?? '') !== 'preflight-idle') continue;
        echo "Preflight: ioping=".storageBenchmarkScalarDisplay($entry['ioping_avg_ms'] ?? null, 'n/a')." ms util=".storageBenchmarkScalarDisplay($entry['iostat_util_pct'] ?? null, 'n/a')."%\n\n";
        break;
    }

    // File rows require a printable rw parameter and no device grouping key.
    echo "File-backed tests\n";
    echo "test\tread_MB/s\twrite_MB/s\tread_IOPS\twrite_IOPS\tread_p95\twrite_p95\n";
    foreach ($run as $entry) {
        $test = storageBenchmarkScalarDisplay($entry['test'] ?? '');
        if ($test === '' || storageBenchmarkEntryDeviceName($entry) !== null
            || !is_array($entry['params'] ?? null)
            || storageBenchmarkScalarDisplay($entry['params']['rw'] ?? '') === '') continue;
        printf("%s\t%.2f\t%.2f\t%.1f\t%.1f\t%.2f\t%.2f\n", $test, ...storageBenchmarkEntryMetricValues($entry, ['read_bw_MBps', 'write_bw_MBps', 'read_iops', 'write_iops', 'read_p95_ms', 'write_p95_ms']));
    }

    // Preserve device encounter order, including headings for unknown test types.
    echo "\nPer-device tests\n";
    $devices = [];
    foreach ($run as $entry) if (($device = storageBenchmarkEntryDeviceName($entry)) !== null) $devices[$device][] = $entry;
    foreach ($devices as $device => $entries) {
        echo $device."\n";
        foreach ($entries as $entry) {
            $test = storageBenchmarkScalarDisplay($entry['test'] ?? '');
            if ($test === 'device-seqread-dd') printf("  %-18s seq_MB/s=%.2f t=%.2fs\n", $test, ...storageBenchmarkEntryMetricValues($entry, ['seqread_MBps', 'elapsed_s']));
            elseif (strpos($test, 'dev-randread') === 0) printf("  %-18s read_MB/s=%.2f IOPS=%.1f p95=%.2fms\n", $test, ...storageBenchmarkEntryMetricValues($entry, ['read_bw_MBps', 'read_iops', 'read_p95_ms']));
            elseif ($test === 'device-ioping') printf("  %-18s avg_ms=%.2f\n", $test, ...storageBenchmarkEntryMetricValues($entry, ['ioping_avg_ms']));
        }
    }
    return 0;
}

/** Live summaries retain the same formatting as the CLI's historical output. */
function storageBenchmarkPrintFileSummary(string $targetDir, string $jsonLog, string $label, array $summary): void { echo "\n== Storage benchmark summary ".($label !== '' ? '(' . $label . ' on '.$targetDir.')' : "(on {$targetDir})")." ==\n"; echo "test\tread_MB/s\twrite_MB/s\tread_IOPS\twrite_IOPS\tread_p95_ms\twrite_p95_ms\n"; foreach ($summary as $row) printf("%s\t%.2f\t%.2f\t%.1f\t%.1f\t%.2f\t%.2f\n", ...$row); echo "\nJSON log: {$jsonLog}\n"; }
/** Compare available peer measurements; missing samples do not enter the median. */
function storageBenchmarkPeerMedian(array $peer, string $key): float
{
    $values = array_filter(array_column($peer, $key), static function ($value): bool { return $value !== null; });
    // A malformed sample cannot establish a comparison baseline through sorting or arithmetic coercion.
    foreach ($values as $value) {
        if (pmssFiniteFloat($value) === null) return 0.0;
    }
    // Failed or unknown sorting evidence cannot establish a peer comparison baseline.
    if (sort($values) !== true) return 0.0;
    $n = count($values);
    if ($n === 0) return 0.0;
    $m = (int) floor(($n - 1) / 2);
    if ($n % 2) return (float) $values[$m];
    $sum = $values[$m] + $values[$m + 1];
    // Keep ordinary rounding; halve first only when two finite samples overflow their sum.
    return is_finite($sum) ? $sum / 2 : (float) $values[$m] / 2 + (float) $values[$m + 1] / 2;
}

function storageBenchmarkPrintPeerWarnings(array $peer): void
{
    $medDd = storageBenchmarkPeerMedian($peer, 'dd_mb'); $medIop = storageBenchmarkPeerMedian($peer, 'iop_ms'); $med4k = storageBenchmarkPeerMedian($peer, 'fio4k_mb');
    foreach ($peer as $p => $r) { if ($medDd > 0 && isset($r['dd_mb']) && $r['dd_mb'] < 0.6 * $medDd) echo "WARN: {$p} seqread < 60% median\n"; if ($medIop > 0 && isset($r['iop_ms']) && $r['iop_ms'] > max(50, 2 * $medIop)) echo "WARN: {$p} ioping > 2x median\n"; if ($med4k > 0 && isset($r['fio4k_mb']) && $r['fio4k_mb'] < 0.5 * $med4k) echo "WARN: {$p} 4k randread < 50% median\n"; }
}
