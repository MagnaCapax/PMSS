<?php
/** Media-stack boot selection and relaunch-plan projection. @license GPL-3.0-only */

/** Keep only app ids from the fixed definitions, in definition order; snapshot names are never trusted. */
function pmssMediaStackBootRelaunchAppsFilter($candidates, array $installed): array
{
    $candidates = is_array($candidates) ? array_filter($candidates, 'is_string') : array();
    return array_values(array_intersect(array_keys($installed), $candidates));
}

/** Apps not failed (running or stopped) in the pre-restart snapshot; failed and off apps stay down. */
function pmssMediaStackBootRelaunchSelect(array $previous, array $installed): array
{
    $previousApps = is_array($previous['apps'] ?? null) ? $previous['apps'] : array();
    return array_keys(array_filter($installed, static function ($app) use ($previousApps): bool {
        $state = is_array($previousApps[$app] ?? null) ? ($previousApps[$app]['state'] ?? null) : null;
        return $state === 'running' || $state === 'stopped';
    }, ARRAY_FILTER_USE_KEY));
}

/**
 * Decide this pass's relaunch step from the previous snapshot and the boot context.
 *
 * @return array{record:?array,action:string,apps:array} action is none, launch or suspended.
 */
function pmssMediaStackBootRelaunchPlan(string $username, string $homeRoot, array $previous, array $installed, array $boot): array
{
    $bootId = (string) ($boot['bootId'] ?? '');
    // Every decision projects the same record and action shape; only pending records are not done.
    $plan = static function (array $apps = array(), string $decision = 'none', string $skipped = '') use ($bootId): array {
        return array('record' => $bootId === '' ? null : array('bootId' => $bootId, 'apps' => $apps, 'done' => $decision !== 'pending')
            + ($skipped === '' ? array() : array('skipped' => $skipped)), 'action' => $decision === 'pending' ? 'none' : $decision,
            'apps' => $decision === 'launch' || $decision === 'suspended' ? $apps : array());
    };
    if ($bootId === '') return $plan();

    $record = is_array($previous['relaunch'] ?? null) ? $previous['relaunch'] : null;
    $recordApps = $record === null ? array() : pmssMediaStackBootRelaunchAppsFilter($record['apps'] ?? array(), $installed);
    // This boot already has its decision: a latched one is final, a pending one waits for its stagger.
    if ($record !== null && ($record['bootId'] ?? null) === $bootId && !empty($record['done'])) {
        return $plan($recordApps, 'none', (string) ($record['skipped'] ?? ''));
    }
    if ($record === null || ($record['bootId'] ?? null) !== $bootId) {
        // Another boot's state counts only from a snapshot written before this boot began. A later one
        // came from a deploy onto a running host, a transfer from another host (the target home may
        // still be copying in) or an edit by the tenant: none of them relaunches.
        // Corrupt snapshot bytes cannot establish pre-boot state through the date parser.
        $timestamp = $previous['timestamp'] ?? null;
        $stamp = is_string($timestamp) && strpos($timestamp, "\0") === false ? strtotime($timestamp) : false;
        $bootStart = (int) ($boot['now'] ?? 0) - (int) ($boot['uptime'] ?? 0);
        if ($stamp === false || $stamp >= $bootStart) {
            return $plan();
        }
    }
    // A selection still pending from an earlier boot survives a second restart; otherwise select afresh.
    $apps = $record !== null && empty($record['done']) ? $recordApps : pmssMediaStackBootRelaunchSelect($previous, $installed);

    if ($apps === array()) {
        return $plan();
    }
    if (pmssUserServicesParked($username, $homeRoot)) {
        return $plan($apps, 'suspended', 'suspended');
    }
    // Carry pending selections: later passes overwrite the previous states, and absent apps turn failed.
    return $plan($apps, (float) ($boot['uptime'] ?? 0) < rtorrentProcessStaggerDelay($username, PMSS_MEDIA_STACK_RELAUNCH_MAX_DELAY) ? 'pending' : 'launch');
}
