<?php
/** Pure storage table cell projection; section rendering stays in reportTable.php. @license GPL-3.0-only */

/** Format nullable integer SMART/NVMe metrics for fixed-width report columns. */
function pmssStorageHealthReportInt($value, string $suffix = ''): string
{
    return is_int($value) ? $value.$suffix : '-';
}

/** Select cells without sorting, probing, coloring or emitting output. */
function pmssStorageHealthReportRow(array $entry, string $kind, int $modelWidth): array
{
    if ($kind === 'raid') {
        return [(string) ($entry['array'] ?? ''), (string) ($entry['level'] ?? ''),
            (string) ($entry['state'] ?? ''), (string) ($entry['detail'] ?? '')];
    }
    $metrics = is_array($entry['metrics'] ?? null) ? $entry['metrics'] : [];
    $nvme = $kind !== 'fs' && (string) ($entry['kind'] ?? 'smart') === 'nvme';
    // Append findings after the section's cells, preserving conversion/diagnostic order.
    return array_merge($kind === 'fs'
        ? [(string) ($entry['device'] ?? ''), isset($metrics['free_bytes']) ? round($metrics['free_bytes'] / 1e9, 1).' GB' : '-',
            isset($metrics['free_percent']) ? $metrics['free_percent'].'%' : '-',
            isset($metrics['inode_free_percent']) ? $metrics['inode_free_percent'].'%' : '-']
        : [(string) ($entry['kname'] ?? ($entry['device'] ?? '')), (string) ($entry['size'] ?? ''),
        substr((string) ($entry['model'] ?? ''), 0, $modelWidth), substr($nvme ? 'NVME' : (string) ($metrics['health'] ?? 'UNKNOWN'), 0, 10),
        pmssStorageHealthReportInt($metrics[$nvme ? 'temperature' : 'temp_c'] ?? null, 'C'),
        $nvme ? '-' : pmssStorageHealthReportInt($metrics['reallocated'] ?? null),
        pmssStorageHealthReportInt($metrics[$nvme ? 'media_errors' : 'pending'] ?? null),
        pmssStorageHealthReportInt($nvme ? ($metrics['percentage_used'] ?? null) : ($metrics['link_errors'] ?? ($metrics['udma_crc'] ?? null)))],
        [is_array($entry['flags'] ?? null) ? implode(',', $entry['flags']) : '']);
}
