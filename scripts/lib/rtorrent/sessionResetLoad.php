<?php
/** Host CPU starvation gate for automatic rTorrent session resets (ADR 0396). @license GPL-3.0-only */

require_once __DIR__.'/../systemStats/parse.php';

/** CPU pressure (PSI some avg60, percent) from which a start failure says more about the host than the session. */
const PMSS_RTORRENT_SESSION_RESET_CPU_PSI_PERCENT = 40.0;

/** CPU share the hypervisor withheld (steal, percent) from which the reset waits. */
const PMSS_RTORRENT_SESSION_RESET_CPU_STEAL_PERCENT = 25.0;

/** Seconds one load verdict serves every account of a watchdog pass; the load is the host's, not the account's. */
const PMSS_RTORRENT_SESSION_RESET_CPU_VERDICT_SECONDS = 30;

/** Oldest diskIostat snapshot (written every 5 minutes) that still stands for the host's steal. */
const PMSS_RTORRENT_SESSION_RESET_IOSTAT_MAX_AGE_SECONDS = 600;

/**
 * Describe CPU starvation of this host, or return '' when none is measured.
 *
 * Starts that fail while the host cannot give the account CPU (reboot storm, overcommitted
 * hypervisor) say nothing about the session. A load that cannot be measured counts as starved,
 * like any failed measurement of ADR 0215; a kernel without pressure files is judged on steal alone.
 * One verdict is kept for a short while: a pass over many accounts measures once, not once per account.
 *
 * @param string        $procRoot Proc filesystem root; tests pass a fixture tree.
 * @param callable|null $pause    Receives the sample length in microseconds; tests replace the sleep.
 * @param string        $iostat   The diskIostat snapshot whose 120 second steal average is read when fresh.
 *
 * @return string Reason for the log line, or '' when the host is not starved.
 */
function pmssCheckRtorrentSessionResetHostStarvation(
    string $procRoot = '/proc',
    ?callable $pause = null,
    string $iostat = '/var/run/pmss/iostat'
): string {
    static $verdicts = [];
    $key = $procRoot.'|'.$iostat;
    $now = time();
    if (!isset($verdicts[$key]) || $now - $verdicts[$key][0] >= PMSS_RTORRENT_SESSION_RESET_CPU_VERDICT_SECONDS) {
        $verdicts[$key] = [$now, pmssRtorrentHostCpuStarvationRead($procRoot, $pause, $iostat)];
    }

    return $verdicts[$key][1];
}

/** Measure: pressure first, then steal from the diskIostat average or, without a fresh one, a one second sample. */
function pmssRtorrentHostCpuStarvationRead(string $procRoot, ?callable $pause, string $iostat): string
{
    $pressure = pmssReadRegularFileContents($procRoot.'/pressure/cpu');
    $some = $pressure === null ? null : pmssSystemStatsPsiMetricFromRaw($pressure, 'some', 'avg60');
    if ($some !== null && $some >= PMSS_RTORRENT_SESSION_RESET_CPU_PSI_PERCENT) {
        return 'host CPU starved (cpu pressure some avg60 '.number_format($some, 1, '.', '').'% >= '.PMSS_RTORRENT_SESSION_RESET_CPU_PSI_PERCENT.'%)';
    }

    // Guest PSI does not count time the hypervisor takes away, so steal is read on its own.
    $steal = pmssRtorrentHostStealFromIostat($iostat) ?? pmssRtorrentHostStealSampled($procRoot, $pause);
    if ($steal === null) return 'host CPU load could not be measured';
    if ($steal >= PMSS_RTORRENT_SESSION_RESET_CPU_STEAL_PERCENT) {
        return 'host CPU starved (cpu steal '.number_format($steal, 1, '.', '').'% >= '.PMSS_RTORRENT_SESSION_RESET_CPU_STEAL_PERCENT.'%)';
    }

    return '';
}

/** Steal percent averaged by the diskIostat cron over 120 seconds, or null when its snapshot is missing, unreadable or old. */
function pmssRtorrentHostStealFromIostat(string $snapshot): ?float
{
    $data = pmssReadSerializedArrayFile($snapshot);
    if ($data === null || !is_numeric($data['cpuStealPct'] ?? null) || !is_int($data['time'] ?? null)) return null;
    $age = time() - $data['time'];
    $steal = (float) $data['cpuStealPct'];

    return $age >= 0 && $age <= PMSS_RTORRENT_SESSION_RESET_IOSTAT_MAX_AGE_SECONDS && $steal >= 0 && $steal <= 100 ? $steal : null;
}

/** Steal percent over a one second /proc/stat sample, or null when it cannot be taken. */
function pmssRtorrentHostStealSampled(string $procRoot, ?callable $pause): ?float
{
    $before = pmssSystemStatsCpuCountersFromRaw(pmssReadRegularFileContents($procRoot.'/stat'));
    $pause === null ? usleep(1000000) : $pause(1000000);
    $after = pmssSystemStatsCpuCountersFromRaw(pmssReadRegularFileContents($procRoot.'/stat'));

    // Fields 0-7 (user, nice, system, idle, iowait, irq, softirq, steal) add up to elapsed CPU time.
    $total = isset($before[7], $after[7]) ? array_sum(array_slice($after, 0, 8)) - array_sum(array_slice($before, 0, 8)) : 0;

    return $total > 0 ? max(0, $after[7] - $before[7]) * 100 / $total : null;
}
