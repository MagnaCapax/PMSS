<?php
/**
 * RAID storage-health snapshot, status, and customer notice helpers.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/common.php';

// Load only the shipped root-owned skeleton, never an account's writable copy.
$pmssStorageRaidDisplay = dirname(__DIR__, 3).'/etc/skel/www/storageHealthRaidDisplay.php';
if (!is_file($pmssStorageRaidDisplay) || is_link($pmssStorageRaidDisplay)) {
    throw new RuntimeException('Storage RAID display helper unavailable');
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0
    && (fileowner($pmssStorageRaidDisplay) !== 0 || (fileperms($pmssStorageRaidDisplay) & 0022) !== 0
        || fileowner(dirname($pmssStorageRaidDisplay)) !== 0 || (fileperms(dirname($pmssStorageRaidDisplay)) & 0022) !== 0)) {
    throw new RuntimeException('Unsafe storage RAID display helper ownership');
}
require_once $pmssStorageRaidDisplay;
unset($pmssStorageRaidDisplay);
require_once __DIR__.'/raidParse.php';
require_once __DIR__.'/raidHome.php';

/**
 * Read array status from mdstat and probe write-intent bitmaps without changing arrays.
 *
 * @return array<int, array<string, mixed>>
 */
function pmssStorageHealthSnapshotRaid(string $timestamp, string $mdstatPath = '/proc/mdstat'): array
{
    // Invalid paths must use the same empty snapshot as an unavailable proc file.
    if ($mdstatPath === '' || pmssFilesystemPathHasNulByte($mdstatPath)) {
        return [];
    }
    $mdstat = @file_get_contents($mdstatPath);
    // Require observed text before typed helpers can coerce values or invoke conversion hooks.
    // Corrupt proc text must not become plausible arrays after line trimming.
    if (!is_string($mdstat) || pmssFilesystemPathHasNulByte($mdstat)) {
        return [];
    }
    $entries = pmssStorageHealthRaidEntriesParse($mdstat, $timestamp);
    foreach ($entries as &$entry) {
        // A stripe has no redundancy to resync and cannot carry a bitmap.
        if ($entry['level'] === 'raid0') {
            $entry['write_intent_bitmap'] = null;
            continue;
        }
        $probe = pmssStorageHealthProbeCommand('raid', $entry['array'], 'mdadm --detail '.escapeshellarg('/dev/'.$entry['array']));
        // Shared capture owns the process-group deadline, kill-after and timeout event.
        $result = pmssCommandCapture('LC_ALL=C '.$probe['command'], 30);
        // Unusable captures leave this bitmap unknown without stopping later arrays.
        $entry = pmssStorageHealthRaidBitmapApply($entry,
            is_array($result) && ($result['rc'] ?? null) === 0 && is_string($result['stdout'] ?? null)
                ? pmssStorageHealthRaidBitmapParse($result['stdout']) : null);
    }
    return $entries;
}
