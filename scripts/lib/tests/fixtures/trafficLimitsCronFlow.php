<?php
/**
 * Host-facing primitives of the traffic-limits cron, replaced by recorders. The cron body runs unchanged in this
 * namespace; $GLOBALS['scenario'] picks the account state: limit (GiB, -1 = unreadable), usage (MiB or null for no
 * usage file, false for an unreadable one), marker (age in seconds of the .enabled marker, or null).
 */
namespace TrafficLimitsCronFixture;

$GLOBALS['events'] = [];
register_shutdown_function(static function () { echo "\n@@EVENTS@@".json_encode($GLOBALS['events'])."\n"; });

function ev(string $kind, ...$data): void { $GLOBALS['events'][] = array_merge([$kind], $data); }

function pmssCronLockAcquire($name) { return true; }
function pmssDirEnsureExists($path, $mode) { return true; }
function pmssListManagedUsersResult($script) { return ['fixtur01']; }
function pmssListManagedUsersFromResult($result) { return $result; }
function networkLoadConfig() { return []; }
function networkFireqosReconcile($config, $users) { ev('fireqos_reconcile', $users); }
function pmssUserLog($user, $message) { ev('user_log', $user); }
function pmssTrafficStatsPath($user) { return '/fixture/stats/'.$user; }
function file_exists($path)
{
    if ($path === '/fixture/stats/fixtur01') return $GLOBALS['scenario']['usage'] !== null;
    if (strpos($path, '/var/run/pmss/trafficLimits/') === 0) return $GLOBALS['scenario']['marker'] !== null;
    return \file_exists($path);
}
function filemtime($path) { return time() - $GLOBALS['scenario']['marker']; }
class UserConfigStore { public function get($user) { return []; } }

function pmssTrafficLimitRootStateRead($user, $store = null)
{
    $limit = $GLOBALS['scenario']['limit'];
    return ['limitGiB' => max(0, $limit), 'bonusGiB' => 0, 'effectiveLimitGiB' => max(0, $limit), 'limitUnreadable' => $limit < 0];
}
function pmssTrafficReadRootOwnedStatsPayload($path, $user)
{
    ev('usage_read', $path);
    return is_float($GLOBALS['scenario']['usage']) ? ['raw' => ['month' => $GLOBALS['scenario']['usage']]] : null;
}
function pmssTrafficLimitThrottleClearUnlimited($user, $marker) { ev('clear_unlimited', $user, $marker); return true; }
function pmssTrafficLimitThrottleReconcileWithoutUsage($user, $marker, $cooldown) { ev('reconcile_without_usage', $user, $cooldown); return true; }
function pmssTrafficLimitMarkerTouch($user, $marker, $cap = null) { ev('marker_touch', $user, $cap); return true; }
function pmssTrafficLimitThrottleApply($user, $cap, $enable = true, $homeRoot = '/home') { ev('throttle_apply', $user, $cap, $enable); return true; }
function pmssTrafficLimitThrottleLiftAfterCooldown($user, $marker, $reason, $homeRoot = '/home') { ev('lift_after_cooldown', $user, $reason); return true; }
function pmssTrafficLimitThrottleOrphanReconcile($user, $cap, $marker) { ev('orphan_reconcile', $user, $cap); return true; }
