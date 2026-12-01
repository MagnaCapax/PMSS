<?php
/** Read cgroup-v1 blkio totals and select their BFQ or throttle accounting family. */
require_once __DIR__.'/v1Counters.php';
require_once __DIR__.'/v1Devices.php';

/**
 * Sum the Read/Write rows of a v1 blkio per-device file.
 * Totals must stay below the counter sentinel; an unrepresentable sum is absent.
 * With $devices (major:minor => true), only rows of those devices count (#1297).
 */
function pmssResourceLogReadBlkioReadWrite(string $path, ?array $devices = null): ?array
{
    $totals = null;
    foreach (pmssTextLines(pmssReadRegularFileContents($path) ?? '') as $line) {
        // Require major:minor devices; reject NULs before trim() can hide corruption.
        if (pmssFilesystemPathHasNulByte($line)
            || preg_match('/^([0-9]+:[0-9]+)\s+(Read|Write)\s+([0-9]+)$/', trim($line), $m) !== 1) continue;
        // Unscoped totals need the same representable device IDs as scoped totals.
        $device = pmssResourceLogDeviceKey($m[1]);
        if ($device === null || ($devices !== null && !isset($devices[$device]))) continue;
        $value = pmssUnsignedDecimalIntParse($m[3]);
        if ($value === null || $value >= PMSS_RESOURCE_COUNTER_SENTINEL) continue;
        $direction = $m[2] === 'Read' ? 'read' : 'write';
        $totals = $totals ?? ['read' => 0, 'write' => 0];
        // Check before addition: integer overflow becomes a float and can later cast negative.
        if ($value >= PMSS_RESOURCE_COUNTER_SENTINEL - $totals[$direction]) return null;
        $totals[$direction] += $value;
    }

    return $totals;
}

/**
 * Read v1 per-cgroup blkio Read/Write totals, preferring the BFQ accounting file.
 *
 * Under the fleet-default BFQ scheduler (rotational/md hosts) the real per-cgroup I/O lands
 * in blkio.bfq.*; blkio.throttle.* exists but stays all-zero unless an explicit throttle
 * policy is applied (#467/#707). "Whichever is non-null" is WRONG — the throttle file is
 * present-but-zero under BFQ and would win, reproducing the zero-metering bug. Prefer bfq
 * when it carries data; fall back to throttle for non-BFQ hosts (SSD/nvme) where the bfq
 * file is absent. Recursive counters include processes in nested systemd user services.
 * Returns the read source label so the delta path can guard a source switch.
 *
 * @return array{read:int,write:int,source:string}|null
 */
function pmssResourceLogReadBlkioBytesWithSource(string $blkioSliceDir, string $bfqFile = 'blkio.bfq.io_service_bytes_recursive', string $throttleFile = 'blkio.throttle.io_service_bytes_recursive', ?array $devices = null): ?array
{
    // An unusable directory must not select counter files from the working directory.
    if ($blkioSliceDir === '' || pmssFilesystemPathHasNulByte($blkioSliceDir)) return null;
    // Validate both source names before BFQ can hide a malformed fallback request.
    foreach ([$bfqFile, $throttleFile] as $file) {
        if ($file === '' || pmssFilesystemPathHasNulByte($file)) return null;
    }
    $bfq = pmssResourceLogReadBlkioReadWrite($blkioSliceDir.$bfqFile, $devices);
    if ($bfq !== null && ($bfq['read'] > 0 || $bfq['write'] > 0)) return $bfq + ['source' => 'bfq'];
    $throttle = pmssResourceLogReadBlkioReadWrite($blkioSliceDir.$throttleFile, $devices);
    if ($throttle !== null && ($bfq === null || $throttle['read'] > 0 || $throttle['write'] > 0)) return $throttle + ['source' => 'throttle'];
    // Both absent or genuinely zero: keep a stable source label from whichever file exists so
    // an idle user does not thrash io_source (which would force a spurious reseed each sample).
    return $bfq === null ? null : $bfq + ['source' => 'bfq'];
}
