<?php
/** Fio process lifetime and validated measurement decoding. @license GPL-3.0-only */

function fioRun(string $file, int $size, int $runtime, array $job): array
{
    // Reject malformed command arguments before quoting or allocating output.
    if ($file === '' || pmssFilesystemPathHasNulByte($file)) return ['ok' => false, 'error' => 'fio failed'];
    // Missing mandatory options must not become implicit fio defaults after an undefined-key warning.
    foreach (['name', 'rw', 'iodepth', 'numjobs', 'direct'] as $key) {
        if (!array_key_exists($key, $job)) return ['ok' => false, 'error' => 'fio failed'];
    }
    foreach (['name', 'rw', 'bs', 'bssplit'] as $key) {
        $value = $job[$key] ?? null;
        // Keep legacy string-convertible objects on their existing quoting/cleanup path.
        if ($value !== null && ((!is_scalar($value) && !(is_object($value) && method_exists($value, '__toString')))
            || (is_string($value) && pmssFilesystemPathHasNulByte($value)))) {
            return ['ok' => false, 'error' => 'fio failed'];
        }
    }
    // Casts can turn containers into 1 or truncate NUL-bearing strings into valid options.
    // Keep finite scalar conversions and optional-null defaults, but reject corrupt representations.
    foreach (['runtime', 'iodepth', 'numjobs', 'direct', 'rwmixread'] as $key) {
        $number = is_string($job[$key] ?? null) ? trim($job[$key]) : ($job[$key] ?? null);
        if (isset($job[$key]) && (!is_scalar($job[$key])
            || (is_string($job[$key]) && pmssFilesystemPathHasNulByte($job[$key]))
            || (is_numeric($number) && pmssFiniteFloat($number) === null))) {
            return ['ok' => false, 'error' => 'fio failed'];
        }
        // Native floats outside the integer range have an undefined integer cast.
        // Negating the float minimum gives the exact exclusive upper bound without integer overflow.
        if (is_float($number) && ($number < PHP_INT_MIN || $number >= -(float) PHP_INT_MIN)) {
            return ['ok' => false, 'error' => 'fio failed'];
        }
    }
    // Apply the CLI's positive work bounds at the shared execution boundary too.
    // Check the effective duration after the legacy scalar cast; an override replaces the fallback.
    if ($size <= 0 || (int) ($job['runtime'] ?? $runtime) <= 0) return ['ok' => false, 'error' => 'fio failed'];
    $json = pmssCreatePrivateTempFile('fio-'); if ($json === null) return ['ok' => false, 'error' => 'unable to allocate fio JSON temp file'];
    try {
        $opts = ['--name='.escapeshellarg($job['name']), '--filename='.escapeshellarg($file), '--size='.$size, '--time_based=1', '--runtime='.(int) ($job['runtime'] ?? $runtime), '--rw='.escapeshellarg($job['rw']), '--ioengine=libaio', '--iodepth='.(int) $job['iodepth'], '--numjobs='.(int) $job['numjobs'], '--direct='.(int) $job['direct'], '--group_reporting=1']; if (isset($job['bs'])) $opts[] = '--bs='.escapeshellarg($job['bs']); if (isset($job['bssplit'])) $opts[] = '--bssplit='.escapeshellarg($job['bssplit']); if (isset($job['rwmixread'])) $opts[] = '--rwmixread='.(int) $job['rwmixread']; if (!empty($job['readonly'])) $opts[] = '--readonly'; $rc = runCommand('fio --output-format=json --output '.escapeshellarg($json).' '.implode(' ', $opts), true); $payload = @file_get_contents($json);
    } finally {
        // Release the private output even when quoting, execution, or reading throws.
        $removed = @unlink($json);
    }
    // A measurement is complete only after native success confirms private-output removal.
    if ($removed !== true) return ['ok' => false, 'error' => 'fio failed'];
    // Require acquired text before normalization or decoding can coerce a corrupt read result.
    if ($rc !== 0 || !is_string($payload) || trim($payload) === '') return ['ok' => false, 'error' => 'fio failed'];
    $payload = pmssJsonDecodeAssoc($payload);
    $invalid = ['ok' => false, 'error' => 'invalid fio JSON'];
    if ($payload === null || !is_array($payload['jobs'] ?? null) || empty($payload['jobs'][0])) return $invalid;
    // One direction record replaces independent read/write bandwidth, IOPS and latency state.
    $totals = array_fill_keys(['read', 'write'], ['bw' => 0, 'iops' => 0.0, 'p95' => 0.0, 'samples' => 0]);
    foreach ($payload['jobs'] as $job) {
        if (!is_array($job) || (isset($job['read']) && !is_array($job['read']))
            || (isset($job['write']) && !is_array($job['write']))) return $invalid;
        if (($job['error'] ?? 0) !== 0) return ['ok' => false, 'error' => 'fio failed'];
        foreach ($totals as $direction => &$total) {
            // Malformed latency containers must not masquerade as absent samples.
            $latency = $job[$direction]['clat_ns'] ?? null;
            if ($latency !== null && !is_array($latency)) return $invalid;
            $percentiles = $latency['percentile'] ?? null;
            if ($percentiles !== null && !is_array($percentiles)) return $invalid;
            $raw = $job[$direction]['bw_bytes'] ?? 0;
            $bandwidth = is_int($raw) || is_string($raw) ? pmssUnsignedDecimalIntParse((string) $raw) : null;
            $iops = pmssFiniteNonNegativeFloat($job[$direction]['iops'] ?? 0);
            $percentile = $percentiles['95.000000'] ?? null;
            // Preserve unsigned counters, finite non-negative floats and overflow rejection.
            if (($bandwidth = pmssIntAdd($total['bw'], $bandwidth)) === null || $iops === null
                || ($percentile !== null && pmssFiniteNonNegativeFloat($percentile) === null)) return $invalid;
            $total['bw'] = $bandwidth;
            $total['iops'] += $iops;
            if ($percentile !== null) { $total['p95'] += (float) $percentile; ++$total['samples']; }
        }
        unset($total);
    }
    // Fix field order independently of the direction traversal for JSONL consumers.
    $metrics = array_fill_keys(['read_bw_MBps', 'write_bw_MBps', 'read_iops', 'write_iops', 'read_p95_ms', 'write_p95_ms'], 0.0);
    foreach ($totals as $direction => $total) {
        if (!is_finite($total['iops']) || !is_finite($total['p95'])) return $invalid;
        $metrics[$direction.'_bw_MBps'] = round($total['bw'] / (1024 * 1024), 2);
        $metrics[$direction.'_iops'] = round($total['iops'], 1);
        $metrics[$direction.'_p95_ms'] = round(($total['samples'] ? $total['p95'] / $total['samples'] : 0) / 1000000, 2);
    }
    return ['ok' => true, 'result' => $metrics + ['raw' => $payload]];
}
