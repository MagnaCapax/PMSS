<?php
/** Aggregate account config findings and optional v2 daemon-age observations. @license GPL-3.0-only */

require_once __DIR__.'/dockerDaemonConfig.php';

/** Parse one ps snapshot into each UID's oldest start time; null means unavailable. */
function pmssDockerDaemonConfigStarts(?array $processResult, int $now): ?array
{
    if ($processResult === null) return null;
    $rc = $processResult['rc'] ?? -1;
    $output = trim((string) ($processResult['stdout'] ?? ''));
    if ($rc === 1 && $output === '' && trim((string) ($processResult['stderr'] ?? '')) === '') return [];
    if ($rc !== 0) return null;
    $starts = [];
    foreach (pmssConfigTextLines($output, []) as $line) {
        if (preg_match('/^([0-9]+)\s+([0-9]+)$/D', $line, $match) !== 1) return null;
        $uid = pmssUnsignedDecimalIntParse($match[1]);
        $age = pmssUnsignedDecimalIntParse($match[2]);
        if ($uid === null || $age === null) return null;
        $start = $now - $age;
        $starts[$uid] = isset($starts[$uid]) ? min($starts[$uid], $start) : $start;
    }
    return $starts;
}

/** Build a fixed-code report from enumerated accounts, hierarchy and captured processes. */
function pmssDockerDaemonConfigReport(array $accounts, string $hierarchy, ?array $processResult, int $now): array
{
    $starts = $hierarchy === 'v2' ? pmssDockerDaemonConfigStarts($processResult, $now) : null;
    $report = ['hierarchy' => $hierarchy, 'enumerated' => count($accounts), 'docker_enabled' => 0,
        'checked' => 0, 'unchecked' => 0, 'daemon_state_available' => $starts !== null, 'findings' => []];
    foreach ($accounts as $entry) {
        if (empty($entry['enabled'])) continue;
        ++$report['docker_enabled'];
        $account = $entry['account'] ?? null;
        $file = pmssDockerDaemonConfigInspect($account);
        ++$report[$file['reason'] === 'unchecked' ? 'unchecked' : 'checked'];
        $codes = $file['reason'] === '' ? [] : [$file['reason']];
        $daemon = $hierarchy === 'v1' ? 'not_applicable' : 'unknown';
        if ($starts !== null && is_int($account['uid'] ?? null)) {
            $start = $starts[$account['uid']] ?? null;
            $daemon = $start === null ? 'not_running' : 'running';
            // These are notes, not proof: an account can control its file's mtime.
            if ($start !== null && $file['exists'] === false) $codes[] = 'running_without_config';
            if ($start !== null && $file['mtime'] !== null && $file['mtime'] > $start + 2) $codes[] = 'file_newer_than_daemon';
        }
        if ($codes !== []) $report['findings'][] = ['name' => $entry['name'], 'codes' => $codes, 'daemon_state' => $daemon];
    }
    return $report;
}
