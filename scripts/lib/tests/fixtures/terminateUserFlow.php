<?php
/**
 * Host-facing primitives of the account termination script, replaced by recorders.
 * The script itself runs unchanged inside this namespace; $GLOBALS['scenario'] selects the host state.
 */
namespace TerminateFlowFixture;

$GLOBALS['events'] = [];
$GLOBALS['gone'] = false;
$GLOBALS['reads'] = 0;
register_shutdown_function(static function () { echo "\n@@EVENTS@@".json_encode($GLOBALS['events'])."\n"; });

function ev(array $event): void { $GLOBALS['events'][] = $event; }
function scenario(string ...$names): bool { return in_array($GLOBALS['scenario'], $names, true); }

function pmssStdoutHeartbeatStartForStdout() {}
function pmssStdoutHeartbeatStop() {}
function pmssRequireHomeMounted($context = '') {}
function pmssToggleAppCatalogRead() { return require dirname(__DIR__, 4).'/etc/skel/www/toggleAppCatalog.php'; }
function pmssManagedHomeUsersList() { return scenario('resume') ? [] : ['fixtur01']; }
/** The account exists until its first userdel ran, unless the scenario leaves it behind. */
function pmssUserAccountLookup($name) { return scenario('resume', 'mismatch') || $GLOBALS['gone'] ? null : ['uid' => 1234]; }
function pmssTerminateUserResumeUid($name, $paths)
{
    ev(['resume_proof']);
    return scenario('resume') ? ['uid' => 1234, 'reason' => ''] : ['uid' => null, 'reason' => scenario('mismatch') ? 'owner_mismatch' : 'nothing_to_resume'];
}
function pmssTerminateUserResumeRunning($name) { return false; }
function pmssUserLifecycleRequireSignalSafe($action, $name, $allowMissing = false) { ev(['signal_guard', $allowMissing]); }
function pmssUserBillingIdentityRead($name, $key) { return '7001'; }
function is_dir($path) { return $path === '/home/fixtur01' || strpos($path, '/etc/letsencrypt/live/') === 0 || \is_dir($path); }
function file_exists($path) { return $path === '/home/fixtur01' || \file_exists($path); }
function realpath($path)
{
    if ($path !== '/home/fixtur01') return \realpath($path);
    return scenario('home_elsewhere') ? '/srv/elsewhere/fixtur01' : $path;
}
function sleep($seconds) { return 0; }
function shell_exec($command) { return "node.example.com\n"; }
/** Closed standard input; a loop that never gives up on it is cut short and reported. */
function fgets($handle)
{
    if (++$GLOBALS['reads'] > 3) { echo "CONFIRMATION LOOP\n"; exit(99); }
    return false;
}

function pmssUserLifecycleContextLog($action, $phase, $name, $extra = []) {}
function pmssUserLifecycleContextLogStatusMessage($action, $phase, $name, $status, $message, $extra = []) { ev(['log', $phase, $status]); }
function pmssUserLifecycleStep($action, $name, $step, $command, $dryRun)
{
    ev(['step', $step, $command, $dryRun]);
    if ($step === 'userdel_initial' && !scenario('userdel_fails')) $GLOBALS['gone'] = true;
    return 0;
}
function pmssUserLifecycleRunSteps($action, $name, $steps, $dryRun)
{
    $results = [];
    foreach ($steps as $step) $results[$step[0]] = pmssUserLifecycleStep($action, $name, $step[0], $step[1], $dryRun);
    return $results;
}
function pmssUserLifecycleRefreshNginxConfig($action, $name, $dryRun, $step, $command, $options = []) { return pmssUserLifecycleStep($action, $name, $step, $command, $dryRun); }

function pmssTerminateUserRemoveNginxRouteFiles($name, $dryRun) { ev(['routes_removed', $dryRun]); return true; }
function pmssTerminateUserReleaseRtorrentPortReservations($name, $file, $dryRun) { ev(['rtorrent_ports', $file, $dryRun]); return true; }
function pmssTerminateUserUnlinkPath($name, $phase, $path, $dryRun) { ev(['unlink', $phase, $path, $dryRun]); return true; }
function pmssTerminateUserClearPreinstallState($name, $dryRun, $accountPresent) { ev(['preinstall_state', $accountPresent, $dryRun]); return 'OK'; }
function pmssTerminateUserClearIopsBudgetState($name, $dryRun) { ev(['iops_state', $dryRun]); return true; }
function pmssTerminateUserArchiveUsageHistory($name, $dryRun) { ev(['usage_history', $dryRun]); return true; }
function pmssTerminateUserClearLinger($name, $dryRun) { ev(['linger', $dryRun]); return true; }
function pmssEnsureIntelRenderNodeDenies($logger) { ev(['render_node_denies']); }
function pmssUserCgroupSliceDropinsCleanup($uid, $accountPresent, $dryRun, $logger, $reload)
{
    ev(['slice_dropins', $uid, $accountPresent, $dryRun]);
    return !scenario('slice_cleanup_fails');
}
class users { public function removeUser($name) { ev(['db_removed', $name]); } }
