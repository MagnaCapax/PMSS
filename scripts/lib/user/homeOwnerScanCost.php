<?php
/**
 * Cost control and cost record of the account-home ownership scan (ADR 0359): the host io pressure gate
 * that starts no home walk while the host is busy, and the run's own runtime, entries-per-second
 * estimate and pressure figures that go into the summary.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../runtime.php';
require_once __DIR__.'/../systemStats/parse.php';

/**
 * Host io PSI `full avg60` at which no home is started: 15 is the level PMSS already calls busy
 * (`busyPressure` in `dynamicIopsPolicy.php`, where per-account read caps shrink), and ADR 0225 records
 * 50-60 on avg60 as a saturated host. The scan waits and looks again; it never starts a walk above it.
 */
const PMSS_HOME_OWNER_SCAN_PSI_FULL_AVG60_MAX = 15.0;

/** Seconds between looks at the pressure while the host is above the limit. */
const PMSS_HOME_OWNER_SCAN_PSI_WAIT_SECONDS = 300;

/** Host io pressure now: `full` avg60 in percent and the `full` total in microseconds; null when the kernel has no PSI. */
function pmssHomeOwnerScanPsi(): ?array
{
    $raw = @file_get_contents('/proc/pressure/io');
    return is_string($raw) ? ['avg60' => pmssSystemStatsPsiMetricFromRaw($raw, 'full', 'avg60'),
        'total' => pmssSystemStatsPsiMetricFromRaw($raw, 'full', 'total')] : null;
}

/** Inodes in use on the /home filesystem, the denominator of the entries-per-second estimate; null when unreadable. */
function pmssHomeOwnerScanInodesUsed(): ?int
{
    $result = pmssCommandCapture("stat -f -c '%c %d' /home", 30);
    return $result['rc'] === 0 && preg_match('/^(\d+) (\d+)$/', trim($result['stdout']), $m) === 1 ? max(0, (int) $m[1] - (int) $m[2]) : null;
}

/**
 * True when a home may be started: io pressure is below the limit, waiting for it to fall while budget remains.
 * An unreadable pressure (no PSI) cannot gate and lets the walk go; the run records it as null.
 */
function pmssHomeOwnerScanQuiet(array $io, ?float $limit, int $deadline, int &$waited): bool
{
    while ($limit !== null && (($psi = $io['psi']()['avg60'] ?? null) !== null) && $psi >= $limit) {
        if ($io['now']() + PMSS_HOME_OWNER_SCAN_PSI_WAIT_SECONDS + 60 > $deadline) {
            return false;
        }
        $io['sleep'](PMSS_HOME_OWNER_SCAN_PSI_WAIT_SECONDS);
        $waited += PMSS_HOME_OWNER_SCAN_PSI_WAIT_SECONDS;
    }
    return true;
}

/** The run's own cost: runtime, estimated entries per second and host io pressure before, after and averaged over the run. */
function pmssHomeOwnerScanMetrics(array $counts, ?array $psiStart, ?array $psiEnd, ?int $inodes, int $walked, int $dirHomes, int $walkSeconds): array
{
    $runtime = max(0, $counts['finished_at'] - $counts['started_at']);
    $during = $psiStart !== null && $psiEnd !== null && $psiStart['total'] !== null && $psiEnd['total'] !== null && $runtime > 0
        ? round(max(0.0, $psiEnd['total'] - $psiStart['total']) / 1000000 / $runtime * 100, 2) : null;
    return ['runtime_seconds' => $runtime, 'walk_seconds' => $walkSeconds, 'home_inodes_used' => $inodes,
        'entries_per_second_estimate' => $inodes !== null && $walkSeconds > 0 && $dirHomes > 0 ? round($inodes * $walked / $dirHomes / $walkSeconds, 1) : null,
        'psi_full_avg60_start' => $psiStart['avg60'] ?? null, 'psi_full_avg60_end' => $psiEnd['avg60'] ?? null, 'psi_full_pct_over_run' => $during];
}
