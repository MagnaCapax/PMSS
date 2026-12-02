<?php
require_once __DIR__.'/../runtime.php';

/**
 * Read a few cgroup v2 counters for the current account slice when present.
 *
 * @return array<string, mixed>
 * @license GPL-3.0-only
 */
function pmssStatsReadCgroupStats(string $cgroupDir): array
{
    $stats = ['memory_current' => null, 'memory_limit' => null, 'pids_current' => null, 'cpu_usage_usec' => null, 'io_read_bytes' => 0, 'io_write_bytes' => 0, 'io_pressure_avg10' => null];
    if ($cgroupDir === '' || !is_dir($cgroupDir)) return $stats;

    $stats['memory_current'] = ($value = pmssReadRegularFileDigits($cgroupDir.'/memory.current')) !== null ? (int) $value : null;
    $memoryMax = pmssReadRegularFileTrimmed($cgroupDir.'/memory.max') ?? '';
    $stats['pids_current'] = ($value = pmssReadRegularFileDigits($cgroupDir.'/pids.current')) !== null ? (int) $value : null;
    $stats['memory_limit'] = ($memoryMax === 'max') ? 'max' : (ctype_digit($memoryMax) ? (int) $memoryMax : null);

    foreach (pmssTextLines(trim(pmssReadRegularFileContents($cgroupDir.'/cpu.stat') ?? '')) as $line) {
        if (preg_match('/^usage_usec\s+(\d+)$/', (string) $line, $matches) === 1) $stats['cpu_usage_usec'] = (int) $matches[1];
    }
    foreach (pmssTextLines(trim(pmssReadRegularFileContents($cgroupDir.'/io.stat') ?? '')) as $line) {
        if (preg_match('/\brbytes=(\d+)/', (string) $line, $readMatches) === 1) $stats['io_read_bytes'] += (int) $readMatches[1];
        if (preg_match('/\bwbytes=(\d+)/', (string) $line, $writeMatches) === 1) $stats['io_write_bytes'] += (int) $writeMatches[1];
    }

    $ioPressure = pmssReadRegularFileContents($cgroupDir.'/../io.pressure');
    if ($ioPressure === null || trim($ioPressure) === '') $ioPressure = pmssReadRegularFileContents(dirname($cgroupDir).'/io.pressure');
    if (is_string($ioPressure) && preg_match('/avg10=([0-9.]+)/', $ioPressure, $matches) === 1) $stats['io_pressure_avg10'] = (float) $matches[1];
    return $stats;
}
