<?php
/** Resolve customer statistics cgroup sources and format their counters. */

/** Detect a readable cgroup directory for display purposes. */
function pmssStatsCgroupDirDetect(string $uid, array $overrides = []): string
{
    if (is_string($overrides['cgroup_dir'] ?? null) && $overrides['cgroup_dir'] !== '') {
        return rtrim($overrides['cgroup_dir'], '/');
    }

    $candidates = is_array($overrides['cgroup_dir_candidates'] ?? null)
        ? $overrides['cgroup_dir_candidates']
        : array('/sys/fs/cgroup/user.slice/user-'.$uid.'.slice', '/sys/fs/cgroup/unified/user.slice/user-'.$uid.'.slice', '/sys/fs/cgroup/memory/user.slice/user-'.$uid.'.slice');
    foreach ($candidates as $candidate) {
        if (function_exists('pmssCustomerCgroupDirOwnsMemoryController')
            && pmssCustomerCgroupDirOwnsMemoryController($candidate)) {
            return $candidate;
        }
    }

    $cgroupFile = (string) ($overrides['self_cgroup_file'] ?? '/proc/self/cgroup');
    $entries = function_exists('pmssCustomerCgroupSelfEntries') ? pmssCustomerCgroupSelfEntries($cgroupFile) : array();
    foreach ($entries as $entry) {
        $controllers = is_array($entry['controllers'] ?? null) ? $entry['controllers'] : array();
        $roots = in_array('memory', $controllers, true)
            ? array('/sys/fs/cgroup/memory', '/sys/fs/cgroup', '/sys/fs/cgroup/unified')
            : array('/sys/fs/cgroup', '/sys/fs/cgroup/unified');
        foreach ($roots as $root) {
            $candidate = $root.(string) ($entry['path'] ?? '');
            if (function_exists('pmssCustomerCgroupDirOwnsMemoryController')
                && pmssCustomerCgroupDirOwnsMemoryController($candidate)) {
                return $candidate;
            }
        }
    }

    return '';
}

/**
 * Read user-slice counters directly from cgroupfs.
 *
 * @return array<string,int|null>
 */
function pmssStatsCgroupCountersRead(string $uid, string $cgroupDir): array
{
    if (!function_exists('pmssCustomerCgroupMemoryRead')) {
        return array_fill_keys(array('memory_current', 'memory_high', 'memory_max', 'tasks_current'), null);
    }
    return pmssCustomerCgroupMemoryRead($uid, $cgroupDir) + array(
        'tasks_current' => pmssCustomerCgroupCounterRead(pmssCustomerCgroupCounterPaths($uid, $cgroupDir, 'pids.current', 'pids', 'pids.current')),
    );
}

/** Format a cgroup counter for the base-resource text block. */
function pmssStatsCgroupCounterText($value, bool $bytes = false): string
{
    if ($value === null) {
        return 'n/a';
    }

    return $bytes && function_exists('pmssFormatBytes') ? pmssFormatBytes((float) $value) : (string) $value;
}
