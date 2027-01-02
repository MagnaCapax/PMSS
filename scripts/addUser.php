#!/usr/bin/env php
<?php
/**
 * PMSS user provisioning helper.
 *
 * Interactive helper invoked by operators and automation to provision a new
 * seedbox account. The script wraps useradd, skeleton configuration, service
 * wiring, and optional traffic limits into a single idempotent workflow so
 * freshly created users conform to the production baseline.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/lib/user/add/cli.php';

try {
    $cli = pmssAddUserParseCli(pmssCliArgv($argv ?? null));
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
if (!empty($cli['help'])) {
    echo $cli['usage'] . "\n";
    exit(0);
}
$user = $cli['user'];

require_once __DIR__.'/lib/runtime.php';
require_once __DIR__.'/lib/rtorrentConfig.php';
require_once __DIR__.'/lib/users.php';
require_once __DIR__.'/lib/userLifecycle.php';
require_once __DIR__.'/lib/user/log.php';
require_once __DIR__.'/lib/homeMount.php';
require_once __DIR__.'/lib/update.php';
require_once __DIR__.'/lib/update/users.php';
require_once __DIR__.'/lib/user/trafficLimit.php';
require_once __DIR__.'/lib/user/add/provisioningRuntime.php';
require_once __DIR__.'/lib/user/add/failureRollback.php';
require_once __DIR__.'/lib/user/add/systemUserCreate.php';
require_once __DIR__.'/lib/user/add/userConfigApply.php';
require_once __DIR__.'/lib/user/add/artifactVerification.php';
require_once __DIR__.'/lib/user/add/postProvision.php';
require_once __DIR__.'/lib/user/add/preflight.php';
require_once __DIR__.'/lib/runtime/stdoutHeartbeat.php';

// The backend reads this script over SSH and gives up after 15 s of silence, while useradd,
// the skeleton copy and the service setup routinely run for minutes without printing (PMSS#1187).
// Keep stdout alive the same way terminateUser, suspend and unsuspend do.
pmssStdoutHeartbeatStartForStdout();

// Guard: PMSS requires /home to be a separately mounted filesystem. Creating
// a user when /home is unavailable would write to the wrong location or fail
// in confusing ways. Abort early with a clear message.
pmssRequireHomeMounted('addUser.php');

$userDb = new users();

$user['name'] = pmssNormalizeUsername($user['name']);
pmssAddUserRuntimeInit();

// Provisioning runtime stats used for summary markers.
$provisionStart = microtime(true);
$provisionStats = [
    'steps'      => 0,
    'ok'         => 0,
    'err'        => 0,
    'last_error' => null,
];
$provisionFinalized = false;
$usernameValidationError = pmssUsernameCreateValidationError($user['name']);
if ($usernameValidationError !== null) {
    $errorMessage = sprintf('Invalid username "%s": %s', $user['name'], $usernameValidationError['detail']);
    pmssUserLifecycleContextLog(
        'add',
        'validate',
        $user['name'],
        array(
            'status'  => 'ERR',
            'code'    => $usernameValidationError['code'],
            'message' => $errorMessage,
        )
    );
    pmssAddUserFatalExit(
        'ERROR',
        $errorMessage,
        'invalid_username',
        array(
            'reason' => $usernameValidationError['code'],
            'detail' => $usernameValidationError['detail'],
        ),
        'ERROR: '.$errorMessage
    );
}

$lockPath = pmssRuntimeLockPath('pmss-addUser-'.$user['name'].'.lock');
$lockBusy = false;
// Close-on-exec: a job this run starts for the account may outlive it and must not keep the lock.
$lockHandle = pmssLockFileAcquire($lockPath, true, 'ce', false, true, $lockBusy);
// Busy first: pmssLockFileAcquire() closes the handle on contention and returns false with $lockBusy set.
if ($lockBusy) {
    pmssAddUserFatalExit('ERROR', 'Another addUser is already running for this user', 'lock_busy');
}
if ($lockHandle === false) {
    pmssAddUserFatalExit('ERROR', "Unable to open lock file: {$lockPath}", 'lock_open_failed');
}
$homePath = "/home/{$user['name']}";
pmssAddUserEnsurePreflightState($userDb, $user, $homePath);
pmssAddUserFailureRollbackInit($userDb, $user['name'], $homePath);

pmssAddUserSystemUserCreate($user, $homePath);
pmssAddUserUserConfigApply($userDb, $user, $homePath);
$appStartSteps = pmssUserAppProfileApply($user, $homePath);
if (!pmssUpdateUserEnvironment($user['name'])) {
    pmssAddUserFatalExit(
        'FAIL',
        'User web-root convergence failed; aborting provisioning',
        'web_root_convergence_failed'
    );
}

$userHomedirPath = $homePath;
// Execute per server additional config for user creation IF there is any
if (file_exists('/etc/seedbox/modules/basic/addUser.php')) {
    logProvisionMessage('Initiating basic module for addUser.php');
    include '/etc/seedbox/modules/basic/addUser.php';
}

// Finally start per-user services, refresh shared network state, and persist the optional traffic cap.
foreach (array_merge($appStartSteps, [
    ['Start lighttpd', sprintf('/scripts/startLighttpd %s', escapeshellarg($user['name']))],
]) as $step) runProvisionStep($step[0], $step[1]);
// A written vhost is not usable until the shared front-end accepts it.
pmssAddUserRunRequiredProvisionStep(
    'Restart nginx',
    sprintf('/scripts/util/createNginxConfig.php --user %s --restart', escapeshellarg($user['name'])),
    'nginx configuration validation or managed restart failed; account retained for repair',
    'nginx_restart_failed'
);
runProvisionStep('Refresh network rules', '/scripts/util/setupNetwork.php');
if (!empty($user['trafficLimit']) && $user['trafficLimit'] > 0) {
    $targetModes = pmssTrafficLimitCliTargetModes($user['name'], $homePath);
    $persistError = null;
    $persisted = pmssTrafficLimitCliPrepareTargetModes($targetModes)
        && pmssTrafficLimitPersistTargetModes($targetModes, (int) $user['trafficLimit'], $persistError);
    logProvisionMessage($persisted
        ? 'Traffic limit set: '.$user['trafficLimit']
        : 'Traffic limit persistence failed: '.($persistError ?: 'unable to prepare runtime targets'));
}

pmssAddUserPostProvision($user, $homePath);
pmssUserAppProfileApply($user, $homePath, null, 'late');
pmssAddUserVerifyArtifactsOrFail($user['name'], $homePath);

finalizeProvision('SUCCESS', 'completed', 0);
