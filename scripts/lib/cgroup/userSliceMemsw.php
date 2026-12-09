<?php
/**
 * Keep the memory+swap limit of user.slice at its memory limit plus a swap headroom on cgroup v1
 * (ADR 0298 for the mechanism, ADR 0373 for the headroom).
 *
 * ADR 0296 bounds the tenants' memory with one MemoryMax on user.slice. On v1 systemd writes only
 * memory.limit_in_bytes, so the guest's own swap-out still lets a runaway tenant leave the slice's
 * RAM figure at the bound while its swapped part grows; the kernel then reclaims for minutes before
 * it kills. A finite memory.memsw.limit_in_bytes makes the kernel count RAM plus swap against it and
 * kill once it is overflowed (mm/memcontrol.c try_charge_memcg: a memsw overflow reclaims without
 * swap). systemd cannot express this on v1 (MemorySwapMax is v2 only). Swap is not part of the RAM,
 * so the limit is the bound plus a headroom, not the bound: a swapped page does not use up room that
 * a resident page needs (userSliceSwapHeadroom.php).
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once dirname(__DIR__).'/systemdSliceProperties.php';

const PMSS_USER_SLICE_MEMSW_CGROUP = '/sys/fs/cgroup/memory/user.slice';
/** The kernel reports "no limit" as a huge page-aligned value; anything from here up is no limit. */
const PMSS_USER_SLICE_MEMSW_UNLIMITED = 4611686018427387904;

/** Systemd's MemoryMax text as a byte limit: -1 for infinity, null when unreadable or zero. */
function pmssUserSliceMemswTarget(string $systemdValue): ?int
{
    // A corrupt direct observation must not become a limit or infinity after trimming.
    if (strpos($systemdValue, "\0") !== false) return null;
    $value = trim($systemdValue);
    if ($value === 'infinity') {
        return -1;
    }
    return preg_match('/^[0-9]{1,18}$/D', $value) === 1 && (int) $value > 0 ? (int) $value : null;
}

/** Parse a sysfs byte limit exactly, retaining zero as the caller's unreadable-limit fallback. */
function pmssUserSliceMemswLimitParse(string $raw): int
{
    return pmssUnsignedDecimalIntParse($raw, true) ?? 0;
}

/**
 * The ordered writes that bring the memory limit of user.slice to $target (bytes or -1) and its memsw limit
 * to $target plus $swapHeadroom bytes, as ['writes' => [[file, value], ...], 'note' => string|null]. An
 * unlimited target keeps both unlimited; a headroom of 0 is the ADR 0298 rule (both limits equal). The
 * kernel refuses a memory limit above the memsw limit, so memsw is written first when the current memory
 * limit fits under the new memsw limit and memory first otherwise. A memsw limit below what the tenants
 * hold as anonymous memory plus swap would make the kernel purge all page cache for nothing (it fails
 * after that), so it is not written; the next run retries.
 */
function pmssUserSliceMemswPlan(int $target, int $memory, int $memsw, int $anonPlusSwap, int $swapHeadroom = 0): array
{
    $unlimited = static function (int $v): int { return $v >= PMSS_USER_SLICE_MEMSW_UNLIMITED ? PHP_INT_MAX : $v; };
    $want = $target < 0 ? PHP_INT_MAX : $target;
    // Swap rides on top of the RAM bound; a sum past the kernel's own "no limit" value is no limit.
    $wantMemsw = $want === PHP_INT_MAX ? PHP_INT_MAX : $unlimited(pmssIntAdd($want, max(0, $swapHeadroom)) ?? PHP_INT_MAX);
    $memory = $unlimited($memory);
    $memsw = $unlimited($memsw);
    $text = static function (int $v): string { return $v === PHP_INT_MAX ? '-1' : (string) $v; };
    $setMemory = ['memory.limit_in_bytes', $text($want)];
    $setMemsw = ['memory.memsw.limit_in_bytes', $text($wantMemsw)];

    if ($wantMemsw < $memsw && $anonPlusSwap > $wantMemsw) {
        return ['writes' => [], 'note' => "tenants hold $anonPlusSwap bytes of anonymous memory plus swap, above the bound $wantMemsw: memsw limit not written"];
    }
    $writes = $memory <= $wantMemsw ? [$setMemsw, $setMemory] : [$setMemory, $setMemsw];
    // Each limit is compared with its own target: the memsw target is the memory target plus the headroom.
    $writes = array_values(array_filter($writes, static function (array $w) use ($memory, $memsw, $want, $wantMemsw): bool {
        return $w[0] === 'memory.limit_in_bytes' ? $memory !== $want : $memsw !== $wantMemsw;
    }));
    return ['writes' => $writes, 'note' => null];
}

/** Anonymous memory, shared memory and swap held under the slice, from its memory.stat text. */
function pmssUserSliceMemswAnonPlusSwap(string $memoryStat): int
{
    // A corrupt row must not disappear as zero usage and authorize reclaiming writes.
    if (strpos($memoryStat, "\0") !== false) return PHP_INT_MAX;
    $sum = 0;
    foreach (['total_rss', 'total_shmem', 'total_swap'] as $key) {
        // Keep missing counters at zero, but never skip a malformed first observation.
        if (preg_match('/^'.$key.'(?:[^\S\n][^\n]*)?$/m', $memoryStat, $row) !== 1) continue;
        if (preg_match('/^'.$key.' ([0-9]+)$/D', $row[0], $m) !== 1) return PHP_INT_MAX;
        // Saturate before addition so an oversized observation still blocks unsafe lowering.
        if (($sum = pmssIntAdd($sum, (int) $m[1])) === null) return PHP_INT_MAX;
    }
    return $sum;
}

/** One sysfs write through timeout(1): lowering a limit below usage reclaims inside the write. */
function pmssUserSliceMemswWrite(string $file, string $value): bool
{
    // Quoting does not prevent tee options; reject corrupt paths and multi-value input before launch.
    if ($file === '' || $file[0] === '-' || strpos($file, "\0") !== false
        || preg_match('/\A(?:-1|[0-9]+)\z/', $value) !== 1) {
        return false;
    }
    $p = proc_open('timeout --kill-after=5s 30s tee '.escapeshellarg($file), [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    if (!is_resource($p)) {
        return false;
    }
    // A launched child does not prove stdin was acquired; never write or close a non-stream.
    if (!pmssStreamHandleIsOpen($pipes[0] ?? null)) {
        pmssProcessTerminateAndClose($p);
        return false;
    }
    $input = $value."\n";
    try {
        $written = fwrite($pipes[0], $input) === strlen($input);
    } finally {
        // Attempt both cleanup steps even when writing or closing stdin throws.
        try {
            $closed = fclose($pipes[0]);
        } finally {
            try {
                $rc = proc_close($p);
            } catch (\Throwable $error) {
                // A failed reap still owns the child; an already-reaped child is left alone.
                if (is_resource($p)) {
                    pmssProcessTerminateAndClose($p);
                }
                throw $error;
            }
        }
    }
    // Only the native close-success result can certify a completed sysfs write.
    return $written && $closed === true && $rc === 0;
}
