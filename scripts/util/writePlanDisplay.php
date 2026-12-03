#!/usr/bin/env php
<?php
/**
 * Record the backend's resource split, then publish the account-readable display copy.
 * Exit codes: 0 ok; 1 usage; 2 bad user; 4 bad value; 5 unsafe home; 6 not root; 7 write failed.
 * The display JSON is never an input for root jobs (ADR 0213).
 * @license GPL-3.0-only
 * @author PMSS Team
 */
require_once __DIR__.'/../lib/user/identity.php';
require_once __DIR__.'/../lib/lighttpd/userFileWrite.php';
require_once __DIR__.'/../lib/user/planDisplay.php';
require_once __DIR__.'/../lib/runtime/cli.php';
require_once __DIR__.'/../lib/user/userConfigStore.php';
require_once __DIR__.'/../lib/user/log.php';

/** Validate before any write, committing to the root store before the managed home copy. */
function pmssWritePlanDisplayCli(array $argv, ?UserConfigStore $store = null): int
{
    if (count($argv) < 3) {
        return pmssCliReturnWithStderr("Usage: writePlanDisplay.php <user> disk=PLAN,EXTRA,TOTAL ram=PLAN,EXTRA traffic=PLAN,EXTRA cpuw=PLAN,EXTRA iow=PLAN,EXTRA threads=PLAN,EXTRA bonus=PCT,CAP [price=CENTS,CUR]\n", 1);
    }
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        return pmssCliReturnWithStderr("Error: writePlanDisplay.php must run as root.\n", 6);
    }
    $user = pmssUsernameNormalizeIfValid((string) $argv[1]);
    if ($user === null) return pmssCliReturnWithStderr("Error: invalid username.\n", 2);
    $display = pmssPlanDisplayParse(array_slice($argv, 2));
    if ($display === null) return pmssCliReturnWithStderr("Error: invalid plan display values.\n", 4);

    // Match writeHomeMarker's home preflight; publication itself uses root staging.
    $home = '/home/'.$user;
    if (!is_dir($home) || is_link($home) || @realpath($home) !== $home) {
        return pmssCliReturnWithStderr("Error: home for '{$user}' is missing or unsafe.\n", 5);
    }
    if (!($store ?? new UserConfigStore())->setValue($user, 'planDisplay', $display)) {
        pmssUserLog($user, 'writePlanDisplay: store write failed; display copy not written');
        return pmssCliReturnWithStderr("Error: failed to record planDisplay in the user store.\n", 7);
    }
    if (!pmssWriteManagedFile($home.'/.planDisplay', json_encode($display), 'root', $user, 0640)) {
        return pmssCliReturnWithStderr("Error: failed to write plan display copy.\n", 7);
    }
    pmssUserLog($user, 'writePlanDisplay: resource split recorded (root:'.$user.' 0640)');
    return 0;
}

if (!defined('PMSS_TEST_MODE') || !PMSS_TEST_MODE) exit(pmssWritePlanDisplayCli($argv));
