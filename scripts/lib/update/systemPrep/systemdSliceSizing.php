<?php
/** Host-capacity defaults and policy projection for the shared user slice. @license GPL-3.0-only */

/** Render numeric policy once; return the template's own tokens rather than a second sizing schema. */
function pmssSystemdSliceSizing(array $policy, int $totalMiB, int $cpuThreads): array
{
    // MemoryHigh has a 250 MiB floor; MemoryMax cannot exceed 95% of host memory, when that was detected (0 = unknown).
    $high = max(250, pmssNumericInt($policy['memoryHighMiB'] ?? null) ?? (int) floor($totalMiB * 0.10));
    $max = pmssNumericInt($policy['memoryMaxMiB'] ?? null) ?? (int) floor($high * 1.25);
    $quota = $policy['cpuQuotaPercent'] ?? null;
    $values = [
        '%%USER_CGROUP_MEMORY_HIGH%%' => (string) $high,
        '%%USER_CGROUP_MEMORY_MAX%%' => (string) ($totalMiB > 0 ? min($max, (int) floor($totalMiB * 0.95)) : $max),
    ];
    // All three integer overrides share the same numeric acceptance and cast rule.
    foreach ([
        'CPU_WEIGHT' => ['cpuWeight', 200],
        'IO_WEIGHT' => ['ioWeight', 200],
        // TasksMax counts threads; scale by the larger of CPU threads and memory GiB.
        'TASKS_MAX' => ['tasksMax', max(2048, min(16384, 512 * max($cpuThreads, $totalMiB > 0 ? (int) ceil($totalMiB / 1024) : 0)))],
    ] as $token => [$key, $default]) {
        $values['%%USER_CGROUP_'.$token.'%%'] = (string) (pmssNumericInt($policy[$key] ?? null) ?? $default);
    }
    // Reserve 15% of detected CPU capacity; retain the six-core detection fallback.
    $values['%%USER_CGROUP_CPU_QUOTA%%'] = is_string($quota) && strtolower($quota) === 'infinity'
        ? 'infinity' : (pmssNumericInt($quota) ?? ($cpuThreads > 0 ? $cpuThreads * 85 : 600)).'%';
    return $values;
}
