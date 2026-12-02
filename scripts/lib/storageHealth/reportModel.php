<?php
/** Pure storage report grouping, timestamp selection and filtering. @license GPL-3.0-only */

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
