<?php
/** File-backed benchmark reservation, inode-checked cleanup and jobs. @license GPL-3.0-only */

/** Reserve the benchmark name before fio or fallocate; failed inspection/closure returns null. */
function storageBenchmarkFileReserve(string $path): ?array
{
    // Keep malformed paths on the reservation-failure path before PHP file calls.
    if ($path === '' || pmssFilesystemPathHasNulByte($path)) return null;
    $handle = @fopen($path, 'x');
    // Only a live stream can supply reservation metadata; unrelated resources remain untouched.
    if (!is_resource($handle) || get_resource_type($handle) !== 'stream') return null;
    try {
        $identity = @fstat($handle);
    } finally {
        // Metadata callbacks may retire the stream; never close twice or mask their original fault.
        $closed = is_resource($handle) ? @fclose($handle) : false;
    }
    // Allocation needs native integer inode fields and a native true close; faults still propagate.
    return $closed === true && is_array($identity)
        && is_int($identity['dev'] ?? null) && is_int($identity['ino'] ?? null)
        ? ['dev' => $identity['dev'], 'ino' => $identity['ino']] : null;
}

/** Never remove a path replaced after this run reserved its file. */
function storageBenchmarkFileCleanup(string $path, array $identity): bool
{
    // clearstatcache() can throw on malformed paths even with warnings suppressed.
    if ($path === '' || pmssFilesystemPathHasNulByte($path)) return false;
    clearstatcache(true, $path);
    $current = @lstat($path);
    // Matching malformed fields must never authorize removal; retain signed/zero integer identities.
    return is_array($current)
        && is_int($current['dev'] ?? null) && is_int($current['ino'] ?? null)
        && is_int($identity['dev'] ?? null) && is_int($identity['ino'] ?? null)
        && pmssFilesystemStatSameInode($current, $identity) && @unlink($path) === true;
}

/**
 * Make SIGTERM, SIGINT and SIGHUP a normal exit, so the shutdown cleanup of the reserved file runs.
 * Without a handler PHP dies on the signal with neither shutdown functions nor finally blocks, and
 * the preallocated file (up to --size, default 500G) stays behind. No pcntl: behaviour is unchanged.
 */
function storageBenchmarkSignalExitInstall(): void
{
    if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) return;
    pcntl_async_signals(true);
    foreach (['SIGTERM', 'SIGINT', 'SIGHUP'] as $name) {
        // Only native success certifies shutdown protection before preallocation.
        if (defined($name) && @pcntl_signal(constant($name), static function (int $signal): void { exit(128 + $signal); }) !== true) {
            throw new \RuntimeException('Unable to install benchmark signal handler for '.$name);
        }
    }
}

function storageBenchmarkRunFileTests(string $targetDir, string $jsonLog, string $runTs, string $label, string $runId, string $mntDev, string $fs, int $requested, int $runtime): array
{
    // Reject unusable work before probes, reservation or potentially large preallocation.
    if ($requested <= 0) storageBenchmarkFail("Insufficient free space.\n");
    if ($runtime <= 0) storageBenchmarkFail("Error: --runtime must be a positive integer.\n");
    // Keep direct callers behind the CLI's raw target guard before df or preallocation.
    // Shell quoting cannot prevent a df option; failed matching cannot certify safe raw bytes.
    if ($targetDir === '' || $targetDir[0] === '-' || preg_match('/[\r\n\0]/', $targetDir) !== 0) {
        storageBenchmarkFail("Error: unsafe target directory: {$targetDir}\n");
    }
    $free = (int) storageBenchmarkRequireCommandField('df -PB1 '.escapeshellarg($targetDir).' | awk '.escapeshellarg('NR==2 {print $4}'), 'free space', true);
    $use = (int) min($requested, floor($free * 0.8));
    if ($use <= 0) storageBenchmarkFail("Insufficient free space.\n");
    $testFile = rtrim($targetDir, '/').'/pmss-fio-'.bin2hex(random_bytes(4)).'.dat';
    $testFileIdentity = storageBenchmarkFileReserve($testFile);
    if ($testFileIdentity === null) storageBenchmarkFail("Error: failed to reserve benchmark file.\n");
    try {
        register_shutdown_function(static function () use ($testFile, $testFileIdentity): void {
            storageBenchmarkFileCleanup($testFile, $testFileIdentity);
        });
        // Registered first: a signal must never arrive while the file has no cleanup.
        storageBenchmarkSignalExitInstall();
        if (pmssCommandPath('fallocate') !== '' && runCommand('fallocate -l '.$use.' '.escapeshellarg($testFile)) !== 0) storageBenchmarkFail("Error: failed to preallocate benchmark file.\n");
        $summary = [];
        foreach (storageBenchmarkFioJobsRun($jsonLog, $testFile, $use, $runtime, storageBenchmarkFileJobs($runtime),
            storageBenchmarkEntryBase($runTs, $label, $runId) + ['target_dir' => $targetDir, 'device' => $mntDev, 'filesystem' => $fs],
            array_fill_keys(['rw', 'rwmixread', 'bs', 'bssplit', 'iodepth', 'numjobs', 'direct', 'runtime'], null) + ['size_bytes' => $use]) as $name => $res) {
            if ($res['ok']) $summary[] = [$name, $res['result']['read_bw_MBps'], $res['result']['write_bw_MBps'], $res['result']['read_iops'], $res['result']['write_iops'], $res['result']['read_p95_ms'], $res['result']['write_p95_ms']];
        }
        return $summary;
    } finally {
        // Release the reserved inode before a caller can catch a benchmark failure.
        // Keep the shutdown retry for exit paths and failed cleanup attempts.
        storageBenchmarkFileCleanup($testFile, $testFileIdentity);
    }
}
