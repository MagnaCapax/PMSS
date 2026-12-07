<?php
/** Host device resolution and storage observations for cgroup policy. @license GPL-3.0-only */
require_once __DIR__.'/../blockDeviceLeaves.php';
require_once __DIR__.'/../runtime.php';

/** Extract a safe block device name from a /dev path. */
function pmssCgroupPolicyBlockDeviceName(string $devicePath): ?string
{
    // Inspect the original bytes before trim/basename can hide a malformed path.
    if (strpos($devicePath, "\0") !== false) return null;
    $device = basename(trim($devicePath));
    return $device !== '.' && $device !== '..'
        && preg_match('/^[A-Za-z0-9._!+-]+\z/', $device) === 1 ? $device : null;
}

/** Return true when the /home source is an md device; derived caps wait for #623. */
function pmssCgroupPolicyHomeDeviceIsMdBacked(string $devicePath, string $sysClassBlock = '/sys/class/block'): bool
{
    if ($sysClassBlock === '' || strpos($sysClassBlock, "\0") !== false) return false;
    $device = pmssCgroupPolicyBlockDeviceName($devicePath);
    return $device !== null && (preg_match('/^md\d+\z/', $device) === 1
        || is_dir(rtrim($sysClassBlock, '/').'/'.$device.'/md'));
}

/** Detect the class of the single-device /home backing block device. */
function pmssCgroupPolicyHomeStorageClassResolve(string $devicePath, string $sysClassBlock = '/sys/class/block'): ?string
{
    // Missing or malformed sysfs roots are unknown before filesystem I/O.
    if ($sysClassBlock === '' || strpos($sysClassBlock, "\0") !== false) return null;
    $device = pmssCgroupPolicyBlockDeviceName($devicePath);
    if ($device === null) return null;
    if (preg_match('/^nvme\d+n\d+(?:p\d+)?\z/', $device) === 1) return 'nvme';

    $root = rtrim($sysClassBlock, '/');
    $rotational = @file_get_contents($root.'/'.$device.'/queue/rotational');
    // NUL corruption must not become a valid rotational flag after trimming.
    if (is_string($rotational) && strpos($rotational, "\0") !== false) $rotational = false;
    if (is_string($rotational) && trim($rotational) === '1') return 'hdd';
    $class = is_string($rotational) && trim($rotational) === '0' ? 'ssd' : null;
    // Visit every backing node so an intermediate queue retains its legacy
    // classification; the shared walk owns cycles, partitions, and leaf scans.
    pmssBlockDeviceLeaves($device, $root, static function (string $pattern) { return @glob($pattern); },
        static function (string $name) use ($root, &$class): void {
            if (preg_match('/^nvme\d+n\d+(?:p\d+)?\z/', $name) === 1) {
                if ($class !== 'hdd') $class = 'nvme';
                return;
            }
            $rotational = @file_get_contents($root.'/'.$name.'/queue/rotational');
            if (!is_string($rotational) || strpos($rotational, "\0") !== false) return;
            if (trim($rotational) === '1') $class = 'hdd';
            elseif (trim($rotational) === '0' && $class === null) $class = 'ssd';
        });
    return $class;
}

/** Keep systemd IO property device targets to plain block-device paths. */
function pmssCgroupPolicyDeviceTargetIsSafe(string $device): bool { return pmssPathAbsoluteStringIsSafe($device, ['allowTrailingSlash' => false, 'allowWhitespace' => false, 'requiredPrefix' => '/dev/']); }

/** Resolve a mount source with the shared findmnt command shape. */
function pmssCgroupPolicyMountSourceResolve(string $mountPath, ?callable $runner = null): string
{
    // Check raw bytes before trim() can hide corruption in the command target.
    if (strpos($mountPath, "\0") !== false) return '';
    $mountPath = trim($mountPath);
    if ($mountPath === '' || preg_match('/[\r\n\0]/', $mountPath) === 1) return '';
    $findmnt = 'findmnt';
    if ($runner === null) {
        $runner = function (string $command) { return @shell_exec($command); };
        $findmnt = pmssCommandPath('findmnt');
        if ($findmnt === '') return '';
    }
    $target = $mountPath === '/home' ? '/home' : escapeshellarg($mountPath);
    $source = $runner(($findmnt === 'findmnt' ? $findmnt : escapeshellarg($findmnt)).' -no SOURCE '.$target.' 2>/dev/null');
    // Only intact acquired text can identify the device receiving IO policy.
    return is_string($source) && strpos($source, "\0") === false ? trim($source) : '';
}

/** Accept only complete kernel major:minor tokens, without trailing line breaks, before writes. */
function pmssCgroupPolicyMajorMinorIsValid(string $majorMinor): bool { return preg_match('/^[0-9]+:[0-9]+\z/', $majorMinor) === 1; }

/**
 * Is BFQ the active elevator governing the I/O of the device backing $mountPath?
 *
 * Per-user blkio.bfq.weight values only take effect when BFQ is the scheduler on
 * the device the I/O actually goes to, so "BFQ is active somewhere" is not the
 * question worth asking — a boot disk running BFQ says nothing about /home.
 *
 * md and dm devices report scheduler "none" by design (a stacking driver has no
 * elevator of its own), so for a stacked device the MEMBERS carry the scheduler
 * and are checked instead.
 *
 * @return bool|null true/false when determinable, null when the topology cannot be
 *                   read — callers fall back rather than treat unknown as failure.
 */
function pmssCgroupPolicyMountBfqActive(string $mountPath = '/home', ?string $source = null, string $sysBlock = '/sys/block'): ?bool
{
    $source = $source ?? pmssCgroupPolicyMountSourceResolve($mountPath);
    // Explicit sources must obey the same raw-byte guard as findmnt observations.
    if (strpos($source, "\0") !== false) return null;
    $device = basename(trim($source));
    if ($device === '' || preg_match('/^[A-Za-z0-9_-]+$/', $device) !== 1) return null;

    $topology = pmssBlockDeviceLeaves($device, $sysBlock, static function (string $pattern) { return @glob($pattern); });
    $complete = $topology['complete'];
    foreach ($topology['leaves'] as $target) {
        $schedFile = $sysBlock.'/'.$target.'/queue/scheduler';
        // Only intact acquired text can establish whether a leaf runs BFQ.
        if (!is_readable($schedFile) || !is_string($scheduler = @file_get_contents($schedFile))
            || strpos($scheduler, "\0") !== false) {
            $complete = false;
            continue;
        }
        if (preg_match('/\[bfq\]/', $scheduler) === 1) return true;
    }

    // A failed member read cannot prove the whole backing topology lacks BFQ.
    return $complete ? false : null;
}

/** Resolve major:minor from /sys/block; a partition resolves to its disk, since blkio throttle rules attach to a disk queue. */
function pmssCgroupPolicyDeviceMajorMinorResolve(string $devicePath, ?callable $reader = null, ?callable $globber = null): ?string
{
    if (!pmssCgroupPolicyDeviceTargetIsSafe($devicePath)) return null;
    $reader = $reader ?? static function (string $path) { return @file_get_contents($path); };
    $name = basename($devicePath); $parents = preg_match('/\A[A-Za-z0-9._+-]+\z/', $name) === 1 ? ($globber ?? 'glob')('/sys/block/*/'.$name.'/partition') : [];
    if (is_array($parents) && count($parents) === 1) {
        $parent = $parents[0] ?? null;
        // Only intact discovered text can select the disk whose throttle token is read.
        if (!is_string($parent) || $parent === '' || strpos($parent, "\0") !== false) return null;
        // A singleton must match the requested sysfs lookup before it can select a disk.
        if (preg_match('~\A/sys/block/([A-Za-z0-9._!+-]+)/'.preg_quote($name, '~').'/partition\z~', $parent, $match) !== 1
            || $match[1] === '.' || $match[1] === '..') return null;
        $name = $match[1];
    }
    $raw = $reader('/sys/block/'.$name.'/dev');
    // Normalization must not turn a corrupt sysfs observation into a write token.
    if (!is_string($raw) || strpos($raw, "\0") !== false) return null;
    $majorMinor = trim($raw);
    return pmssCgroupPolicyMajorMinorIsValid($majorMinor) ? $majorMinor : null;
}
