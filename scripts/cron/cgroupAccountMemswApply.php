#!/usr/bin/env php
<?php
/**
 * Bound each account's memory plus swap on cgroup v1 (ADR 0394, extends ADR 0373).
 *
 * Sets memory.memsw.limit_in_bytes of every user-<uid>.slice to its RAM limit plus a swap headroom:
 * min(installed swap, clamp(swapFloorMiB, sold RAM / swapDivider, swapCeilMiB)), or the account's own
 * swapMaxMiB. The keys live in cgroup.policy.php; a root-owned file named by the key under /etc/seedbox/config
 * overrides one for this server (docs/cgroup.md). Never writes below usage: an account over its bound is held
 * at its usage and the value only falls as usage falls. Repairs a RAM raise the kernel refused. The memory plus
 * swap limit of user.slice itself is cgroupUserSliceMemswApply.php (ADR 0373) and is not touched here.
 * Runs at boot, every five minutes from root cron, after the slice step of update.php and after userConfig.php.
 * Usage: cgroupAccountMemswApply.php [--dry-run] [--user=NAME] [--unlimit]
 * --user handles one account and waits up to 60 s for the shared lock. --unlimit lifts the account's memsw
 * limit (every account's without --user); the next normal run bounds it again unless swapEnabled is false.
 * --dry-run plans without writing. One JSON memsw.run summary plus account events go to stdout and syslog (pmss-memsw).
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

declare(strict_types=1);

require_once __DIR__.'/../lib/runtime.php';
require_once __DIR__.'/../lib/cgroup/memswLimitRun.php';
require_once __DIR__.'/../lib/cgroup/policy.php';
require_once __DIR__.'/../lib/user/userConfigStore.php';

$args = $argv ?? [];
$opts = ['dryRun' => in_array('--dry-run', $args, true), 'unlimit' => in_array('--unlimit', $args, true)];
foreach ($args as $arg) {
    if (strpos($arg, '--user=') === 0) $opts['user'] = substr($arg, 7);
}
if (isset($opts['user']) && !pmssValidateUsername($opts['user'])) exit(pmssCliReturnWithStderr("FATAL: invalid --user\n", 2));
if (!function_exists('posix_geteuid') || !function_exists('posix_getpwnam')) {
    exit(pmssCliReturnWithStderr("FATAL: POSIX extension required to resolve managed user UIDs\n", 2));
}
if (posix_geteuid() !== 0 && !$opts['dryRun']) exit(pmssCliReturnWithStderr("FATAL: must run as root (writes cgroupfs)\n", 2));

// ADR 0049: both modes use one cron lock; userConfig waits for it instead of skipping.
if (isset($opts['user'])) {
    $lockPath = pmssRuntimeLockPath('pmss-cgroupAccountMemswApply.lock');
    for ($i = 0; ($lock = pmssLockFileAcquire($lockPath, true)) === false && $i < 60; $i++) sleep(1);
    if ($lock === false) exit(pmssCliReturnWithStderr("FATAL: lock busy for 60 s\n", 75));
} else {
    $lock = pmssCronLockAcquire('cgroupAccountMemswApply');
}
$root = pmssResolvePathFromEnv('PMSS_CGROUP_MEMORY_ROOT', '/sys/fs/cgroup/memory');
if (!is_file($root.'/user.slice/memory.memsw.limit_in_bytes')) {
    echo "INFO: $root/user.slice/memory.memsw.limit_in_bytes absent (cgroup v2 or no swap accounting); nothing to do\n";
    exit(0);
}
$meminfo = (string) @file_get_contents('/proc/meminfo');
// An unreadable SwapTotal must never become zero headroom for every account.
if (preg_match('/^SwapTotal:\s+([0-9]+)\s+kB/m', $meminfo, $m) !== 1) exit(pmssCliReturnWithStderr("FATAL: cannot read SwapTotal from /proc/meminfo\n", 1));
openlog('pmss-memsw', LOG_PID, LOG_DAEMON);
// Per-server overrides (one root-owned file per key in the config directory) win over the shipped policy.
$configDir = pmssResolvePathFromEnv('PMSS_CONFIG_DIR', '/etc/seedbox/config');
$host = pmssMemswHostPolicyRead($configDir);
// Each systemctl call has a 15 s deadline (ADR 0104, as in cgroupBonusCpuWeightApply.php): a manager that does not
// answer ends the call, and the rest of this run reads nothing more. An account then keeps its live limit as the
// size base and nothing is repaired until the next cycle, instead of every account waiting in turn while the lock is held.
$managerSilent = false;
$systemdProperty = static function (string $slice, string $property) use (&$managerSilent): string {
    if ($managerSilent) return '';
    $show = pmssCommandCapture(pmssBuildSystemdShowCommand($slice, [$property]), 15);
    if ($show['rc'] === 124 || $show['rc'] === 137) $managerSilent = true;
    return $show['rc'] === 0 ? (string) (pmssParseSystemdPropertyOutput([$property], $show['stdout'])[$property] ?? '') : '';
};
$deps = [
    'memoryRoot' => $root, 'usersDir' => $configDir.'/users',
    'swapTotalMiB' => intdiv((int) $m[1], 1024), 'policy' => array_replace(pmssCgroupPolicyLoad($configDir), $host['values']), 'hostPolicyInvalid' => $host['invalid'],
    'uidResolver' => static function (string $user, int &$errors): ?int { return pmssCgroupDirectUserUidOrError($user, $errors); },
    'configuredMaxBytes' => static function (string $slice) use ($systemdProperty): ?int {
        return pmssUserSliceMemswTarget($systemdProperty($slice, 'MemoryMax'));
    },
    'configuredHighBytes' => static function (string $slice) use ($systemdProperty): string {
        return $systemdProperty($slice, 'MemoryHigh');
    },
    'emit' => static function (array $event): void {
        $line = json_encode(['ts' => gmdate('c')] + $event, JSON_UNESCAPED_SLASHES);
        echo $line."\n";
        syslog(strpos((string) $event['event'], 'error') !== false || strpos((string) $event['event'], 'invalid') !== false ? LOG_WARNING : LOG_INFO, (string) $line);
    },
    // The first hold of an account above its bound becomes its own stored swapMaxMiB, never replacing a value that exists (ADR 0394).
    'pin' => static function (string $user, int $mib) use ($configDir): bool {
        return (new UserConfigStore($configDir))->setSwapMaxMiBIfAbsent($user, $mib);
    },
];
$rc = pmssMemswRunAccounts($opts, $deps);
closelog();
exit($rc);
