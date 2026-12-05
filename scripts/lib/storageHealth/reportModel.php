<?php
/** Pure storage-health records, finding status and report selection. @license GPL-3.0-only */

/** Preserve encounter order and exclude frequent filesystem samples from the device timestamp. */
function pmssStorageHealthReportModelBuild(array $entries, ?string $deviceFilter, bool $onlyProblems): array
{
    $groups = ['smart' => [], 'raid' => [], 'fs' => []];
    $latestTs = '';
    foreach ($entries as $entry) {
        $ts = (string) ($entry['timestamp'] ?? '');
        $kind = (string) ($entry['kind'] ?? '');
        if ($kind !== 'fs' && strcmp($ts, $latestTs) > 0) $latestTs = $ts;
        $group = $kind === 'nvme' ? 'smart' : $kind;
        if (isset($groups[$group])) $groups[$group][] = $entry;
    }
    foreach ($groups as $kind => $group) {
        $groups[$kind] = pmssStorageHealthReportFilter($group, $kind === 'smart' ? $deviceFilter : null, $onlyProblems);
    }
    return ['groups' => $groups, 'timestamp' => $latestTs];
}

/** @param array<int,array<string,mixed>> $entries @return array<int,array<string,mixed>> */
function pmssStorageHealthReportFilter(array $entries, ?string $deviceFilter, bool $onlyProblems): array
{
    $wantKname = is_string($deviceFilter) && $deviceFilter !== '' ? ltrim($deviceFilter) : null;
    if ($wantKname !== null && strpos($wantKname, '/dev/') === 0) {
        $wantKname = substr($wantKname, strlen('/dev/'));
    }
    if ($wantKname === null && !$onlyProblems) {
        return $entries;
    }
    return array_values(array_filter($entries, static function (array $entry) use ($wantKname, $onlyProblems): bool {
        if ($onlyProblems && (string) ($entry['severity'] ?? 'warn') === 'ok') return false;
        if ($wantKname === null) return true;
        $kname = (string) ($entry['kname'] ?? '');
        $device = (string) ($entry['device'] ?? '');
        return ($kname !== '' && $kname === $wantKname)
            || ($device !== '' && ($device === '/dev/'.$wantKname || $device === $wantKname));
    }));
}

/** @param array<string, mixed> $disk @return array<string, mixed> */
function pmssStorageHealthDeviceEntryBuild(string $kind, array $disk, string $timestamp, int $defaultRota): array
{
    return [
        'timestamp' => $timestamp,
        'kind' => $kind,
        'device' => (string) ($disk['path'] ?? ''),
        'kname' => (string) ($disk['kname'] ?? ''),
        'model' => (string) ($disk['model'] ?? ''),
        'serial' => (string) ($disk['serial'] ?? ''),
        'rota' => (int) ($disk['rota'] ?? $defaultRota),
        'size' => (string) ($disk['size'] ?? ''),
    ];
}

/** @param array<string, mixed> $entry @param array<int, string> $flags @return array<string, mixed> */
function pmssStorageHealthEntryFinalize(array $entry, array $flags, ?string $error = null): array
{
    if ($error !== null) {
        $entry['error'] = $error;
    }
    $entry['flags'] = array_values(array_unique($flags));
    return pmssStorageHealthEntryStatusApply($entry);
}

/** Derive status without changing flag multiplicity or the entry's existing field order. */
function pmssStorageHealthEntryStatusApply(array $entry): array
{
    $entry['severity'] = pmssStorageHealthFlagsSeverity($entry['flags']);
    $entry['ok'] = $entry['severity'] === 'ok';
    return $entry;
}

/** Derive status from findings: failures win; informational flags remain OK. */
function pmssStorageHealthFlagsSeverity(array $flags): string
{
    if (array_intersect($flags, ['health_not_ok', 'nvme_critical_warning', 'degraded']) !== []) {
        return 'fail';
    }
    return array_diff($flags, ['standby', 'reallocated_increase', 'link_errors_increase', 'err_log_increase']) === [] ? 'ok' : 'warn';
}
