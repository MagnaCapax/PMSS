<?php
/** Resolve cgroup-v1 IO device keys for the home filesystem and its whole-disk leaves. */
require_once dirname(__DIR__).'/cgroup/policy.php';

/** Normalise a textual major:minor ("008:000") to its numeric form ("8:0"), or null when malformed. */
function pmssResourceLogDeviceKey(string $device): ?string
{
    // Reject corrupt observations before trim() can turn them into valid device keys.
    if (pmssFilesystemPathHasNulByte($device)) return null;
    if (preg_match('/\A([0-9]+):([0-9]+)\z/', trim($device), $m) !== 1) return null;
    $major = pmssUnsignedDecimalIntParse($m[1]); $minor = pmssUnsignedDecimalIntParse($m[2]);
    return $major === null || $minor === null ? null : $major.':'.$minor;
}

/**
 * major:minor keys of the /home device and the whole disks under it (#1297), or null when unresolved.
 *
 * Throttle rows sit on the device the I/O was submitted to (the /home md or dm device, where the
 * read-IOPS cap is written); BFQ rows sit on the whole disks that run the scheduler. Intermediate
 * stacked devices are left out so a row is never counted twice. The mount source comes from the
 * same resolver as the cap. Null keeps the all-device sum: unknown topology is never "no /home I/O".
 * BFQ rows are per whole disk, so other partitions on the /home disks still count.
 *
 * @return array<string,true>|null
 */
function pmssResourceLogHomeDeviceKeys(?callable $mountRunner = null, string $sysClassBlock = '/sys/class/block'): ?array
{
    // Refuse unusable topology roots before mount discovery or filesystem probes.
    if ($sysClassBlock === '' || pmssFilesystemPathHasNulByte($sysClassBlock)) return null;
    static $cached = [];
    $useCache = $mountRunner === null && $sysClassBlock === '/sys/class/block';
    if ($useCache && array_key_exists('keys', $cached)) return $cached['keys'];
    $root = rtrim($sysClassBlock, '/'); $keys = null;
    $source = pmssCgroupPolicyMountSourceResolve('/home', $mountRunner);
    if ($source !== '' && !pmssFilesystemPathHasNulByte($source.$root) && strpos($source, '/dev/') === 0) {
        if (strpos($source, '/dev/mapper/') === 0) $source = (string) realpath($source);
        $top = basename($source);
        $topology = pmssBlockDeviceLeaves($top, $root, static function (string $pattern) { return @glob($pattern); });
        if ($topology['complete'] && $topology['leaves'] !== []) {
            $keys = [];
            foreach (array_unique(array_merge([$top], $topology['leaves'])) as $name) {
                $key = pmssResourceLogDeviceKey((string) pmssReadRegularFileContents($root.'/'.$name.'/dev'));
                if ($key === null) { $keys = null; break; }
                $keys[$key] = true;
            }
        }
    }
    if ($useCache) $cached['keys'] = $keys;
    return $keys;
}
