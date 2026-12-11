<?php
/**
 * Disk iostat collection helpers for the cron snapshot task.
 *
 * The cron entry remains intentionally small while this library owns device
 * filtering, shell-boundary construction, parser compatibility, and checked
 * writes for the files read by outside statistics collectors.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/runtime.php';
require_once __DIR__.'/systemStats.php';   // for pmssSystemStatsIopingMs() — reused, not re-implemented (DRY)
pmssRequireRelativeFiles(__DIR__.'/diskIostat', ['devices.php', 'sample.php', 'observe.php', 'snapshot.php']);

// Leave startup and parser time while bounding the 120-second iostat interval.
const PMSS_DISK_IOSTAT_TIMEOUT_SECONDS = 180;

/** Main cron entry point; legacy fatal messages remain stdout-visible. */
function pmssDiskIostatMain(?callable $runner = null): int
{
    $iostatLogFile = '/var/run/pmss/iostat';
    $devices = pmssDiskIostatDiscoverDevices();

    $runner = $runner ?? static function (string $command): string {
        $result = pmssCommandCapture($command, PMSS_DISK_IOSTAT_TIMEOUT_SECONDS);
        // Failed probes can leave a parseable first sample; never publish it as fresh.
        // Array-like containers cannot supply native capture evidence through lookup hooks.
        $rc = is_array($result) ? ($result['rc'] ?? null) : null;
        // Malformed capture fields cannot certify success or invoke conversion hooks.
        if (!is_int($rc) || ($rc === 0 && !is_string($result['stdout'] ?? null))) {
            $rc = 1;
        }
        if ($rc !== 0) {
            throw new RuntimeException('Unable to collect iostat sample (rc='.$rc.')');
        }
        return (string) ($result['stdout'] ?? '');
    };

    try {
        $devices = pmssDiskIostatSampleDevices($devices);
        $iostatRaw = (string) $runner(pmssDiskIostatBuildCommand($devices));
        $iostat = pmssDiskIostatParseLatestSample($iostatRaw, max(1, count($devices)));
    } catch (RuntimeException $exception) {
        echo $exception->getMessage()."\n";
        return 0;
    }

    if (pmssDiskIostatWriteSnapshotFiles($iostatLogFile, $iostat, $iostatRaw) && !@copy($iostatLogFile, '/var/www/iostat')) {
        fwrite(STDERR, "Unable to copy iostat snapshot to /var/www/iostat\n");
    }
    return 0;
}
