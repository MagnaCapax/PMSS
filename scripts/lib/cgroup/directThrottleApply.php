<?php
/** Report direct throttle outcomes and reconcile read-cap clearing. @license GPL-3.0-only */

require_once __DIR__.'/directApply.php';

/** Keep counters, diagnostics and audit order shared across the two positive-cap writers. */
function pmssCgroupThrottleResultLog(array $result, string $user, int $uid, string $direction, string $unit,
    string $device, int $rate, string $source, bool $preview, int &$written, int &$errors): void
{
    if (!$result['ok']) {
        $errors++;
        syslog(LOG_WARNING, "$direction-$unit $user uid=$uid: ".$result['reason']);
    } elseif ($result['reason'] === 'written') {
        $written++;
        syslog(LOG_INFO, "$direction-$unit $user uid=$uid: $device $rate");
        pmssCgroupDirectAudit($user, $uid, $direction.'_'.$unit,
            pmssCgroupDirectDeviceValueParse($result['cur'], $device), $rate, $source);
    } elseif ($result['reason'] === 'dry-run' && $preview) {
        printf("[DRY-RUN] %-20s uid=%d %s: %s %d\n", $user, $uid,
            $unit === 'bps' ? $direction.'-bps' : $direction, $device, $rate);
    }
}

/** Clear a read cap, optionally only while the kernel still holds the budget's recorded value. */
function pmssCgroupIopsReadClear(string $user, int $uid, string $device, bool $dryRun,
    int &$written, int &$errors, ?int $recordedCap = null): bool
{
    $path = pmssCgroupDirectUserBlkioFilePath($uid, 'blkio.throttle.read_iops_device');
    if ($recordedCap !== null) {
        $held = is_file($path) ? pmssCgroupDirectDeviceValueParse(trim((string) @file_get_contents($path)), $device) : null;
        if ($held !== $recordedCap) return true;
    }
    $result = pmssIopsClearThrottle($path, $device, $dryRun);
    if (!$result['ok']) {
        $errors++;
        syslog(LOG_WARNING, 'read-iops '.($recordedCap === null ? 'clear' : 'budget release')." $user uid=$uid: ".$result['reason']);
    } elseif ($result['reason'] === 'written') {
        $written++;
        pmssCgroupDirectAudit($user, $uid, 'read_iops',
            $recordedCap ?? pmssCgroupDirectDeviceValueParse($result['cur'], $device), 0,
            $recordedCap === null ? 'dynamic-iops-off' : 'monthly-iops-budget-release');
    }
    return $result['ok'];
}
