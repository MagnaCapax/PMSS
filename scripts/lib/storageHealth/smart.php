<?php
/**
 * SMART device observation; text parsing lives in deviceParse.php.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/deviceParse.php';

/**
 * @param array<string, mixed> $disk
 * @param array<string, mixed> $last
 * @return array<string, mixed>
 */
function pmssStorageHealthSnapshotSmart(array $disk, array $last, string $timestamp): array
{
    $invalidDisk = !is_scalar($disk['path'] ?? null);
    // Refuse malformed inventory before conversions, including in the failure entry.
    foreach (['path', 'kname', 'model', 'serial', 'rota', 'size'] as $field) {
        if (isset($disk[$field]) && !is_scalar($disk[$field])) {
            unset($disk[$field]);
            $invalidDisk = true;
        }
    }
    $dev = (string) ($disk['path'] ?? '');
    // Refuse unusable path bytes before filesystem access or shell quoting.
    // A readable relative filename can still become a smartctl option after shell quoting.
    $failure = $invalidDisk || $dev === '' || pmssFilesystemPathHasNulByte($dev) || strpos($dev, '-') === 0
        || !is_readable($dev) ? ['device_unreadable', 'device unreadable']
        : (pmssCommandPath('smartctl') === '' ? ['smartctl_missing', 'smartctl missing'] : null);
    if ($failure !== null) {
        return pmssStorageHealthEntryFinalize(pmssStorageHealthDeviceEntryBuild('smart', $disk, $timestamp, 1), [$failure[0]], $failure[1]);
    }

    $probe = pmssStorageHealthProbeCommand('smart', (string) ($disk['kname'] ?? ''), 'smartctl -n standby -H -A -i '.escapeshellarg($dev));
    $res = pmssCommandCapture($probe['command'], 25);
    $out = $res['stdout']."\n".$res['stderr'];
    // Corrupt probe text cannot prove health, even when it contains a valid line.
    if (trim($out) === '' || pmssFilesystemPathHasNulByte($out)) {
        $locked = $probe['lock_exit_code'] !== 0 && (int) $res['rc'] === $probe['lock_exit_code'];
        return pmssStorageHealthEntryFinalize(pmssStorageHealthDeviceEntryBuild('smart', $disk, $timestamp, 1),
            [$locked ? 'smartctl_probe_locked' : 'smartctl_empty'], $locked ? 'smartctl probe already running' : 'smartctl produced no output');
    }

    $prevMetrics = $last['smart::'.$dev]['metrics'] ?? null;
    // Invalid persisted metrics mean no history, as in the NVMe backend.
    $prevMetrics = is_array($prevMetrics) ? $prevMetrics : null;
    if (isset($prevMetrics['udma_crc']) && !isset($prevMetrics['link_errors'])) {
        $prevMetrics['link_errors'] = $prevMetrics['udma_crc'];
    }

    $entry = pmssStorageHealthParseSmartctlOutput($out, $disk, $prevMetrics, $timestamp);
    return $res['rc'] === 124
        ? pmssStorageHealthEntryFinalize($entry, array_merge($entry['flags'], ['smartctl_timeout'])) : $entry;
}
