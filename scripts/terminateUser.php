#!/usr/bin/env php
<?php
/**
 * Terminate tenant helper.
 *
 * - Prompts for confirmation, kills user processes, and frees reserved
 *   rTorrent port assignments.
 * - Removes the home directory, screen sockets, nginx snippets, and releases
 *   lighttpd port reservations.
 *
 * Behaviour has been stable in production for years; changes here focus on
 * hardening input validation and observability without altering the high-level
 * flow. Coordinate behavioural changes with the platform team.
 *
 * @author  Aleksi Ursin <123067457+MagnaCapax@users.noreply.github.com>
 * @copyright 2010-2025 Magna Capax Finland Oy
 *
 * @license GPL-3.0-only
 */
require_once __DIR__.'/lib/userLifecycle.php';
require_once __DIR__.'/lib/toggleAppCatalog.php';
pmssRequireRelativeFiles(__DIR__, ['lib/users.php', 'lib/homeMount.php', 'lib/user/terminationCleanup.php']);
require_once __DIR__.'/lib/runtime/stdoutHeartbeat.php';
require_once __DIR__.'/lib/user/pikkumiesPreinstallState.php';
require_once __DIR__.'/lib/user/billingIds.php';
require_once __DIR__.'/lib/user/userCgroupSliceCleanup.php';
require_once __DIR__.'/lib/nginxUserHosts.php';
require_once __DIR__.'/lib/update/systemPrep/renderNodeAccess.php';

pmssStdoutHeartbeatStartForStdout();

// Guard: PMSS requires /home to be a separately mounted filesystem. Terminating
// a user when /home is unavailable could lead to incomplete cleanup or acting on
// stale state. Abort early with a clear message.
pmssRequireHomeMounted('terminateUser.php');

$continue = '-';
$dryRun   = false;
$usage    = "Usage: terminateUser.php [--dry-run] [--confirm] USERNAME\n";

// Basic CLI parsing to support --confirm and --dry-run while keeping legacy
// usage intact.
$args = $argv;
array_shift($args); // drop script name
$username = '';
foreach ($args as $arg) {
    if ($arg === '--confirm') {
        $continue = 'Y';
        continue;
    }
    if ($arg === '--dry-run') {
        $dryRun = true;
        continue;
    }
    if ($username === '') {
        $username = $arg;
    }
}

if ($username === '') {
    die($usage . "\n");
}

$username = pmssRequireCliUsername(
    $username,
    'terminate',
    "Refusing to terminate invalid username: %s\n"
);

// A missing passwd entry permits only a proven, explicitly requested purge resume.
$resume = false;
$accountInfo = pmssUserAccountLookup($username);
$uid = $accountInfo === null ? null : (int) $accountInfo['uid'];
if ($accountInfo === null) {
    $resumePaths = array('home' => '/home/'.$username, 'user_backup' => '/home/backup-'.$username,
        'user_backup_superseded' => '/home/backup-'.$username.'.superseded');
    $resumeRefuse = static function (string $reason) use ($username, $resumePaths, $dryRun): void {
        $message = "Refusing to resume {$username}: {$reason}";
        if (strpos($reason, 'uid_reassigned:') === 0) {
            foreach ($resumePaths as $path) {
                $info = @lstat($path);
                if ($info === false) continue;
                if (($info['mode'] & 0170000) !== 0040000 || realpath($path) !== $path
                    || $info['dev'] !== stat('/home')['dev'] || $info['uid'] < 1000) {
                    $message .= "; seal refused for changed path {$path}";
                    continue;
                }
                $live = posix_getpwuid($info['uid']);
                if (!is_array($live) || ($live['name'] ?? '') !== substr($reason, 15)) {
                    $message .= "; seal refused for changed UID {$info['uid']}";
                    continue;
                }
                $arg = escapeshellarg($path);
                $pin = escapeshellarg($info['dev'].':'.$info['ino']);
                $message .= "; privacy finding: UID {$info['uid']} now belongs to ".substr($reason, 15);
                // Pin the proof's inode, open physically, and seal only the opened directory.
                $command = 'timeout --kill-after=5s 45s sh -c '.escapeshellarg(
                    '[ -d '.$arg.' ] && [ ! -L '.$arg.' ] && pin=$(stat -Lc %d:%i -- '.$arg.')'
                    .' && [ "$pin" = '.$pin.' ] && ( cd -P -- '.$arg.' && [ "$(pwd -P)" = '.$arg.' ]'
                    .' && [ "$(stat -Lc %d:%i -- .)" = "$pin" ] && chown root:root -- . && chmod 0700 -- . )');
                $sealRc = pmssUserLifecycleStep('terminate', $username, 'seal_reassigned_uid_leftover', $command, $dryRun);
                if ($sealRc !== 0) $message .= "; seal failed for {$path} (rc {$sealRc})";
            }
        }
        pmssUserLifecycleContextLogStatusMessage('terminate', 'resume_refused', $username, 'ERR', $message, array('reason' => $reason));
        exit(pmssCliReturnWithStderr($message."\n"));
    };
    $proof = pmssTerminateUserResumeUid($username, $resumePaths);
    $running = $proof['reason'] === 'nothing_to_resume' ? false : pmssTerminateUserResumeRunning($username);
    $reason = $running === true ? 'terminate_running' : ($running === null ? 'lookup_failed' : $proof['reason']);
    if ($reason !== '' && $reason !== 'nothing_to_resume') $resumeRefuse($reason);
    $resume = $proof['uid'] !== null;
    $uid = $proof['uid'];
}

// Cross-check against the managed user list to avoid acting on unexpected
// system accounts. This mirrors scripts/listUsers.php behaviour without
// spawning a separate process.
$knownUsers = $resume ? array() : pmssManagedHomeUsersList();
if (!$resume && !in_array($username, $knownUsers, true)) {
    pmssUserLifecycleContextLogStatusMessage('terminate', 'validate', $username, 'ERR', 'Username not present in managed user list');
    die("\t**** USER NOT FOUND IN MANAGED LIST ****\n\n");
}

if (!$resume && !is_dir("/home/{$username}")) {
    pmssUserLifecycleContextLogStatusMessage('terminate', 'validate', $username, 'ERR', 'Home directory missing');
    die("\t**** USER HOME NOT FOUND ****\n\n");
}

// Ensure a passwd entry exists before continuing so we do not silently act on
// stray directories or stale state.
if (!$resume && $accountInfo === null) {
    pmssUserLifecycleContextLogStatusMessage('terminate', 'validate', $username, 'ERR', 'Username not present in /etc/passwd');
    die("Refusing to terminate {$username}: no passwd entry found\n");
}
// Every kill and userdel below resolves the name through passwd like any other. A uid-0 alias or a system
// uid would make killall -9 -u signal every process of that uid, so refuse it before the first change
// (ADR 0358). The resume path has no passwd entry to resolve; its uid is proven from the leftover paths.
pmssUserLifecycleRequireSignalSafe('terminate', $username, $resume);
$billingServiceId = pmssUserBillingIdentityRead($username, 'billingServiceId');

// Invariant: refuse to operate when the resolved home directory is not exactly
// the expected /home/<username>. Prefix checks are too loose for destructive
// cleanup because /home/user2 also starts with /home/user.
$expectedHome = "/home/{$username}";
$realHome = realpath($expectedHome);
if ((!$resume || file_exists($expectedHome)) && ($realHome === false || $realHome !== $expectedHome)) {
    pmssUserLifecycleContextLogStatusMessage(
        'terminate',
        'invariant_home_prefix',
        $username,
        'ERR',
        'Refusing to operate on unexpected home path',
        array(
            'expected_home' => $expectedHome,
            'real_home' => $realHome,
        )
    );
    die("Refusing to operate on '{$realHome}' for user {$username}\n");
}
$toggleApps = pmssToggleAppCatalogRead();

$overallStart = microtime(true);
pmssUserLifecycleContextLog('terminate', 'start', $username, array(
    'dry_run' => $dryRun,
    'resume' => $resume,
    'uid' => $uid,
));

echo "\n\t *** TERMINATE USER:  {$username} *** \n";

while (!in_array($continue, array('Y', 'N'))) {
    echo "Do you want to continue (Y/N)? ";
    $input = fgets(STDIN);
    if ($input === false) {
        pmssUserLifecycleContextLogStatusMessage('terminate', 'confirm', $username, 'ERR', 'Unable to read confirmation input (EOF). Re-run with --confirm for non-interactive use.');
        exit(pmssCliReturnWithStderr("Error: confirmation input unavailable (EOF). Re-run with --confirm.\n"));
    }
    $continue = strtoupper(trim($input));
}
if ($continue == 'N') {
    pmssUserLifecycleContextLogStatusMessage('terminate', 'abort', $username, 'SKIP', 'Operator declined confirmation');
    die("\n");
}

echo "Terminating user {$username}\n";
// Recheck after a potentially long confirmation prompt, before the sole UID kill.
if ($resume) {
    $proof = pmssTerminateUserResumeUid($username, $resumePaths);
    $running = pmssTerminateUserResumeRunning($username);
    if ($proof['uid'] !== $uid || $running !== false) {
        $reason = $running === true ? 'terminate_running' : ($running === null ? 'lookup_failed' : $proof['reason']);
        if ($reason === '') $reason = 'owner_mismatch';
        $resumeRefuse($reason);
    }
    $killRc = pmssUserLifecycleStep('terminate', $username, 'kill_processes_resume', 'timeout --kill-after=5s 45s pkill -9 -U '.(int) $uid, $dryRun);
    // pkill exit 1 means there were no processes; other errors must remain visible.
    if ($killRc !== 0 && $killRc !== 1) exit(1);
}
$killUserCommand = 'killall -9 -u '.escapeshellarg($username);
$userdelCommand = 'userdel '.escapeshellarg($username);
$groupdelCommand = 'groupdel '.escapeshellarg($username);
if (!$resume) {
    $expireRc = pmssUserLifecycleStep('terminate', $username, 'expire_account_before_kill',
        'usermod --expiredate 1 '.escapeshellarg($username), $dryRun);
    if ($expireRc !== 0 && !$dryRun) exit(1);
    pmssUserLifecycleStep('terminate', $username, 'kill_processes_initial', $killUserCommand, $dryRun);

    echo "\nRunning processes by user:\n";
    pmssUserLifecycleStep('terminate', $username,
        'list_processes',
        'ps aux | grep -F '.escapeshellarg($username),
        $dryRun
    ); // Informal purposes, if tasks running, ie. ftp ;)

    sleep(3);   // Allow time for rTorrent to die

    pmssUserLifecycleStep('terminate', $username, 'kill_processes_retry', $killUserCommand, $dryRun);  // Sometimes things just don't dieee!

    // Clean up reserved rTorrent ports before removing the home directory.
    pmssTerminateUserReleaseRtorrentPortReservations($username, "/home/{$username}/.rtorrent.rc", $dryRun);

    // Reset per-user slice properties so no stale limits linger (safe if slice missing)
    if (pmssUserAccountLookup($username) !== null) {
        // Use systemd revert to drop any drop-ins for user slice if present
        pmssUserLifecycleStep('terminate', $username,
            'revert_slice',
            'systemctl revert '.escapeshellarg('user-'.$uid.'.slice').' 2>/dev/null || true',
            $dryRun
        );
        // Disable linger while the account still resolves.
        pmssUserLifecycleStep('terminate', $username,
            'disable_linger',
            'if [ -e '.escapeshellarg('/var/lib/systemd/linger/'.$username).' ]; then timeout --kill-after=5s 45s loginctl disable-linger '.escapeshellarg($username).'; fi',
            $dryRun
        );
    }

    echo "\nDeleting user, user data and HTTP password:\n";
    // Clear any per-user crontab before removing the account to avoid leaving stale
    // cron entries behind (Debian keeps them under /var/spool/cron/crontabs/).
    // Account-owned sockets must be removed before userdel, without opening logind.
    pmssUserLifecycleRunSteps('terminate', $username, pmssTerminateUserInitialRemovalSteps($username, $uid), $dryRun);
} else {
    echo "\nDeleting user, user data and HTTP password:\n";
}
//passthru("htpasswd -D /etc/lighttpd/.htpasswd {$username}");
pmssTerminateUserRemoveNginxRouteFiles($username, $dryRun);
pmssUserLifecycleRefreshNginxConfig(
    'terminate',
    $username,
    $dryRun,
    'regen_nginx_user_configs',
    '/scripts/util/createNginxConfig.php',
    array(
        'systemctlStep' => 'restart_nginx',
        'initStep' => 'restart_nginx_init',
    )
);   // Reconfig nginx
pmssUserLifecycleRunSteps('terminate', $username, array(
    array('userdel_groupdel_retry', $userdelCommand),
    array('groupdel_retry', $groupdelCommand),
    array('remove_nginx_user', 'rm -rf -- '.escapeshellarg("/etc/nginx/users/{$username}")),
    array('release_lighttpd_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' lighttpd'),
    array('release_rclone_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' rclone'),
    array('release_qbittorrent_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' qbittorrent'),
    array('release_deluge_web_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' deluge-web'),
    array('release_media_sabnzbd_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-sabnzbd'),
    array('release_media_radarr_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-radarr'),
    array('release_media_prowlarr_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-prowlarr'),
    array('release_media_sonarr_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-sonarr'),
    array('release_media_autobrr_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-autobrr'),
    array('release_media_jellyfin_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-jellyfin'),
    array('release_media_openclaw_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-openclaw'),
    array('release_media_hermes_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-hermes'),
    array('release_media_pikkumies_hermes_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-pikkumies-hermes'),
    array('release_media_qbittorrent_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-qbittorrent'),
    array('release_media_qbittorrent_peer_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-qbittorrent-peer'),
    array('release_media_transmission_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-transmission'),
    array('release_media_transmission_peer_port', '/scripts/util/portManager.php release '.escapeshellarg($username).' media-stack-transmission-peer'),
), $dryRun);
foreach ($toggleApps as $toggleApp => $row) {
    foreach (array_merge(array($toggleApp), $row['extraPortServices']) as $service) {
        pmssUserLifecycleStep('terminate', $username, 'release_'.$service.'_port',
            '/scripts/util/portManager.php release '.escapeshellarg($username).' '.escapeshellarg($service), $dryRun);
    }
}
pmssTerminateUserUnlinkPath($username, 'remove_nginx_user_file', "/etc/nginx/users/{$username}", $dryRun);
// Toggle-app crash history lives outside the home; a later account with the same name must not inherit it.
foreach ($toggleApps as $toggleApp => $row) {
    pmssTerminateUserUnlinkPath($username, 'remove_toggle_app_state', "/var/lib/pmss/toggle-apps/{$username}-{$toggleApp}.json", $dryRun);
}

// Home and both recreate backups are purged the same way; immutable flags are
// cleared by verified inode on the residue only.
//
// The purge runs LAST because it is the only unbounded step here. Every step above is
// cheap and bounded, and on an account large enough for the purge to exceed the caller's
// timeout, anything sequenced after it never runs at all -- which stranded a live nginx
// route and 12 port reservations. Ports are the durable loss: they leave the pool until
// something reconciles them. Ordering the bounded work first means a timeout costs only
// the purge, which is resumable, instead of the whole cleanup tail.
//
// This stays SYNCHRONOUS and un-renamed, which is the property #729 protects (revert of
// the async rename-aside reclaim, 4d3548d2): backgrounding the purge would let this script
// return before deletion finishes. addUser.php refuses an orphaned home; keeping
// termination blocking also gives callers its final result. Running the purge later in the SAME
// blocking run reintroduces none of that -- see the forbidden list in
// TerminateUserContractTest, which is what actually holds #729.
//
// Route-retire -> nginx reload -> port release must also stay in that order: portManager
// shuffles the free list, so releasing a port before its route is gone lets a new account
// draw a port a stale route still proxies to.
$purgePaths = array(
    'home' => "/home/{$username}",
    'user_backup' => "/home/backup-{$username}",
    'user_backup_superseded' => "/home/backup-{$username}.superseded",
);
$purgeResults = array();
foreach ($purgePaths as $label => $path) {
    $purgeResults = array_merge($purgeResults, pmssUserLifecycleRunSteps(
        'terminate', $username, pmssTerminateUserPurgeDirectorySteps($label, $path), $dryRun
    ));
}

$db = new users();
if (pmssUserAccountLookup($username) !== null) {
    // #TODO explore force-removal path when passwd entry lingers to keep DB in sync automatically.
    fwrite(STDERR, "Warning: {$username} still present in /etc/passwd; skipping DB removal.\n");
} elseif ($dryRun) {
    pmssUserLifecycleContextLog('terminate', 'remove_user_db', $username, array(
        'status'  => 'SKIP',
        'dry_run' => true,
    ));
} else {
    $db->removeUser($username);
    pmssEnsureIntelRenderNodeDenies('logMessage');
    pmssUserLifecycleContextLog('terminate', 'remove_user_db', $username, array(
        'status'  => 'OK',
        'dry_run' => $dryRun,
    ));
}

// If attemps 1 and 2 failed ...
// If attempts 1 and 2 failed, keep the final cleanup order explicit.
pmssUserLifecycleRunSteps('terminate', $username, pmssTerminateUserFinalRemovalSteps($username, $uid, $killUserCommand), $dryRun);

// Drop-ins belong to the departed UID, including set-property's control files.
$sliceCleanupOk = pmssUserCgroupSliceDropinsCleanup(
    $uid, pmssUserAccountLookup($username) !== null, $dryRun,
    static function (string $message) use ($username): void {
        pmssUserLifecycleContextLogStatusMessage('terminate', 'remove_slice_dropins', $username, 'INFO', $message);
    },
    static function () use ($username): int {
        return pmssUserLifecycleStep('terminate', $username, 'reload_slice_cleanup', 'systemctl daemon-reload', false);
    }
);

// This root-owned marker must not be inherited by a later account with the same name.
pmssTerminateUserClearPreinstallState($username, $dryRun, pmssUserAccountLookup($username) !== null);
// The budget file, enforcement marker and held-cap record would otherwise hold a later account with this name (#1307).
pmssTerminateUserClearIopsBudgetState($username, $dryRun);
// Keep the usage history, but out of the name-keyed path a later account with this name would read as its own.
pmssTerminateUserArchiveUsageHistory($username, $dryRun);

// Retire both possible certbot names after the account is gone. The root-owned
// billing ID was captured before the user record was removed.
$certHost = strtolower(trim((string) @shell_exec('/bin/hostname -f')));
$certNames = $billingServiceId === null ? [] : [pmssNginxUserMcxHostname($billingServiceId)];
if ($certHost !== '') $certNames[] = $username.'.'.$certHost;
if (pmssUserAccountLookup($username) === null) {
    foreach ($certNames as $certName) {
        $certCommand = pmssTerminateUserCertLineageDeleteCommand($certName);
        if ($certCommand !== null && is_dir('/etc/letsencrypt/live/'.$certName)) {
            pmssUserLifecycleStep('terminate', $username, 'delete_public_cert_lineage', $certCommand, $dryRun);
        }
    }
}

// We don't need setup network here because ... well that chain is not going to get any additional data anymore

// Docker maintenance may have re-enabled linger before userdel. Both normal
// termination and a proven resume retire that exact flag before verification.
pmssTerminateUserClearLinger($username, $dryRun);

$overallDuration = microtime(true) - $overallStart;
$completion = pmssTerminateUserCompletion($username, $purgePaths, $purgeResults, $dryRun);
if (!$dryRun && !$sliceCleanupOk && $completion['rc'] === 0) {
    $completion = array('line' => '## Incomplete: remove_slice_dropins', 'rc' => 1, 'status' => 'INCOMPLETE');
}
pmssUserLifecycleContextLog('terminate', 'end', $username, array(
    'status'           => $completion['status'],
    'dry_run'          => $dryRun,
    'overall_duration' => round($overallDuration, 4),
));

pmssStdoutHeartbeatStop();
echo "\n".$completion['line']."\n";
exit($completion['rc']);
