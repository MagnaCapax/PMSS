<?php
/** SMART/NVMe device eligibility, record metadata and bounded probe acquisition. @license GPL-3.0-only */

require_once __DIR__.'/common.php';
require_once __DIR__.'/deviceParse.php';

/** Identify malformed metadata without conversions; path is required, optional nulls keep defaults. */
function pmssStorageHealthDiskInvalidFields(array $disk): array
{
    $invalid = is_scalar($disk['path'] ?? null) ? [] : ['path'];
    foreach (['kname', 'model', 'serial', 'rota', 'size'] as $field) {
        if (isset($disk[$field]) && !is_scalar($disk[$field])) $invalid[] = $field;
    }
    return $invalid;
}

/**
 * @param array<string, mixed> $disk
 * @param array<string, mixed> $last
 * @return array<string, mixed>
 */
function pmssStorageHealthSnapshotSmart(array $disk, array $last, string $timestamp): array
{
    // Refuse malformed inventory before conversions, including in the failure entry.
    $invalidFields = pmssStorageHealthDiskInvalidFields($disk);
    foreach ($invalidFields as $field) unset($disk[$field]);
    $dev = (string) ($disk['path'] ?? '');
    // Refuse unusable path bytes before filesystem access or shell quoting.
    // A readable relative filename can still become a smartctl option after shell quoting.
    // Only native readability evidence may authorize command lookup and a device probe.
    $failure = $invalidFields !== [] || $dev === '' || pmssFilesystemPathHasNulByte($dev) || strpos($dev, '-') === 0
        || is_readable($dev) !== true ? ['device_unreadable', 'device unreadable']
        : (pmssCommandPath('smartctl') === '' ? ['smartctl_missing', 'smartctl missing'] : null);
    if ($failure !== null) {
        return pmssStorageHealthEntryFinalize(pmssStorageHealthDeviceEntryBuild('smart', $disk, $timestamp, 1), [$failure[0]], $failure[1]);
    }

    $probe = pmssStorageHealthProbeCommand('smart', (string) ($disk['kname'] ?? ''), 'smartctl -n standby -H -A -i '.escapeshellarg($dev));
    $res = pmssCommandCapture($probe['command'], 25);
    // Validate before concatenation; malformed streams must not invoke conversions.
    $valid = is_array($res) && is_int($res['rc'] ?? null)
        && is_string($res['stdout'] ?? null) && is_string($res['stderr'] ?? null);
    $out = $valid ? $res['stdout']."\n".$res['stderr'] : '';
    // Corrupt probe text cannot prove health, even when it contains a valid line.
    if (trim($out) === '' || pmssFilesystemPathHasNulByte($out)) {
        $locked = $valid && $probe['lock_exit_code'] !== 0 && $res['rc'] === $probe['lock_exit_code'];
        return pmssStorageHealthEntryFinalize(pmssStorageHealthDeviceEntryBuild('smart', $disk, $timestamp, 1),
            [$locked ? 'smartctl_probe_locked' : 'smartctl_empty'], $locked ? 'smartctl probe already running' : 'smartctl produced no output');
    }

    // A malformed history record is absent history, not an object to inspect or invoke.
    $previous = $last['smart::'.$dev] ?? null;
    $prevMetrics = is_array($previous) ? ($previous['metrics'] ?? null) : null;
    // Invalid persisted metrics mean no history, as in the NVMe backend.
    $prevMetrics = is_array($prevMetrics) ? $prevMetrics : null;
    if (isset($prevMetrics['udma_crc']) && !isset($prevMetrics['link_errors'])) {
        $prevMetrics['link_errors'] = $prevMetrics['udma_crc'];
    }

    $entry = pmssStorageHealthParseSmartctlOutput($out, $disk, $prevMetrics, $timestamp);
    return $res['rc'] === 124
        ? pmssStorageHealthEntryFinalize($entry, array_merge($entry['flags'], ['smartctl_timeout'])) : $entry;
}

/**
 * @param array<string, mixed> $disk
 * @param array<string, mixed> $last
 * @return array<string, mixed>|null
 */
function pmssStorageHealthSnapshotNvme(array $disk, array $last, string $timestamp): ?array
{
    // Malformed inventory values must not warn or invoke object conversion hooks.
    if (pmssStorageHealthDiskInvalidFields($disk) !== []) return null;
    $dev = (string) $disk['path'];
    // Corrupt paths use the unavailable result before shell quoting can throw.
    // Quoting cannot turn a leading dash into an operand; refuse it before command lookup.
    if (strpos($dev, '-') === 0 || pmssFilesystemPathHasNulByte($dev)
        || strpos($dev, 'nvme') === false || pmssCommandPath('nvme') === '') {
        return null;
    }

    $probe = pmssStorageHealthProbeCommand('nvme', (string) ($disk['kname'] ?? ''), 'nvme smart-log '.escapeshellarg($dev).' 2>/dev/null');
    $result = pmssCommandCapture($probe['command'], 20);
    // Malformed captures, failed probes or corrupt text cannot certify metrics.
    if (!is_array($result) || ($result['rc'] ?? null) !== 0 || !is_string($result['stdout'] ?? null)
        || $result['stdout'] === '' || pmssFilesystemPathHasNulByte($result['stdout'])) {
        return null;
    }

    // Validate the record before nested access, retaining the no-history metric fallback.
    $previous = $last['nvme::'.$dev] ?? null;
    $previous = is_array($previous) ? ($previous['metrics'] ?? null) : null;
    return pmssStorageHealthParseNvmeOutput($result['stdout'], $disk, is_array($previous) ? $previous : null, $timestamp);
}
