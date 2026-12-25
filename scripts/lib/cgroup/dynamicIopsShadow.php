<?php
/**
 * Bounded allocation inputs and the private enforce-cycle log; the apply cron writes the caps.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
require_once __DIR__.'/dynamicIopsPolicy.php';
require_once __DIR__.'/ioCeilingHistory.php';
require_once __DIR__.'/dynamicIopsContention.php';
require_once __DIR__.'/dynamicIopsProbe.php';

/** Tail complete records only, rejecting redirected paths and substituted inodes. */
function pmssDynamicIopsTailLines(string $path): array
{
    if (!pmssPathTargetIsSafe($path, false, true) || !pmssUserFileStatIsSingleRegular($stat = @lstat($path))) return [];
    $handle = pmssRegularFileOpenVerified($path, $stat, $opened);
    if ($handle === false) return [];
    try {
        // Only native nonnegative sizes can establish the bounded log-tail offset.
        if (!is_int($opened['size'] ?? null) || $opened['size'] < 0) return [];
        $offset = max(0, $opened['size'] - 65536);
        if (fseek($handle, $offset) !== 0) return [];
        $raw = stream_get_contents($handle, 65536);
        if (!is_string($raw)) return [];
        $lines = explode("\n", $raw);
        if ($offset > 0) array_shift($lines);
        array_pop($lines); // A growing log's final partial record is never evidence.
    } finally {
        $closed = fclose($handle);
    }
    // A failed close leaves this acquisition incomplete; do not use its records.
    return $closed === true ? $lines : [];
}

/** Decode the existing serialized iostat records without instantiating classes. */
function pmssDynamicIopsHistory(string $path): iterable
{
    foreach ([$path.'.1', $path] as $file) {
        foreach (pmssDynamicIopsTailLines($file) as $line) {
            if (strlen($line) > 8192 || strpos($line, ' || ') !== 19) continue;
            if (($row = pmssSerializedArrayDecode(substr($line, 23))) !== null) yield $row;
        }
    }
}

/** Use only the latest successful 4k random-read measurement of this mount device. */
function pmssDynamicIopsBenchmark(string $path, string $homeDevice): ?float
{
    $latest = null; $time = 0;
    foreach ([$path.'.1', $path] as $file) {
        foreach (pmssDynamicIopsTailLines($file) as $line) {
            $row = pmssJsonDecodeAssoc($line);
            if ($row === null || ($row['ok'] ?? null) !== true || ($row['device'] ?? null) !== $homeDevice
                || !in_array($row['test'] ?? null, ['home-device-randread-4k', 'randread-small'], true)) continue;
            $stamp = is_string($row['run_ts'] ?? null) ? strtotime($row['run_ts']) : false;
            $value = pmssFiniteNonNegativeFloat($row['metrics']['read_iops'] ?? null);
            if ($stamp !== false && $stamp >= $time && $stamp <= time() && $value !== null && $value > 0) {
                $time = $stamp; $latest = $value;
            }
        }
    }
    return $latest;
}

/** Reuse one logged host pool for the remainder of its five-minute slot. Never advance a probe or latency step. */
function pmssDynamicIopsDemandCaps(array $users, array $policy, array $settings, string $majMin, bool $readOnly, array &$observed): array
{
    $now = time();
    $state = pmssJsonFileReadAssoc(pmssResolvePathFromEnv('PMSS_DYNAMIC_IOPS_STEER_STATE', '/var/run/pmss/dynamic-iops-steer.json'), true);
    $then = $state['time'] ?? null;
    $pool = pmssFiniteNonNegativeFloat($state['pool'] ?? null);
    if (!is_int($then) || $then > $now - 60 || intdiv($then, 300) !== intdiv($now, 300)
        || ($state['device'] ?? null) !== $majMin || $pool === null || $pool <= 0 || $pool >= PHP_INT_MAX) return [];

    $observed = pmssDynamicIopsContentionObserve($users, $majMin, $now, $readOnly,
        PMSS_DYNAMIC_IOPS_CONTENTION_STATE_DEFAULT, PMSS_CGROUP_UNIFIED_ROOT, '/proc/pressure/io', $then);
    if (!$observed) return [];
    $result = pmssDynamicIopsProject($users, $policy, $settings, ['pool' => $pool, 'fallback' => null],
        $observed['rates'], $observed['wants_more']);
    // Unknown demand reserves share, but a reset counter or missing kernel cap cannot authorise a change.
    $caps = pmssDynamicIopsReadCaps($users, $policy, $result) ?? [];
    foreach ($caps as $user => $cap) {
        if (!isset($observed['rates'][$user], $observed['caps'][$user]) || $observed['caps'][$user] <= 0) unset($caps[$user]);
    }
    return $caps;
}

/** Collect once per enforce cycle; read-only previews never publish, record or write caps. */
function pmssDynamicIopsShadowCycle(array $users, array $policy, ?array &$result = null, bool $readOnly = false,
    bool $cohortComplete = true, ?array &$contention = null, ?string $device = null, ?string $majMin = null): bool
{
    $result = null;
    $contention = [];
    $settings = pmssDynamicIopsSettings($policy);
    if (($settings['mode'] ?? $policy['cgroup']['dynamicIops']['mode'] ?? null) === 'off') return true;
    $readOnly = $readOnly || pmssEnvFlagEnabled('PMSS_DRY_RUN');
    $now = time();
    $steerPath = pmssResolvePathFromEnv('PMSS_DYNAMIC_IOPS_STEER_STATE', '/var/run/pmss/dynamic-iops-steer.json');
    $steer = pmssJsonFileReadAssoc($steerPath, true) ?? [];
    $then = $steer['time'] ?? null;
    // A second full pass in one slot supersedes the first even if collection throws. Keep the latency seed.
    if (!$readOnly && isset($steer['pool']) && is_int($then) && intdiv($then, 300) === intdiv($now, 300)) {
        unset($steer['pool'], $steer['device']);
        if (!pmssAtomicJsonFileWrite($steerPath, $steer, 0600)) return false;
    }
    if ($settings === null) return false;
    // Use the writer's device snapshot so observation and application target the same queue.
    $device = $device ?? pmssCgroupPolicyMountSourceResolve('/home');
    $md = pmssCgroupPolicyHomeDeviceIsMdBacked($device);
    $media = pmssCgroupPolicyHomeStorageClassResolve($device);
    $class = $md ? null : $media;
    $statePath = pmssResolvePathFromEnv('PMSS_IO_CEILING_STATE_PATH', PMSS_IO_CEILING_STATE_PATH_DEFAULT);
    $state = pmssJsonFileReadAssoc($statePath, true);
    $stamp = is_string($state['computed_at'] ?? null) ? strtotime($state['computed_at']) : false;
    $legacyPassive = pmssIoCeilingPublishedReadIops($statePath);
    $passive = $stamp !== false && $stamp <= $now && $stamp >= $now - 86400 ? $legacyPassive : null;
    $majMin = $majMin ?? ($device !== '' ? pmssCgroupPolicyDeviceMajorMinorResolve($device) : null);
    $contention = $majMin === null ? ['rows' => [], 'current' => null, 'held' => [], 'rates' => [], 'wants_more' => []]
        : pmssDynamicIopsContentionObserve($users, $majMin, $now, $readOnly);
    // Stall of accounts held at their own cap is not contention; scale host samples to what remains.
    $pressure = pmssDynamicIopsPressure(pmssDynamicIopsContentionScale(
        pmssDynamicIopsHistory('/var/log/pmss/iostat-history.log'), $contention['rows']), $now);
    // Solid state retains its previous multiplier; md members decide the media.
    $pressure['previous_multiplier'] = is_int($then) && $then < $now && $now - $then <= 900
        ? pmssFiniteNonNegativeFloat($steer['multiplier'] ?? null) : null;
    // Virtio reports rotational=1 on both plan families. Only a current, known fleet tier can correct it.
    $fleetCompare = pmssJsonFileReadAssoc(pmssResolvePathFromEnv('PMSS_FLEET_COMPARE_PATH', '/var/lib/pmss/public/fleetCompare.json'), true);
    $pressure['media'] = $media ?? 'hdd';
    if ($media === 'hdd' && !$md && preg_match('~\A/dev/vd[a-z]+[0-9]*\z~', $device) === 1
        && pmssDynamicIopsFleetCurrent($fleetCompare, $now)
        && in_array($fleetCompare['tier'] ?? null, ['M1000-SSD', 'M10G-SSD', 'M1000-NVMe'], true)) {
        $pressure['media'] = 'ssd';
        $pressure['media_source'] = 'fleet-tier';
    }
    // Solid state steers against the group median or its own quiet floor (ADR 0237).
    $ownFloor = $passive !== null ? pmssFiniteNonNegativeFloat($state['ioping_floor_ms'] ?? null) : null;
    $pressure['latency_reference_ms'] = pmssDynamicIopsLatencyReference($fleetCompare, $ownFloor, $now);
    $allowed = !$md && pmssCgroupPolicyReadIopsDerivationAllowed($legacyPassive, pmssCgroupPolicyReadIopsClassFloor($class, $policy), count($users));
    $benchmark = pmssDynamicIopsBenchmark('/var/log/pmss/benchmark-storage.jsonl', $device);
    $result = pmssDynamicIopsAllocate($users, $policy, $pressure, $passive, $benchmark, $class, $allowed, $legacyPassive,
        $contention['rates'], $contention['wants_more']);
    $probe = null;
    $probePath = pmssResolvePathFromEnv('PMSS_DYNAMIC_IOPS_PROBE_STATE', '/var/lib/pmss/dynamic-iops-probe.json');
    if ($pressure['media'] === 'hdd') {
        // Check the existing allocation guards before accepting work; fallback cycles cannot form pairs.
        $probe = pmssDynamicIopsProbeCycle(pmssJsonFileReadAssoc($probePath, true), $settings,
            $contention['bytes'] ?? [], $now, (string) gethostname(), ($pressure['md_sync'] ?? false) === true,
            $cohortComplete && pmssDynamicIopsReadCaps($users, $policy, $result) !== null,
            $contention['probe_held'] ?? false);
        $pressure['probe_multiplier'] = $probe['multiplier'];
        $result = pmssDynamicIopsAllocate($users, $policy, $pressure, $passive, $benchmark, $class, $allowed, $legacyPassive,
            $contention['rates'], $contention['wants_more']);
        if ($result !== null) $result['probe'] = $probe['probe'];
    }
    if ($result === null) $result = ['fallback' => 'allocation-failed'];
    // A partial config scan cannot safely redistribute the full host pool.
    if (!$cohortComplete) $result['fallback'] = 'incomplete-account-configs';
    $result['read_caps'] = pmssDynamicIopsReadCaps($users, $policy, $result);
    if ($result['read_caps'] === null && $result['fallback'] === null) $result['fallback'] = 'invalid-read-cap-map';
    $result['read_action'] = $result['read_caps'] === null ? 'keep-kernel' : 'apply';
    $result['contention'] = $contention['current'];
    if ($readOnly) return true;
    if ($probe !== null && pmssEnsureSafeDir(dirname($probePath), 0755)) {
        pmssAtomicJsonFileWrite($probePath, $probe['state'], 0600);
    }
    $payload = pmssJsonEncodeSafe(['schema_version' => 2, 'timestamp' => gmdate('c', $now),
        'event' => 'dynamic_iops_enforce', 'mode' => $settings['mode'], 'md_enforcement_excluded' => false,
        'settings' => $settings] + $result);
    $logged = $payload !== null && pmssRunSnapshotLogTask(__FILE__, 'PMSS_DYNAMIC_IOPS_LOG', '/var/log/pmss/dynamic-iops.jsonl',
        static function ($handle) use ($payload): int { return pmssStreamWriteAll($handle, $payload."\n") ? 0 : 1; }) === 0;
    if ($logged && $result['read_action'] === 'apply' && $majMin !== null && pmssEnsureSafeDir(dirname($steerPath), 0755)) {
        $next = ['time' => $now, 'device' => $majMin, 'pool' => $result['pool']];
        if ($result['steer'] === 'latency') $next['multiplier'] = $result['multiplier'];
        pmssAtomicJsonFileWrite($steerPath, $next, 0600);
    }
    return $logged;
}
