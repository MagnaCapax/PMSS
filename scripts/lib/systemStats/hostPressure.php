<?php
/**
 * Customer-readable host I/O pressure snapshot support.
 *
 * @license GPL-3.0-only
 * @author  PMSS Team
 */

require_once dirname(__DIR__).'/lighttpd/userFileWrite.php';
require_once dirname(__DIR__).'/runtime/directories.php';

/** Parse one finite, non-negative metric with an optional unit suffix. */
function pmssSystemStatsHostPressureMetricParse($value, string $suffix = ''): ?float
{
    if (!is_scalar($value)) return null;

    // Reject corrupt metrics before trim() can hide leading or trailing NULs.
    if (strpos((string) $value, "\0") !== false) return null;
    $value = trim((string) $value);
    if ($suffix !== '') {
        if (strlen($value) <= strlen($suffix) || substr($value, -strlen($suffix)) !== $suffix) return null;
        $value = substr($value, 0, -strlen($suffix));
    }
    return pmssFiniteNonNegativeFloat($value);
}

/** Build the narrow metric payload exposed to customer-side PHP. */
function pmssSystemStatsHostPressurePayloadBuild(array $stats, ?int $timestamp = null): array
{
    $psi = $stats['psiIo'] ?? null;
    // Guard the container type and raw corruption before discarded fields can hide either.
    $psiFields = is_scalar($psi) && strpos((string) $psi, "\0") === false
        ? explode('/', (string) $psi) : [];
    return [
        'timestamp' => $timestamp ?? time(),
        // systemStats PSI order keeps full_avg300 at index 5.
        'psi_io_full_avg300' => pmssSystemStatsHostPressureMetricParse($psiFields[5] ?? null),
        'ioping_home_ms' => pmssSystemStatsHostPressureMetricParse($stats['iopingHome'] ?? null, 'ms'),
    ];
}

/** Atomically publish the latest host-pressure snapshot as root:root 0644. */
function pmssSystemStatsHostPressureSnapshotWrite(string $path, array $stats, ?int $timestamp = null, int $ownerUid = 0, int $ownerGid = 0): bool
{
    // Reject paths the managed writer cannot use before chmod touches the parent.
    if (!pmssPathSegmentsAreSafe($path, false, true, true, false)) return false;
    if (!pmssCheckDirectoriesEnsurePublicDirectory(dirname($path), static function (string $message): void {
        fwrite(STDERR, $message.PHP_EOL);
    }, $ownerUid, $ownerGid)) return false;
    $json = pmssJsonEncodeSafe(pmssSystemStatsHostPressurePayloadBuild($stats, $timestamp), JSON_UNESCAPED_SLASHES);
    return is_string($json) && pmssAtomicWriteFile($path, $json.PHP_EOL, 0644);
}
