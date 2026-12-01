<?php
/**
 * Shared cgroup-v1 source acquisition for billing and performance projections.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
require_once __DIR__.'/v1Blkio.php';

/**
 * Acquire v1 sources once in telemetry order; billing may request just its non-IO fields.
 * Missing counters are omitted. Each direction's IO ops use its bytes accounting family.
 * $ioDevices (major:minor => true) limits IO to those devices and marks io_scope (#1297).
 */
function pmssResourceV1ReadMetrics(int $uid, ?string $cgroupRoot = null, ?array $wanted = null, ?array $ioDevices = null): array
{
    // Refuse malformed roots before suffixes can turn an empty root into host paths.
    if ($cgroupRoot !== null && ($cgroupRoot === '' || pmssFilesystemPathHasNulByte($cgroupRoot))) return [];
    // Validate the entire selection before array_flip() or any counter acquisition.
    foreach ($wanted ?? [] as $field) {
        if (!is_string($field) && !is_int($field)) return [];
    }
    $root = rtrim($cgroupRoot ?? '/sys/fs/cgroup', '/');
    $slice = '/user.slice/user-'.$uid.'.slice/';
    // Scalar files and key/value files share a source traversal, not consumer-specific readers.
    $sources = [
        'cpuacct/cpuacct.usage' => 'cpu_usage_nsec',
        'cpuacct/cpuacct.stat' => ['cpu_user_ticks' => 'user', 'cpu_system_ticks' => 'system'],
        'cpu/cpu.stat' => ['cpu_nr_periods' => 'nr_periods', 'cpu_nr_throttled' => 'nr_throttled', 'cpu_throttled_nsec' => 'throttled_time'],
        'memory/memory.usage_in_bytes' => 'mem_current',
        'memory/memory.max_usage_in_bytes' => 'mem_peak',
        'memory/memory.limit_in_bytes' => 'mem_limit',
        'memory/memory.failcnt' => 'mem_failcnt',
        'memory/memory.memsw.usage_in_bytes' => 'memsw_current',
        'memory/memory.oom_control' => ['mem_oom_kill' => 'oom_kill'],
        'memory/memory.stat' => array_combine(
            array_map(static function (string $field): string { return 'mem_'.$field; }, $memoryFields = [
                'rss', 'cache', 'rss_huge', 'mapped_file', 'swap', 'shmem', 'dirty', 'writeback',
                'pgfault', 'pgmajfault', 'pgpgin', 'pgpgout',
                'inactive_anon', 'active_anon', 'inactive_file', 'active_file', 'unevictable', 'total_rss', 'total_cache',
            ]), $memoryFields
        ),
        'pids/pids.current' => 'pids_current',
        'pids/pids.events' => ['pids_events_max' => 'max'],
    ];
    $wanted = $wanted === null ? null : array_flip($wanted);
    $metrics = [];
    foreach ($sources as $source => $fields) {
        [$controller, $file] = explode('/', $source, 2);
        $fields = is_string($fields) ? [$fields => ''] : $fields;
        if ($wanted !== null) $fields = array_intersect_key($fields, $wanted);
        if ($fields === []) continue;
        $path = $root.'/'.$controller.$slice.$file;
        $values = reset($fields) === '' ? ['' => pmssResourceLogReadSysfsCounter($path)]
            : pmssResourceLogReadMemoryStatFields($path, array_values($fields));
        foreach ($fields as $metric => $field) {
            if (isset($values[$field])) $metrics[$metric] = $values[$field];
        }
    }
    // Keep partial IO for telemetry; billing enforces its atomic group at projection time.
    $bytes = pmssResourceLogReadBlkioBytesWithSource($root.'/blkio'.$slice, 'blkio.bfq.io_service_bytes_recursive', 'blkio.throttle.io_service_bytes_recursive', $ioDevices);
    if ($bytes !== null) {
        $ops = pmssResourceLogReadBlkioReadWrite($root.'/blkio'.$slice.'blkio.'.$bytes['source'].'.io_serviced_recursive', $ioDevices);
        // BFQ can account reads but miss writes on md hosts (#1296). Keep reads and use
        // a complete throttle write pair; a distinct source makes either transition reseed.
        if ($bytes['source'] === 'bfq' && $bytes['write'] === 0 && $ops !== null && $ops['write'] === 0) {
            $writeBytes = pmssResourceLogReadBlkioReadWrite($root.'/blkio'.$slice.'blkio.throttle.io_service_bytes_recursive', $ioDevices);
            $writeOps = pmssResourceLogReadBlkioReadWrite($root.'/blkio'.$slice.'blkio.throttle.io_serviced_recursive', $ioDevices);
            if ($writeBytes !== null && $writeBytes['write'] > 0 && $writeOps !== null) {
                $bytes['write'] = $writeBytes['write'];
                $ops['write'] = $writeOps['write'];
                $bytes['source'] = 'bfq-read-throttle-write';
            }
        }
        $metrics += ['io_bytes_read' => $bytes['read'], 'io_bytes_write' => $bytes['write'], 'io_source' => $bytes['source'],
            'io_scope' => $ioDevices === null ? 'recursive' : 'home-recursive'];
        if ($ops !== null) $metrics += ['io_ops_read' => $ops['read'], 'io_ops_write' => $ops['write']];
    }
    return $metrics;
}
