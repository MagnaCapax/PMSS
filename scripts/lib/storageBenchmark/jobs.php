<?php
/** Benchmark job catalogs, shared execution/logging and mounted-device job dispatch. */

function storageBenchmarkFileJobs(?int $runtime = null): array { $jobs = [['name' => 'randmix-large-95r5w', 'rw' => 'randrw', 'rwmixread' => 95, 'bssplit' => '4k/2:64k/3:128k/5:256k/10:512k/20:768k/25:1024k/35', 'iodepth' => 32, 'numjobs' => 4, 'direct' => 1], ['name' => 'randread-large', 'rw' => 'randread', 'bs' => '1M', 'iodepth' => 32, 'numjobs' => 4, 'direct' => 1], ['name' => 'randread-small', 'rw' => 'randread', 'bs' => '4k', 'iodepth' => 64, 'numjobs' => 4, 'direct' => 1], ['name' => 'randwrite-small-short', 'rw' => 'randwrite', 'bs' => '4k', 'iodepth' => 32, 'numjobs' => 2, 'direct' => 1], ['name' => 'seqread-large', 'rw' => 'read', 'bs' => '1M', 'iodepth' => 32, 'numjobs' => 2, 'direct' => 1]]; if ($runtime !== null) $jobs[3]['runtime'] = max(15, (int) floor($runtime / 3)); return $jobs; }
function storageBenchmarkDeviceJobs(): array { return [['name' => 'dev-randread-4k', 'rw' => 'randread', 'bs' => '4k', 'iodepth' => 64], ['name' => 'dev-randread-1M', 'rw' => 'randread', 'bs' => '1M', 'iodepth' => 32]]; }

/** Mounted-device jobs explicitly retain fio's read-only guard. */
const PMSS_STORAGE_BENCHMARK_HOME_DEVICE_JOBS = [
    ['name' => 'home-device-randread-4k', 'rw' => 'randread', 'bs' => '4k', 'iodepth' => 64, 'numjobs' => 1, 'direct' => 1, 'readonly' => true],
    ['name' => 'home-device-seqread-1M', 'rw' => 'read', 'bs' => '1M', 'iodepth' => 32, 'numjobs' => 1, 'direct' => 1, 'readonly' => true],
];

/** Yield each result only after its ordered JSONL entry is persisted; exceptions stop the sequence. */
function storageBenchmarkFioJobsRun(string $jsonLog, string $path, int $size, int $runtime, array $jobs, array $base, array $params, string $fallbackError = 'unknown', ?callable $runner = null): \Generator
{
    foreach ($jobs as $job) {
        $job += ['numjobs' => 1, 'direct' => 1];
        // The projection preserves each mode's parameter keys, nulls, and insertion order.
        $entry = $base + ['test' => $job['name'], 'params' => array_replace($params, array_intersect_key($job, $params), ['runtime' => (int) ($job['runtime'] ?? $runtime)])];
        $result = ($runner ?: 'fioRun')($path, $size, $runtime, $job);
        // A malformed runner observation must not publish success or authorize the next job.
        if (!is_array($result) || !is_bool($result['ok'] ?? null)
            || ($result['ok'] ? !is_array($result['result'] ?? null)
                : (isset($result['error']) && !is_string($result['error'])))) {
            throw new \RuntimeException('Invalid fio job result');
        }
        // Validate present measurement fields before persisting success; retain partial and extended payloads.
        if ($result['ok']) {
            foreach (['read_bw_MBps', 'write_bw_MBps', 'read_iops', 'write_iops', 'read_p95_ms', 'write_p95_ms'] as $field) {
                if (!array_key_exists($field, $result['result'])) continue;
                $value = $result['result'][$field];
                // Normalize numeric whitespace consistently on PHP 7.3 without concealing NUL corruption.
                if ((is_string($value) && pmssFilesystemPathHasNulByte($value))
                    || pmssFiniteNonNegativeFloat(is_string($value) ? trim($value) : $value) === null) {
                    throw new \RuntimeException('Invalid fio job result');
                }
            }
        }
        $entry['ok'] = $result['ok'];
        storageBenchmarkAppendJsonLine($jsonLog, storageBenchmarkApplyRunResult($entry, $result, $fallbackError));
        yield $job['name'] => $result;
    }
}

/** Run and report one dd job with the same offset policy in either device mode. */
function storageBenchmarkDdTestRun(string $jsonLog, string $path, array $row, string $test, int $size, int $ddSizeBytes, string $format, ?callable $runner = null): array
{
    $count = (int) floor($ddSizeBytes / (1024 * 1024));
    // Choose an in-bounds MiB offset with the existing four-MiB tail margin.
    $skip = 0;
    if ($size > ($count * 1024 * 1024 + 4 * 1024 * 1024)) {
        $maximum = (int) floor(($size - $count * 1024 * 1024) / (1024 * 1024));
        $skip = random_int(0, $maximum);
        // Only a native, in-range sample authorizes the read; never coerce unknown offsets.
        if (!is_int($skip) || $skip < 0 || $skip > $maximum) {
            throw new \RuntimeException('Invalid dd read offset');
        }
    }
    $dd = ($runner ?: 'storageBenchmarkDdSeqread')($path, $count, $skip);
    // Validate before publication or formatting can consume malformed runner evidence.
    if (!is_array($dd) || !is_int($dd['rc'] ?? null)) {
        throw new \RuntimeException('Invalid dd job result');
    }
    foreach (['mbps', 'secs'] as $field) {
        if (!array_key_exists($field, $dd) || ($dd[$field] !== null
            && ((!is_int($dd[$field]) && !is_float($dd[$field]))
                || pmssFiniteNonNegativeFloat($dd[$field]) === null))) {
            throw new \RuntimeException('Invalid dd job result');
        }
    }
    storageBenchmarkAppendJsonLine($jsonLog, storageBenchmarkDdResultEntry($row, $test, $count, $skip, $dd));
    printf($format, $path, $dd['mbps'] !== null ? number_format($dd['mbps'], 2) : 'n/a');
    return $dd;
}

/** Run the volume read jobs; injectable runners keep tests away from real devices. */
function storageBenchmarkHomeDeviceRunTests(
    string $jsonLog,
    array $base,
    array $device,
    int $ddSizeBytes,
    int $runtime,
    bool $fioPresent,
    ?callable $fioRunner = null,
    ?callable $ddRunner = null
): void {
    $row = array_diff_key($base + $device, ['ok' => true]);
    $path = $device['device'];
    if ($fioPresent) {
        foreach (storageBenchmarkFioJobsRun($jsonLog, $path, $device['size'], $runtime, PMSS_STORAGE_BENCHMARK_HOME_DEVICE_JOBS, $row,
            array_fill_keys(['rw', 'bs', 'iodepth', 'numjobs', 'direct', 'readonly', 'runtime'], null), 'fio failed', $fioRunner) as $name => $result) {
            printf("%s\t%s\tread_MB/s=%s\tread_IOPS=%s\n", $path, $name,
                $result['ok'] ? number_format($result['result']['read_bw_MBps'], 2) : 'n/a',
                $result['ok'] ? number_format($result['result']['read_iops'], 1) : 'n/a');
        }
        return;
    }

    storageBenchmarkAppendJsonLine($jsonLog, $row + ['test' => 'home-device-randread-4k',
        'ok' => false, 'measured' => false, 'error' => 'fio unavailable; random read not measured']);
    printf("%s\thome-device-randread-4k\tnot measured (fio unavailable)\n", $path);
    storageBenchmarkDdTestRun($jsonLog, $path, $row, 'home-device-seqread-dd', $device['size'], $ddSizeBytes,
        "%s\thome-device-seqread-dd\tdd_seqread_MB/s=%s\n", $ddRunner);
}
