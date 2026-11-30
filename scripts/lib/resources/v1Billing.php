<?php
/** Project shared cgroup-v1 observations into the atomic billing counter schema. */
require_once __DIR__.'/v1.php';

/**
 * Read per-user slice counters directly from the cgroup v1 sysfs tree.
 *
 * Every field is read independently and OMITTED when its source file is missing,
 * unreadable, or non-numeric (graceful absence — downstream `?? 0` applies). A slice
 * with no readable source at all returns null, matching the systemd path's contract.
 * Output keys match the v2 path exactly.
 */
function pmssResourceLogReadCountersV1(int $uid, ?string $cgroupRoot = null): ?array
{
    // The monthly IOPS budget bounds /home impact, so billing counts only the /home devices (#1297).
    // An injected root is a fixture tree with no block-device tree beside it: keep the all-device sum.
    $sample = pmssResourceV1ReadMetrics($uid, $cgroupRoot,
        ['cpu_usage_nsec', 'mem_current', 'pids_current', 'mem_total_rss', 'mem_rss', 'mem_total_cache', 'mem_cache'],
        $cgroupRoot === null ? pmssResourceLogHomeDeviceKeys() : null);
    $values = [];
    foreach (['cpu_nsec' => 'cpu_usage_nsec', 'memory' => 'mem_current', 'tasks' => 'pids_current'] as $key => $field) {
        if (isset($sample[$field])) $values[$key] = $sample[$field];
    }
    // Billing must not persist a partial IO baseline: recovered ops would become a phantom delta.
    // Source and scope travel with bytes AND ops so either switch reseeds (#707/#1022).
    if (isset($sample['io_ops_read'], $sample['io_ops_write'])) {
        $values += ['io_read' => $sample['io_bytes_read'], 'io_write' => $sample['io_bytes_write'],
            'io_read_ops' => $sample['io_ops_read'], 'io_write_ops' => $sample['io_ops_write'],
            'io_source' => $sample['io_source'], 'io_scope' => $sample['io_scope']];
    }
    // User processes live in child cgroups: prefer hierarchical totals, even when they are zero.
    foreach (['memory_anon' => ['mem_total_rss', 'mem_rss'], 'memory_file' => ['mem_total_cache', 'mem_cache']] as $key => $fields) {
        if (($value = $sample[$fields[0]] ?? $sample[$fields[1]] ?? null) !== null) $values[$key] = $value;
    }
    return $values === [] ? null : $values;
}
