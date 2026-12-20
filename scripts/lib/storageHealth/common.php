<?php
/**
 * Shared helpers for storage health snapshot/reporting.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../runtime.php';
require_once __DIR__.'/reportModel.php';

/**
 * Parse the common `lsblk -dn` disk inventory format used by storage tools.
 * Omit rows with malformed rotational flags rather than inventing a disk class.
 *
 * @return array<int, array<string, mixed>>
 */
function pmssStorageHealthDiskInventoryFromLsblk(string $lsblkOut): array
{
    // Corrupt inventory cannot authorize device probes; trim() can hide edge NULs.
    if (pmssFilesystemPathHasNulByte($lsblkOut)) return [];
    $disks = [];
    foreach (pmssConfigTextRows($lsblkOut, 3, []) as $parts) {
        $kname = (string) $parts[0];
        // KNAME comes from lsblk; reject shell/path syntax before composing /dev/<name>.
        if ($kname === '' || $kname === '.' || $kname === '..' || preg_match('/^[A-Za-z0-9._!+-]+$/D', $kname) !== 1) continue;
        if ($parts[1] !== 'disk' || strpos($kname, 'loop') === 0 || strpos($kname, 'ram') === 0) continue;
        // Match mounted-device inspection: only observed 0/1 flags can select disk policy.
        if (!in_array($parts[2], ['0', '1'], true)) continue;
        $disks[] = ['path' => '/dev/'.$kname, 'kname' => $kname, 'rota' => (int) $parts[2], 'model' => implode(' ', array_slice($parts, 3, max(0, count($parts) - 5))), 'serial' => (string) ($parts[count($parts) - 2] ?? ''), 'size' => (string) ($parts[count($parts) - 1] ?? '')];
    }
    return $disks;
}

/**
 * Read disk inventory only after lsblk reports a clean exit.
 *
 * @return array<int, array<string, mixed>>
 */
function pmssStorageHealthDiskInventoryRead(): array
{
    $result = pmssCommandCapture('lsblk -dn -o KNAME,TYPE,ROTA,MODEL,SERIAL,SIZE', 30);
    // Validate before casts: malformed capture fields cannot authorize device probes.
    if (!is_array($result) || ($result['rc'] ?? null) !== 0
        || !is_string($result['stdout'] ?? null)) return [];
    return pmssStorageHealthDiskInventoryFromLsblk((string) ($result['stdout'] ?? ''));
}

/**
 * Read the latest entry per (kind, device/array) key from a JSONL file.
 *
 * @return array<string, array<string, mixed>>
 */
function pmssStorageHealthReadLastEntries(string $path): array
{
    $last = [];
    pmssJsonLineFileEach($path, static function (array $entry) use (&$last): void {
        $kind = $entry['kind'] ?? '';
        $device = $entry['device'] ?? ($entry['array'] ?? 'global');
        // Containers and NUL-corrupted JSON strings cannot name a history key; retain scalar coercion.
        foreach ([$kind, $device] as $value) {
            if (!is_scalar($value) || (is_string($value) && pmssFilesystemPathHasNulByte($value))) return;
        }
        // Reports cast this metadata to text; corrupt records must not replace usable history.
        foreach (['timestamp', 'severity', 'kname', 'size', 'model', 'array', 'level', 'state', 'detail', 'operation', 'message'] as $field) {
            if (isset($entry[$field]) && (!is_scalar($entry[$field])
                || (is_string($entry[$field]) && pmssFilesystemPathHasNulByte($entry[$field])))) return;
        }
        // Validate only nested fields the table consumes; unused extension data stays intact.
        if (in_array($kind, ['smart', 'nvme', 'fs'], true) && is_array($entry['flags'] ?? null)) {
            foreach ($entry['flags'] as $flag) {
                if (($flag !== null && !is_scalar($flag))
                    || (is_string($flag) && pmssFilesystemPathHasNulByte($flag))) return;
            }
        }
        $metrics = is_array($entry['metrics'] ?? null) ? $entry['metrics'] : [];
        $textFields = $kind === 'fs' ? ['free_percent', 'inode_free_percent'] : ($kind === 'smart' ? ['health'] : []);
        foreach ($textFields as $field) {
            if (isset($metrics[$field]) && (!is_scalar($metrics[$field])
                || (is_string($metrics[$field]) && pmssFilesystemPathHasNulByte($metrics[$field])))) return;
        }
        // Boolean operands retain legacy arithmetic; numeric overflow cannot certify free space.
        if ($kind === 'fs' && isset($metrics['free_bytes'])
            && !is_bool($metrics['free_bytes']) && pmssFiniteFloat($metrics['free_bytes']) === null) return;
        $last[(string) $kind.'::'.(string) $device] = $entry;
    });
    return $last;
}

/**
 * Bind a probe lock to the external storage command, not to the PHP wrapper.
 *
 * A probe can outlive the timeout wrapper while blocked in device I/O. Keeping
 * the lock on the exec'd probe prevents the next snapshot from launching a
 * competing probe for the same device while allowing other devices through.
 *
 * @return array{command:string,lock_exit_code:int}
 */
function pmssStorageHealthProbeCommand(string $kind, string $kname, string $command): array
{
    $flock = pmssCommandPath('flock');
    if ($flock === ''
        || preg_match('/^[A-Za-z0-9._!+-]+$/D', $kind) !== 1
        || preg_match('/^[A-Za-z0-9._!+-]+$/D', $kname) !== 1) {
        return ['command' => $command, 'lock_exit_code' => 0];
    }

    return [
        'command' => escapeshellarg($flock).' -xn -E 75 '.escapeshellarg(pmssRuntimeLockPath('pmss-storage-'.$kind.'-'.$kname.'.lock')).' '.$command,
        'lock_exit_code' => 75,
    ];
}
