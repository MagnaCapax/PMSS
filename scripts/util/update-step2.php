#!/usr/bin/env php
<?php
/**
 * PMSS Update Script (dynamic portion)
 *
 * Handles the heavy lifting of system updates once the static updater
 * (/scripts/update.php) refreshes itself. Tasks include repository setup,
 * service configuration, user environment maintenance and security tweaks.
 *
 * Package recovery invariant: after lock and fatal preflight checks, finish any
 * interrupted dpkg configuration before warning-only probes or modules execute.
 * Repository templating, dpkg baseline replay, and package installs follow that
 * early recovery pass.
 *
 * This file is refreshed from GitHub by /scripts/update.php prior to each run.
 * Keep local changes minimal or contribute them upstream.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

// Cap PHP memory use so we fail fast with a PHP fatal instead of a host-wide OOM kill.
@ini_set('memory_limit', '4096M');

// Bootstrap the shared legacy logger defaults before loading update helpers so
// include-time logs and standalone update-step2 runs share the same sink.
require_once __DIR__.'/../lib/log.php';
$GLOBALS['PMSS_LOGMSG_DEFAULTS'] = array_replace([
    'script' => __FILE__, 'dir' => '/var/log', 'fallback_dir' => '/tmp', 'base_name' => 'pmss-update', 'write_to_stderr' => true,
], isset($GLOBALS['PMSS_LOGMSG_DEFAULTS']) && is_array($GLOBALS['PMSS_LOGMSG_DEFAULTS']) ? $GLOBALS['PMSS_LOGMSG_DEFAULTS'] : []);

// Module load order mirrors the runtime sequence. Keep shared runtime helpers
// first, followed by environment detection, repository setup, system prep, web
// stack, service bundles, user refresh, networking, and finally bootstrap
// helpers. When adding a new orchestrator, pick the insertion point carefully
// and document its failure behaviour so future maintainers know whether errors
// should halt the run or log-and-continue.
require_once __DIR__.'/../lib/update.php';
require_once __DIR__.'/../lib/user/restartSpace.php';
require_once __DIR__.'/../lib/user/watchdog.php';
pmssRequireRelativeFiles(__DIR__.'/../lib', [
    'update/runtime/profile.php', 'update/runtime/commands.php', 'update/runtime/stepPolicy.php',
    'update/runtime/processes.php', 'update/environment.php', 'update/filesystem.php',
    'update/opensslSsh2Compat.php', 'update/packagePhase.php', 'update/distro.php', 'update/kernelHardening.php',
    'update/arrRootExecutionBlock.php', 'update/repositories.php', 'update/storageBenchmark.php',
    'update/systemPrep.php', 'update/services/systemd.php', 'update/services/logging.php',
    'update/services/logrotate.php', 'update/services/mountHardening.php', 'update/userMaintenance.php',
    'update/networking.php', 'update/sessionHistoryPermissions.php', 'update/services/bootstrap.php', 'motd/Generator.php', 'certbotSetup.php',
    'user/quotaFilesReapply.php', 'update/ioPriorityAccountDemote.php',
]);

requireRoot();

require __DIR__.'/../lib/update/step2Lock.php';

/**
 * Switch legacy lighttpd instances to nginx and refresh configs.
 */
function pmssConfigureWebStack(): void
{
    $GLOBALS['PMSS_UPDATE_STEP2_WEB_REFRESH_PENDING'] = true;

    // Retain the low-space stop guard. Lingering-process cleanup below is scoped
    // to system accounts; tenant daemons belong to per-user maintenance.
    $lowSpaceUsers = [];
    foreach (users::listHomeUsers() as $user) {
        $home = '/home/'.$user;
        if ((pmssUserWatchdogProcessRunning($user, 'lighttpd') || pmssUserWatchdogProcessRunning($user, 'php-cgi'))
            && !pmssAccountRestartSpaceAllows($user, $home, 'update web-stack stop', 'logmsg')) {
            $lowSpaceUsers[] = $user;
        }
    }
    if ($lowSpaceUsers === []) {
        runStep('Stopping lighttpd (systemd)', '/etc/init.d/lighttpd stop');
        foreach (['root', 'www-data'] as $serviceUser) {
            $serviceAccount = posix_getpwnam($serviceUser);
            if ($serviceAccount === false) {
                logmsg('[SKIP] Web-stack process cleanup (system account '.$serviceUser.' missing)');
                continue;
            }
            foreach (['lighttpd', 'php-cgi'] as $processName) {
                killProcess($processName, 'Terminating lingering system '.$processName.' processes ('.$serviceUser.')', null, 10, (int) $serviceAccount['uid']);
            }
        }
    }
    pmssSystemdUnitActionIfPresent('lighttpd', 'Disabling lighttpd systemd service', 'disable');
    pmssSystemdUnitActionIfPresent('nginx', 'Enabling nginx systemd service', 'enable');

    // Regenerate all per-user nginx configs from the freshly staged template
    // before the longer app/user phases. The final refresh activates them.
    $nginxConfigRc = runStep('Regenerating nginx configs from staged templates', '/scripts/util/createNginxConfig.php');
    if ($nginxConfigRc !== 0) {
        throw new RuntimeException('nginx_config_regeneration_failed');
    }

    // Per-user lighttpd configuration, htpasswd sync, and instance checks
    // are handled inside the consolidated per-user maintenance loop.
    runStep('Setting /home directory permissions', 'chmod 751 /home');
    // Quota state files reject chmod; prune them so the find commands stay noise-free.
    $prune = '\( -name "aquota.*" -o -name "lost+found" \)';
    foreach ([
        ['Hardening /home tenant directories', 'd', '0700', '700'],
        ['Hardening /home tenant files', 'f', '0600', '600'],
    ] as $hardeningStep) {
        runStep(
            $hardeningStep[0],
            sprintf('find /home -mindepth 1 -maxdepth 1 %s -prune -o -type %s -not -perm %s -exec chmod %s {} +', $prune, $hardeningStep[1], $hardeningStep[2], $hardeningStep[3])
        );
    }
}
require_once __DIR__.'/../lib/update/runtime/shutdown.php';
pmssUpdateStep2RegisterShutdownGuard();
pmssRunProfiledCallable('Acquiring update-step2 lock', static function (): void {
    pmssUpdateStep2AcquireUpdateLock();
    register_shutdown_function(static function (): void {
        if (!isset($GLOBALS['PMSS_UPDATE_LOCK_HANDLE'])) {
            return;
        }
        pmssLockHandleRelease($GLOBALS['PMSS_UPDATE_LOCK_HANDLE']);
        unset($GLOBALS['PMSS_UPDATE_LOCK_HANDLE']);
        putenv(PMSS_UPDATE_LOCK_ENV);
        putenv(PMSS_UPDATE_LOCK_FDS_ENV);
        pmssLogJson(['event' => 'update_lock_released', 'path' => PMSS_UPDATE_LOCK_FILE]);
    });
});
require __DIR__.'/../lib/update/step2Preflight.php';
require __DIR__.'/../lib/update/step2System.php';
runStep('Restricting world access to /home', 'chmod o-rw /home');
require __DIR__.'/../lib/update/step2Services.php';
require __DIR__.'/../lib/update/step2Apps.php';
require __DIR__.'/../lib/update/step2Users.php';
require __DIR__.'/../lib/update/step2Finalize.php';
