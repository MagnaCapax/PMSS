<?php
/** Read-only member-device probes and result publication. @license GPL-3.0-only */

/** Return true only for raw block-device paths safe to pass to read-only probes. */
function storageBenchmarkDevicePathIsSafe(string $path): bool
{
    // Failed matching proves neither safe device bytes nor permission to inspect the path.
    return strpos($path, '/dev/') === 0
        && preg_match('/[\r\n\0]/', $path) === 0
        && pmssPathSegmentsAreSafe($path, false, false);
}

/** Both device modes require the same readable block-device boundary. */
function storageBenchmarkDeviceIsReadableBlock(string $path): bool
{
    // Unknown readability evidence cannot authorize the subsequent block-device probe.
    return storageBenchmarkDevicePathIsSafe($path) && is_readable($path) === true
        && @filetype($path) === 'block';
}

/** Read block-device size through a checked command boundary. */
function storageBenchmarkDeviceSizeBytesRead(string $path): ?int
{
    if (!storageBenchmarkDevicePathIsSafe($path)) return null;
    $value = storageBenchmarkCommandFieldRead('blockdev --getsize64 '.escapeshellarg($path), true);
    return $value === null ? null : (int) $value;
}

function storageBenchmarkDevicePreflightSkip(string $jsonLog, array $deviceEntry, string $error): void { storageBenchmarkAppendJsonLine($jsonLog, $deviceEntry + ['test' => 'device-preflight', 'ok' => false, 'error' => $error]); printf("%s\tskipped: %s\n", $deviceEntry['device'], $error); }
function storageBenchmarkDdSeqread(string $path, int $count, int $skip): array
{
    // Match dd's failure shape before launching with malformed paths or negative block counts.
    if ($path === '' || pmssFilesystemPathHasNulByte($path) || $count < 0 || $skip < 0) {
        return ['rc' => 1, 'mbps' => null, 'secs' => null];
    }
    $rc = runCommand(sprintf('dd if=%s of=/dev/null bs=1M count=%d skip=%d iflag=direct 2>&1', escapeshellarg($path), $count, $skip), true);
    $capture = $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] ?? [];
    // Validate the container before offset access can invoke object hooks or throw.
    if (!is_array($capture)) return ['rc' => $rc, 'mbps' => null, 'secs' => null];
    [$so, $se] = [$capture['stdout'] ?? '', $capture['stderr'] ?? ''];
    // Both capture streams must be text; malformed stderr cannot select or conceal a measurement.
    if (!is_string($so) || !is_string($se)) return ['rc' => $rc, 'mbps' => null, 'secs' => null];
    $raw = $se !== '' ? $se : $so;
    $line = trim($raw);
    // A failed read can leave a partial transfer summary; it is not a measurement.
    // Neither stream may hide corrupt bytes behind a valid summary in the selected stream.
    // Keep fields on one line with a complete unit; only native success certifies captures.
    if ($rc === 0 && !pmssFilesystemPathHasNulByte($so) && !pmssFilesystemPathHasNulByte($se)
        && preg_match('/[ \t]([0-9.]+)[ \t]+s,[ \t]+([0-9.]+)[ \t]+MB\/s[ \t]*(?:\r?\n|\z)/', $line, $match) === 1) {
        // Native summary captures are text; refuse incomplete or corrupt shapes before numeric decoding.
        if (!is_array($match) || !is_string($match[1] ?? null) || !is_string($match[2] ?? null)) {
            return ['rc' => $rc, 'mbps' => null, 'secs' => null];
        }
        $secs = pmssFiniteNonNegativeFloat($match[1]);
        $mbps = pmssFiniteNonNegativeFloat($match[2]);
        if ($secs !== null && $mbps !== null) return ['rc' => $rc, 'mbps' => $mbps, 'secs' => $secs];
    }
    return ['rc' => $rc, 'mbps' => null, 'secs' => null];
}
/** Preserve the JSON shape for dd results in both read-only device modes. */
function storageBenchmarkDdResultEntry(array $deviceEntry, string $test, int $count, int $skip, array $dd): array
{
    return array_replace($deviceEntry + ['test' => $test, 'params' => ['bs' => '1M', 'count' => $count, 'skip_blocks' => $skip], 'ok' => ($dd['rc'] === 0 && $dd['mbps'] !== null)],
        $dd['mbps'] !== null ? ['metrics' => ['seqread_MBps' => $dd['mbps'], 'elapsed_s' => $dd['secs']]] : ['error' => 'dd parse failed']);
}
function storageBenchmarkRunDeviceTests(string $jsonLog, string $runTs, string $label, string $runId, int $ddSizeBytes, int $devRuntime): void
{
    echo "\n== Per-device read-only benchmarks ==\n";
    $base = storageBenchmarkEntryBase($runTs, $label, $runId);
    $peer = [];
    foreach (pmssStorageHealthDiskInventoryRead() as $meta) {
        $path = $meta['path'];
        $deviceEntry = $base + ['device' => $path, 'model' => $meta['model'], 'serial' => $meta['serial'], 'rota' => $meta['rota'], 'size' => $meta['size']];
        if (!storageBenchmarkDeviceIsReadableBlock($path)) { storageBenchmarkDevicePreflightSkip($jsonLog, $deviceEntry, 'not a readable block device'); continue; }
        $size = storageBenchmarkDeviceSizeBytesRead($path);
        if ($size === null) { storageBenchmarkDevicePreflightSkip($jsonLog, $deviceEntry, 'unable to determine block device size'); continue; }
        $dd = storageBenchmarkDdTestRun($jsonLog, $path, $deviceEntry, 'device-seqread-dd', $size, $ddSizeBytes, "%s\tdd_seqread_MB/s=%s\n");
        $iop = pmssIopingAverageMs($path);
        storageBenchmarkAppendJsonLine($jsonLog, $deviceEntry + ['test' => 'device-ioping', 'ok' => ($iop !== null), 'metrics' => ['ioping_avg_ms' => round($iop ?? 0, 2)]]);
        if ($iop !== null) printf("%s\tioping_avg_ms=%.2f\n", $path, $iop);
        foreach (storageBenchmarkFioJobsRun($jsonLog, $path, $size, $devRuntime, storageBenchmarkDeviceJobs(), $deviceEntry,
            array_fill_keys(['rw', 'bs', 'iodepth', 'numjobs', 'runtime'], null), 'fio failed') as $name => $res) {
            if (!$res['ok']) continue;
            printf("%s\t%s\tread_MB/s=%.2f\tread_IOPS=%.1f\tread_p95_ms=%.2f\n", $path, $name, $res['result']['read_bw_MBps'], $res['result']['read_iops'], $res['result']['read_p95_ms']);
            if ($name === 'dev-randread-4k') $peer[$path]['fio4k_mb'] = $res['result']['read_bw_MBps'];
        }
        $peer[$path]['dd_mb'] = $dd['mbps']; $peer[$path]['iop_ms'] = $iop;
    }
    storageBenchmarkPrintPeerWarnings($peer);
}
