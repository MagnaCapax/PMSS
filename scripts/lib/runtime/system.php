<?php
/**
 * Terminal, root guard, and systemd helpers for the runtime facade.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

function pmssStreamIsTty($stream, bool $defaultWhenUnavailable = false): bool
{
    // Native TTY probes require a stream; other live resources can throw despite @.
    if (!pmssStreamHandleIsOpen($stream)) return $defaultWhenUnavailable;
    if (function_exists('stream_isatty')) {
        if (!pmssStreamHandleIsOpen($stream)) return $defaultWhenUnavailable;
        $tty = @stream_isatty($stream);
    } elseif (function_exists('posix_isatty')) {
        if (!pmssStreamHandleIsOpen($stream)) return $defaultWhenUnavailable;
        $tty = @posix_isatty($stream);
    } else {
        return $defaultWhenUnavailable;
    }
    // Unknown evidence or a retired stream cannot certify terminal-dependent behavior.
    return pmssStreamHandleIsOpen($stream) && is_bool($tty) ? $tty : $defaultWhenUnavailable;
}

function pmssStandardStreamsAreTty(): bool { return pmssStreamIsTty(STDIN) && pmssStreamIsTty(STDOUT) && pmssStreamIsTty(STDERR); }
/** Only native directory evidence establishes an available systemd runtime. */
function pmssSystemdRuntimeAvailable(string $runtimeDir = '/run/systemd/system'): bool
{
    // Invalid path bytes cannot establish runtime availability or reach a filesystem probe.
    return $runtimeDir !== '' && strpos($runtimeDir, "\0") === false && is_dir($runtimeDir) === true;
}
function pmssSystemdUnitNameIsSafe(string $unit): bool
{
    // trim() must not turn a NUL-containing command argument into a valid unit.
    if (strpos($unit, "\0") !== false) return false;
    $unit = trim($unit);
    return strpos($unit, '-') !== 0 && preg_match('/^[A-Za-z0-9:_.@\\-]+$/', $unit) === 1;
}
function pmssSystemdUnitDefaultServiceName(string $unit): string { return preg_match('/\.(service|socket|timer|target|mount|path|slice|scope)$/', $unit) ? $unit : $unit.'.service'; }
function pmssSystemdUnitActionNameIsSafe(string $action): bool
{
    // Validate the original bytes before applying the legacy whitespace trim.
    return strpos($action, "\0") === false && isset(['disable' => true, 'enable' => true, 'mask' => true, 'reload' => true, 'restart' => true, 'start' => true, 'stop' => true, 'try-reload-or-restart' => true, 'try-restart' => true, 'unmask' => true][trim($action)]);
}
function pmssSystemdUnitStateActionNameIsSafe(string $action): bool { return $action === 'is-active' || $action === 'is-enabled'; }
/** Preserve unavailable gates and empty captures without coercing corrupt state observations. */
function pmssSystemdUnitState(string $action, string $unit): ?string
{
    if (!pmssSystemdUnitStateActionNameIsSafe($action) || !pmssSystemdRuntimeAvailable() || !pmssSystemdUnitNameIsSafe($unit)) return null;
    $state = @shell_exec('systemctl '.$action.' '.escapeshellarg($unit).' 2>/dev/null');
    // Validate raw evidence before trim() can hide edge NULs or conversion can manufacture a state.
    return is_string($state) && strpos($state, "\0") === false ? trim($state) : '';
}
/** Require completed execution and a native zero exit status before reporting quiet success. */
function pmssSystemdUnitQuietStatus(string $action, string $unit): ?bool
{
    if (!pmssSystemdUnitStateActionNameIsSafe($action) || !pmssSystemdRuntimeAvailable() || !pmssSystemdUnitNameIsSafe($unit)) return null;
    $rc = null;
    $result = exec('systemctl '.$action.' --quiet '.escapeshellarg($unit), $_, $rc);
    // A missing or malformed execution result cannot certify active/enabled state.
    return is_string($result) && $rc === 0;
}
function pmssSystemdUnitIsActive(string $unit): ?bool { return pmssSystemdUnitQuietStatus('is-active', $unit); }
function pmssSystemdUnitIsEnabled(string $unit): ?bool { return pmssSystemdUnitQuietStatus('is-enabled', $unit); }

/** Detect the active cgroup hierarchy from explicit override and kernel state. */
function pmssCgroupMode(): string
{
    if (($override = getenv('PMSS_CGROUP_MODE')) === 'v1' || $override === 'v2') return $override;
    // Gather the raw signals here; the decision itself is a pure, testable helper (#707).
    return pmssCgroupModeFromSignals(
        pmssReadRegularFileContents('/proc/cmdline'),
        is_file('/sys/fs/cgroup/cgroup.controllers'),
        glob('/sys/fs/cgroup/*', GLOB_ONLYDIR) ?: []
    );
}

/**
 * Pure cgroup-mode decision from gathered signals — no filesystem access, so it is unit-testable
 * (the real detection paths were previously untested; #707).
 *
 * @param string|null       $cmdline           contents of /proc/cmdline (null when unreadable)
 * @param bool              $controllersAtRoot is /sys/fs/cgroup/cgroup.controllers a file?
 * @param array<int,string> $cgroupDirs        top-level directories under /sys/fs/cgroup
 */
function pmssCgroupModeFromSignals(?string $cmdline, bool $controllersAtRoot, array $cgroupDirs): string
{
    // The kernel-boot v1 pin is authoritative and MUST be checked FIRST: a host booted with
    // systemd.unified_cgroup_hierarchy=0 is v1 even though systemd still mounts a hybrid cgroup2
    // controller at /sys/fs/cgroup/unified. The previous "cgroup2 anywhere in mountinfo" probe
    // matched that hybrid mount and misdetected genuinely-v1 hosts as v2, routing per-user I/O
    // metering to the systemd UINT64_MAX sentinel path (zero I/O stats fleet-wide).
    if (strpos($cmdline ?? '', 'systemd.unified_cgroup_hierarchy=0') !== false) return 'v1';
    // Genuine unified v2 exposes cgroup.controllers at the hierarchy ROOT; a v1-hybrid host
    // exposes cgroup2 only under /sys/fs/cgroup/unified, never at root. Require it at root (not
    // "anywhere in mountinfo") so the hybrid /unified mount cannot force a false v2.
    if ($controllersAtRoot) return 'v2';
    foreach ($cgroupDirs as $dir) if (basename($dir) !== 'unified') return 'v1';
    return 'unknown';
}

function pmssCgroupModeWithDefault(string $default): string { $mode = pmssCgroupMode(); return $mode === 'unknown' ? $default : $mode; }

/**
 * Parse the current process cgroup membership into normalized entries.
 *
 * @return array<int,array{hierarchy:string,controllers:array<int,string>,path:string}>
 */
function pmssCgroupSelfEntries(string $path = '/proc/self/cgroup'): array
{
    // Empty filenames throw on PHP 8; keep malformed paths on the failed-read fallback.
    if ($path === '' || pmssFilesystemPathHasNulByte($path)) return [];
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $entries = [];
    foreach (is_array($lines) ? $lines : [] as $line) {
        // Corrupt evidence must not become a path through coercion or trim's NUL removal.
        if (!is_string($line) || strpos($line, "\0") !== false) return [];
        $parts = explode(':', $line, 3);
        if (count($parts) !== 3 || trim($parts[2]) === '') continue;
        $entries[] = ['hierarchy' => trim($parts[0]), 'controllers' => pmssNonEmptyStrings(array_map('trim', explode(',', $parts[1]))), 'path' => '/'.ltrim(trim($parts[2]), '/')];
    }
    return $entries;
}

/** Resolve the preferred current process cgroup path for diagnostics. */
function pmssCgroupSelfPath(string $path = '/proc/self/cgroup'): string
{
    $fallback = '';
    foreach (pmssCgroupSelfEntries($path) as $entry) {
        $fallback = $entry['path'];
        if ($entry['hierarchy'] === '0') return $entry['path'];
    }
    return $fallback;
}

function requireRoot(): void
{
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        pmssError("This script must be run as root.");
        exit(1);
    }
}

function pmssError(string $message): void
{
    $prefix = pmssCliAnsiStyle('[ERROR]', '31', pmssStreamIsTty(STDERR)).' ';
    fwrite(STDERR, $prefix . $message . PHP_EOL);
    logMessage('[ERROR] ' . $message);
}
