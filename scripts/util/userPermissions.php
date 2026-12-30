#!/usr/bin/env php
<?php
/**
 * Utility script: user Permissions.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
# Set user folder permissions

require_once __DIR__.'/../lib/userLifecycle.php';
require_once __DIR__.'/../lib/shell.php';
require_once __DIR__.'/../lib/user/permissionsCommands.php';
require_once __DIR__.'/../lib/user/permissions.php';
require_once __DIR__.'/../lib/user/permissionsMounts.php';
// Fail soft: a partial deploy without the scan library must not break the permission repair.
if (is_file(__DIR__.'/../lib/user/homeOwnerScan.php')) {
    require_once __DIR__.'/../lib/user/homeOwnerScan.php';
}

$usage = 'Usage: ./userPermissions.php USERNAME';
if (empty($argv[1]) ) die('need user name. ' . $usage . "\n");

['username' => $thisUser, 'homeDir' => $homeDir] = userFilesystem::requireCliUserHome((string) $argv[1], 'permissions', "Invalid username\n", "User does not exist\n");

$userIds = function_exists('pmssUserAccountLookup') ? pmssUserAccountLookup($thisUser) : null;
if (!is_array($userIds)) die("No such user\n");

// An account's own FUSE mount makes a root find fail or hang at the mount point (#1268): run the pass where
// the mounts below the home are detached. Before the lock, which the detached pass takes for itself.
$detachedRc = pmssUserPermissionsDetachedRun($thisUser, $homeDir, __DIR__.'/userPermissions.php');
if ($detachedRc !== null) {
    exit($detachedRc);
}

// One pass per account at a time: rc.local's background sweep, update, transfer, recreate
// and provisioning all run this script, and a concurrent pass re-sets the traffic files'
// immutable flag between this pass's clear and chown (EPERM). Close-on-exec keeps the
// descriptor out of the commands below; the handle is held until exit.
$permissionsLock = pmssLockFileAcquire(pmssRuntimeLockPath('pmss-userPermissions-'.$thisUser.'.lock'), false, 'ce');
if ($permissionsLock === false) {
    exit(pmssCliReturnWithStderr("Unable to lock permissions for {$thisUser}\n"));
}

// The owner repair below re-owns every foreign-owned entry in the home and so erases it as evidence. Record
// what it is about to re-own first (ADR 0359); best effort, bounded, and never a reason to skip the repair.
if (function_exists('pmssHomeOwnerScanBeforeRepair')) {
    pmssHomeOwnerScanBeforeRepair($thisUser);
}
pmssUserPermissionsConverge($thisUser, $homeDir, $userIds);
exit(pmssUserPermissionsResult());
