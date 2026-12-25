<?php
/**
 * One cgroup-v1 per-account memory+swap pass over the managed accounts (ADR 0394).
 *
 * The user.slice limit has its own cron (ADR 0373) and is not touched here. Injected deps: memoryRoot,
 * usersDir, swapTotalMiB, policy, uidResolver(user, &errors), configuredMaxBytes(slice),
 * configuredHighBytes(slice), emit(event); optional writer(path, bytes) models kernel writes.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/memswLimitUser.php';
require_once __DIR__.'/directApply.php';

/** Reconcile managed accounts, returning counters, known targets and the selected account's status. */
function pmssMemswRunCycle(array $opts, array $deps): array
{
    $counts = ['total' => 0, 'written' => 0, 'ratchet' => 0, 'repaired' => 0, 'skipped_no_slice' => 0, 'no_ram' => 0, 'errors' => 0];
    $targets = [];
    $only = isset($opts['user']) ? (string) $opts['user'] : null;
    $selectedFailed = false;
    foreach (pmssCgroupDirectUserConfigs((string) $deps['usersDir'], $counts['errors']) as [$user, $json]) {
        if ($only !== null && $user !== $only) continue;
        $counts['total']++;
        if (($uid = $deps['uidResolver']($user, $counts['errors'])) === null) { $selectedFailed = true; continue; }
        $target = null;
        $mode = pmssMemswApplyUser($user, $uid, $json, $opts, $deps, $target);
        if ($target !== null) $targets[(string) $uid] = pmssMemswIsUnlimited($target) ? -1 : intdiv($target, 1048576);
        if ($mode === 'error') { $counts['errors']++; $selectedFailed = true; }
        if ($mode === 'noslice') $counts['skipped_no_slice']++;
        if ($mode === 'no_ram') $counts['no_ram']++;
        if (in_array($mode, ['bound', 'ratchet', 'repair', 'unlimited'], true)) $counts['written']++;
        if ($mode === 'ratchet') $counts['ratchet']++;
        if ($mode === 'repair') $counts['repaired']++;
    }
    // A single-account userConfig call answers only for that account.
    return ['accounts' => $counts, 'targets' => (object) $targets,
        'rc' => ($only !== null ? $selectedFailed : $counts['errors'] > 0) ? 1 : 0];
}

/** Run the account pass under the caller's lock and emit exactly one memsw.run summary; returns the exit code. */
function pmssMemswRunAccounts(array $opts, array $deps): int
{
    $cg = rtrim((string) $deps['memoryRoot'], '/').'/user.slice';
    if (!is_file($cg.'/memory.memsw.limit_in_bytes')) {
        echo "INFO: $cg/memory.memsw.limit_in_bytes absent (cgroup v2 or no swap accounting); nothing to do\n";
        return 0;
    }
    // Invalid host policy values are logged once per run and replaced by the shipped defaults.
    $resolved = pmssMemswPolicyResolve((array) ($deps['policy'] ?? []));
    $deps['policy'] = $resolved['policy'];
    foreach ($resolved['invalid'] as $bad) $deps['emit'](['event' => 'memsw.policy_invalid', 'source' => 'cgroup.policy.php', 'key' => $bad['key'], 'value' => $bad['value'], 'used' => $deps['policy'][$bad['key']] ?? null]);
    foreach ((array) ($deps['hostPolicyInvalid'] ?? []) as $bad) $deps['emit'](['event' => 'memsw.policy_invalid', 'source' => 'host file', 'key' => $bad['key'], 'value' => $bad['value'], 'used' => $deps['policy'][$bad['key']] ?? null]);
    $cycle = pmssMemswRunCycle($opts, $deps);
    $deps['emit'](['event' => 'memsw.run', 'swapMiB' => (int) $deps['swapTotalMiB'], 'swapEnabled' => $deps['policy']['swapEnabled'],
        'accounts' => $cycle['accounts'], 'targets' => $cycle['targets']]);
    return $cycle['rc'];
}
