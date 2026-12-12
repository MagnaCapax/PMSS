<?php
/** Host-statistics observations; parsers and log publication stay separate. @license GPL-3.0-only */
require_once __DIR__.'/parse.php';
require_once __DIR__.'/jbd2.php';

/**
 * Collect the bounded top-memory process summary while checking command rc.
 */
function pmssSystemStatsTopMemoryProcesses(?callable $runner = null): string
{
    $runner = $runner ?? static function (array &$output, int &$rc): void {
        exec('/bin/bash -o pipefail -c '.escapeshellarg('ps -eo comm=,rss= --sort=-rss | head -n 3'), $output, $rc);
    };

    $output = []; $rc = 1;
    try {
        $runner($output, $rc);
    } catch (Throwable $exception) {
        return 'na';
    }

    // A successful status cannot certify a malformed capture container for the typed parser.
    return $rc === 0 && is_array($output) ? pmssSystemStatsTopMemoryFromPsRows($output) : 'na';
}

/** Read one PSI file and degrade missing/unreadable hosts to `na`. */
function pmssSystemStatsPsiRead(string $path): string
{
    // Refuse malformed selectors before even checking filesystem readability.
    if ($path === '' || pmssFilesystemPathHasNulByte($path)) return 'na';
    // Only native readability success authorizes acquisition of a pressure record.
    return is_readable($path) === true ? pmssSystemStatsPsiFromRaw(pmssReadRegularFileContents($path)) : 'na';
}

/**
 * Format optional representative ioping latency for the stats log.
 *
 * PMSS_TEST_MODE reports `na` without probing: a real ioping run can last up to its 12 s work time per
 * target, so a hermetic test of the collector must never touch the disk (same switch that shortens the
 * collector's sampling window). Production never sets the flag and keeps the bounded probe of ADR 0274.
 */
function pmssSystemStatsIopingMs(string $path): string
{
    if (pmssTestModeEnabled()) return 'na';
    // Reject malformed selectors before the directory probe, as for PSI paths.
    if ($path === '' || pmssFilesystemPathHasNulByte($path)) return 'na';
    // Do not launch a disk probe on unknown directory evidence.
    $value = is_dir($path) === true ? pmssIopingMedianMs($path, true) : null;
    return $value === null ? 'na' : number_format($value, 1, '.', '').'ms';
}

/**
 * Read the jbd2 journal counters of the filesystem mounted at /home as the `jbd2_home` field.
 *
 * Resolves /home through mountinfo's major:minor to the kernel block name (the journal's
 * device name, which differs from the md/dm/nvme name shown by mount) and reads the single
 * matching /proc/fs/jbd2 directory. Not a separate ext3/ext4 mount, no journal directory, or any
 * unreadable step degrades to `na`. Paths are parameters only so tests stay hermetic.
 */
function pmssSystemStatsJbd2HomeRead(string $mountinfo = '/proc/self/mountinfo', string $sysDevBlock = '/sys/dev/block', string $jbd2Root = '/proc/fs/jbd2'): string
{
    // Suppression cannot turn malformed-path exceptions into the unavailable result.
    foreach ([$mountinfo, $sysDevBlock, $jbd2Root] as $path) {
        if ($path === '' || pmssFilesystemPathHasNulByte($path)) return 'na';
    }
    $majorMinor = pmssSystemStatsJbd2HomeDeviceFromMountinfo(pmssReadRegularFileContents($mountinfo));
    $link = $majorMinor === null ? false : @readlink($sysDevBlock.'/'.$majorMinor);
    // basename() must not hide corruption in the discarded sysfs link prefix.
    if (is_string($link) && ($link === '' || pmssFilesystemPathHasNulByte($link))) return 'na';
    $entries = is_string($link) ? @scandir($jbd2Root) : false;
    $directory = is_array($entries) ? pmssSystemStatsJbd2DirectoryFor(basename($link), $entries) : null;
    return $directory === null ? 'na' : pmssSystemStatsJbd2FromRaw(pmssReadRegularFileContents($jbd2Root.'/'.$directory.'/info'));
}
