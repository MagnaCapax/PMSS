<?php
/** Mounted-device inspection, without benchmark execution or file allocation. */

/** Resolve and inspect only the device reported by df; callers may inject probes for hermetic tests. */
function storageBenchmarkHomeDeviceResolve(
    string $targetDir,
    ?string $mountDevice = null,
    string $sysfsRoot = '/sys/block',
    ?callable $deviceCheck = null,
    ?callable $canonicalPath = null,
    ?callable $sizeRead = null
): array {
    $entry = ['device' => $mountDevice, 'rota' => null, 'size' => null, 'mode' => 'home-device'];
    // Refuse missing discovery targets and corrupt paths before any command or sysfs read.
    // Quoting cannot stop df from interpreting a leading dash as an option.
    // An explicit mount device leaves targetDir unused, as before.
    if (pmssFilesystemPathHasNulByte($sysfsRoot)
        || ($mountDevice === null && ($targetDir === '' || $targetDir[0] === '-'
            || pmssFilesystemPathHasNulByte($targetDir)))) {
        return $entry + ['ok' => false, 'error' => 'unsafe or unavailable mount device'];
    }
    $path = $mountDevice ?? storageBenchmarkCommandFieldRead(
        'df -P '.escapeshellarg($targetDir).' | awk '.escapeshellarg('NR==2 {print $1}')
    );
    $entry['device'] = $path;
    if ($path === null || !storageBenchmarkDevicePathIsSafe($path)) {
        return $entry + ['ok' => false, 'error' => 'unsafe or unavailable mount device'];
    }

    // Only native success authorizes further device and sysfs inspection.
    if (($deviceCheck ?: 'storageBenchmarkDeviceIsReadableBlock')($path) !== true) return $entry + ['ok' => false, 'error' => 'mount device is not a readable block device'];

    $canonical = ($canonicalPath ?: 'realpath')($path);
    if (!is_string($canonical) || !storageBenchmarkDevicePathIsSafe($canonical)) {
        return $entry + ['ok' => false, 'error' => 'unable to resolve mount device'];
    }
    $size = ($sizeRead ?: 'storageBenchmarkDeviceSizeBytesRead')($path);
    if (!is_int($size) || $size <= 0) return $entry + ['ok' => false, 'error' => 'unable to determine block device size'];

    $sysfsDevice = rtrim($sysfsRoot, '/').'/'.basename($canonical);
    $rotational = @file_get_contents($sysfsDevice.'/queue/rotational');
    $entry['rota'] = !is_string($rotational) || pmssFilesystemPathHasNulByte($rotational)
        || !in_array(trim($rotational), ['0', '1'], true) ? null : (int) trim($rotational);
    $entry['size'] = $size;
    $mdDirectory = is_dir($sysfsDevice.'/md');
    // Unknown directory evidence cannot certify either a plain disk or an md array.
    if (!is_bool($mdDirectory)) return $entry + ['ok' => false, 'error' => 'unable to read md array status'];
    if ($mdDirectory) {
        $state = @file_get_contents($sysfsDevice.'/md/array_state');
        $level = @file_get_contents($sysfsDevice.'/md/level');
        $degradedPath = $sysfsDevice.'/md/degraded';
        $degraded = @file_get_contents($degradedPath);
        // Only acquired text reaches normalization; false retains the missing-counter fallback below.
        foreach ([$state, $level, $degraded] as $raw) {
            if ($raw !== false && (!is_string($raw) || pmssFilesystemPathHasNulByte($raw))) {
                return $entry + ['ok' => false, 'error' => 'unable to read md array status'];
            }
        }
        // The nonredundant fallback requires native evidence that the counter is absent.
        if ($degraded === false && file_exists($degradedPath) === false && $level !== false
            && in_array(trim($level), ['raid0', 'linear'], true)) {
            $degraded = '0';
        }
        // An overflowed sysfs counter cannot be reported as a reliable md status.
        $degradedCount = $degraded === false ? null : pmssUnsignedDecimalIntParse(trim($degraded));
        // An empty successful read is not an observation of array state or RAID level.
        if ($state === false || $level === false || trim($state) === '' || trim($level) === ''
            || $degradedCount === null) {
            return $entry + ['ok' => false, 'error' => 'unable to read md array status'];
        }
        $entry['md'] = ['array_state' => trim($state), 'degraded' => $degradedCount, 'level' => trim($level)];
    }
    return $entry + ['ok' => true];
}
