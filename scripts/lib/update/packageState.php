<?php
/**
 * Read-only package-state probes for update modules.
 *
 * Package installation is owned by dpkgBaselineApply.php via environment.php. Keep this
 * module free of queueing or install orchestration so there is one package
 * authority during update-step2.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

/**
 * Return the dpkg status string for a package or an empty string when missing.
 */
function pmssPackageStatus(string $package): string { return pmssPackageQueryField($package, 'Status'); }

/** Return the installed version for a package, or an empty string when absent. */
function pmssPackageVersion(string $package): string { return pmssPackageQueryField($package, 'Version'); }

/** Keep dpkg field-query command bytes and first-line failure handling in one place. */
function pmssPackageQueryField(string $package, string $field): string
{
    // Malformed bytes must not reach shell quoting or select a truncated argument.
    if (strpos($package, "\0") !== false || strpos($field, "\0") !== false) {
        return '';
    }
    $output = [];
    $rc = 1;
    $result = exec('dpkg-query -W -f='.escapeshellarg('${'.$field.'}').' '.escapeshellarg($package).' 2>/dev/null', $output, $rc);
    // Require a native selected line before string operations can coerce corrupt observations.
    return is_string($result) && $rc === 0 && is_array($output) && is_string($output[0] ?? null)
        && strpos($output[0], "\0") === false ? trim($output[0]) : '';
}

/** List packages whose daemon binaries can be skewed by an in-place Docker update. */
function pmssDockerRuntimePackages(): array
{
    return ['containerd.io', 'docker-ce', 'docker-ce-rootless-extras'];
}

/** Snapshot versions of the Docker runtime packages for an update-phase comparison. */
function pmssDockerPackageVersions(): array
{
    $versions = [];
    foreach (pmssDockerRuntimePackages() as $package) {
        $versions[$package] = pmssPackageVersion($package);
    }

    return $versions;
}

/** Return whether any tracked Docker runtime package changed between snapshots. */
function pmssDockerPackageVersionsChanged(array $before, array $after): bool
{
    foreach (pmssDockerRuntimePackages() as $package) {
        if (($before[$package] ?? '') !== ($after[$package] ?? '')) {
            return true;
        }
    }

    return false;
}

/**
 * Determine if a package is available in the current apt cache.
 */
function pmssPackageAvailable(string $package): bool
{
    // Refuse corrupt input before loading or consulting the process-local cache.
    if (strpos($package, "\0") !== false) {
        return false;
    }
    static $cache = [];
    static $availableSet = null;

    if (array_key_exists($package, $cache)) {
        return $cache[$package];
    }

    if ($availableSet === null) {
        $out = [];
        $rc = 1;
        $result = exec('apt-cache pkgnames 2>/dev/null', $out, $rc);
        $availableSet = [];
        // Validate every row before joining; an incomplete set must use the policy fallback.
        if (is_string($result) && $rc === 0 && is_array($out) && !empty($out)
            && array_filter($out, 'is_string') === $out && strpos(implode("\n", $out), "\0") === false) {
            foreach ($out as $name) {
                $name = strtolower(trim($name));
                if ($name !== '') {
                    $availableSet[$name] = true;
                }
            }
        }
    }

    if (!empty($availableSet)) {
        return $cache[$package] = isset($availableSet[strtolower((string) preg_replace('/:.+$/', '', $package))]);
    }

    $output = [];
    $rc = 1;
    $result = exec('apt-cache policy '.escapeshellarg($package).' 2>/dev/null', $output, $rc);
    // Failed execution or any non-string row invalidates the entire policy observation.
    if (!is_string($result) || $rc !== 0 || !is_array($output) || empty($output)
        || array_filter($output, 'is_string') !== $output || strpos(implode("\n", $output), "\0") !== false) {
        return $cache[$package] = false;
    }

    foreach ($output as $line) {
        if (stripos($line, 'Candidate:') !== false) {
            return $cache[$package] = (stripos($line, '(none)') === false);
        }
    }

    return $cache[$package] = true;
}

/** Detect an Intel display controller from read-only PCI sysfs metadata. */
function pmssHostHasIntelDisplayPciDevice(string $devicesPath = '/sys/bus/pci/devices'): bool
{
    return pmssHostHasDisplayPciVendor('0x8086', $devicesPath);
}

/** Intel (i915/xe) or AMD (amdgpu) display hardware: the iGPU vendors PMSS opens render nodes for (ADR 0096). */
function pmssHostHasRenderGpuDisplayPciDevice(string $devicesPath = '/sys/bus/pci/devices'): bool
{
    return pmssHostHasDisplayPciVendor('0x8086', $devicesPath) || pmssHostHasDisplayPciVendor('0x1002', $devicesPath);
}

/** Detect a display-class (0x03) PCI device from one vendor ('0x8086' Intel, '0x1002' AMD) in read-only sysfs. */
function pmssHostHasDisplayPciVendor(string $vendorId, string $devicesPath = '/sys/bus/pci/devices'): bool
{
    // glob() must never observe the valid prefix of a NUL-containing path.
    if (strpos($devicesPath, "\0") !== false) {
        return false;
    }
    foreach (@glob(rtrim($devicesPath, '/').'/*/class') ?: [] as $classPath) {
        $class = @file_get_contents($classPath);
        $vendor = @file_get_contents(dirname($classPath).'/vendor');
        if (is_string($class) && is_string($vendor)
            && strpos($class, "\0") === false && strpos($vendor, "\0") === false
            && strpos(strtolower(trim($class)), '0x03') === 0
            && strtolower(trim($vendor)) === strtolower($vendorId)) {
            return true;
        }
    }
    return false;
}
