<?php
/** Iostat supplemental probes and ordered snapshot assembly. @license GPL-3.0-only */
require_once dirname(__DIR__).'/systemStats.php';
require_once __DIR__.'/sample.php';

/**
 * Read node-level I/O pressure (PSI) full avg300 from /proc/pressure/io.
 *
 * full_avg300 = percentage of the last 300s that ALL non-idle tasks were stalled
 * on I/O — the sustained saturation signal read by outside capacity checks.
 * Returns null when PSI is unavailable (kernel <4.20 / CONFIG_PSI=n) so a reader
 * treats it as "no signal" and falls back to its other gates (fail-safe: a missing
 * value must never gate provisioning closed).
 *
 * @return float|null
 */
function pmssDiskIostatReadPsiFullAvg300(string $psiPath = '/proc/pressure/io'): ?float
{
    // Unusable selectors cannot identify kernel evidence; do not probe them.
    if ($psiPath === '' || pmssFilesystemPathHasNulByte($psiPath)) return null;
    // Unknown readability evidence cannot authorize a kernel-record read.
    $raw = is_readable($psiPath) === true ? @file_get_contents($psiPath) : false;
    // Share validation while retaining this consumer's unrounded scalar result.
    return is_string($raw) ? pmssSystemStatsPsiMetricFromRaw($raw, 'full', 'avg300') : null;
}

/**
 * Read median ioping latency to /home in milliseconds for outside I/O-health checks.
 *
 * Reuses the canonical pmssSystemStatsIopingMs() probe (DRY) rather than parsing it
 * positionally out of system-stats.log (which would reintroduce the column-shift
 * fragility class). Returns null when ioping is unavailable or the probe yields 'na'
 * so a reader treats a missing measurement as no-signal (fail-safe — never gates
 * provisioning on an absent value, in EITHER direction).
 *
 * @return float|null
 */
function pmssDiskIostatReadIopingHomeMs(): ?float
{
    $raw = pmssSystemStatsIopingMs('/home');           // e.g. "0.2ms" or "na"
    // A successful status and textual capture must both establish the latency.
    if (!is_string($raw) || preg_match('/\A([0-9]+(?:\.[0-9]+)?)ms\z/', $raw, $matches) !== 1
        || !is_array($matches) || !is_string($matches[1] ?? null)) {
        return null;
    }
    return pmssFiniteFloat($matches[1]);
}

/** Read host-only contention evidence; missing kernel interfaces stay nullable. */
function pmssDiskIostatReadContention(string $procRoot = '/proc'): array
{
    // An empty root must not select unrelated files directly below /.
    if ($procRoot === '' || pmssFilesystemPathHasNulByte($procRoot)) {
        return array_fill_keys(['psiSomeAvg300', 'procsBlocked', 'dirtyKb', 'writebackKb', 'mdSyncActive'], null);
    }
    $psi = pmssReadRegularFileContents($procRoot.'/pressure/io');
    $stat = pmssReadRegularFileContents($procRoot.'/stat');
    $md = pmssReadRegularFileContents($procRoot.'/mdstat');
    // A matching field cannot certify a kernel record corrupted elsewhere.
    if ($stat !== null && strpos($stat, "\0") !== false) $stat = null;
    if ($md !== null && strpos($md, "\0") !== false) $md = null;
    $memory = pmssProcMeminfoFieldsRead($procRoot.'/meminfo');
    $blocked = null;
    if ($stat !== null && preg_match('/^procs_blocked[ \t]+([0-9]+)[ \t]*\r?$/m', $stat, $match) === 1
        && is_array($match) && is_string($match[1] ?? null)) {
        $blocked = pmssUnsignedDecimalIntParse($match[1]);
    }
    $result = ['psiSomeAvg300' => $psi === null ? null : pmssSystemStatsPsiMetricFromRaw($psi, 'some', 'avg300'),
        'procsBlocked' => $blocked, 'dirtyKb' => $memory['Dirty'] ?? null, 'writebackKb' => $memory['Writeback'] ?? null,
        'mdSyncActive' => null];
    // Keep RAID matching after sibling projection; an error cannot certify inactivity.
    if ($md !== null) {
        $matched = preg_match('/\b(?:resync|recovery|check|reshape)\s*=/', $md);
        if ($matched === 0 || $matched === 1) $result['mdSyncActive'] = $matched === 1;
    }
    return $result;
}

/** Append host probes and metadata to the parsed fields in legacy serialization order. */
function pmssDiskIostatParseLatestSample(string $iostatRaw, int $deviceCount, ?int $timestamp = null): array
{
    return pmssDiskIostatParseSampleFields($iostatRaw) + [
        'psiFullAvg300' => pmssDiskIostatReadPsiFullAvg300(),
        'psiMemFullAvg300' => pmssDiskIostatReadPsiFullAvg300('/proc/pressure/memory'),
        'psiCpuFullAvg300' => pmssDiskIostatReadPsiFullAvg300('/proc/pressure/cpu'),
        'iopingHomeMs' => pmssDiskIostatReadIopingHomeMs(),
        'diskQuantity' => $deviceCount, 'time' => $timestamp ?? time(),
    ] + pmssDiskIostatParseCpuFields($iostatRaw) + pmssDiskIostatReadContention();
}
