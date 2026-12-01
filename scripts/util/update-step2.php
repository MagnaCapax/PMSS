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

if (!defined('PMSS_UPDATE_LOCK_FILE')) {
    define('PMSS_UPDATE_LOCK_FILE', '/var/lib/pmss/update.lock');
}
if (!defined('PMSS_UPDATE_LOCK_ENV')) {
    define('PMSS_UPDATE_LOCK_ENV', 'PMSS_UPDATE_LOCK_HELD');
}
if (!defined('PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS')) {
    define('PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS', 30);
}
if (!defined('PMSS_UPDATE_LOCK_RETRY_SECONDS')) {
    define('PMSS_UPDATE_LOCK_RETRY_SECONDS', 2);
}

/**
 * Acquire the global phase-2 lock without allowing stale inherited FDs to hang.
 */
function pmssUpdateStep2AcquireUpdateLock(): void
{
    if (getenv(PMSS_UPDATE_LOCK_ENV) === '1') {
        return;
    }

    pmssLogJson(['event' => 'update_lock_wait', 'path' => PMSS_UPDATE_LOCK_FILE, 'max_wait_seconds' => PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS]);
    $deadline = microtime(true) + PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS;
    $attempt = 0;

    while (true) {
        $busy = false;
        $fh = pmssLockFileAcquire(PMSS_UPDATE_LOCK_FILE, true, 'c', true, true, $busy);
        if ($fh !== false) {
            $GLOBALS['PMSS_UPDATE_LOCK_HANDLE'] = $fh;
            putenv(PMSS_UPDATE_LOCK_ENV.'=1');
            pmssLockHandleExportChildCloseFds($fh);
            pmssLogJson(['event' => 'update_lock_acquired', 'path' => PMSS_UPDATE_LOCK_FILE]);
            return;
        }

        if (!$busy) {
            logmsg('Unable to open update lock file: '.PMSS_UPDATE_LOCK_FILE);
            exit(1);
        }

        $remaining = $deadline - microtime(true);
        if ($remaining <= 0.0) {
            logmsg('[WARN] update-step2 lock busy after '.PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS.'s; skipping standalone phase-2 run');
            pmssLogJson([
                'event' => 'update_lock_busy_skip',
                'path' => PMSS_UPDATE_LOCK_FILE,
                'wait_seconds' => PMSS_UPDATE_LOCK_MAX_WAIT_SECONDS,
            ]);
            exit(0);
        }

        $attempt++;
        $sleepSeconds = min(PMSS_UPDATE_LOCK_RETRY_SECONDS, max(1, (int) ceil($remaining)));
        pmssLogJson([
            'event' => 'update_lock_busy',
            'path' => PMSS_UPDATE_LOCK_FILE,
            'attempt' => $attempt,
            'retry_seconds' => $sleepSeconds,
        ]);
        sleep($sleepSeconds);
    }
}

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
pmssRunProfiledCallable('Running update-step2 preflight checks', static function (): void { if (!pmssUpdateStep2PreflightChecks('logmsg')) { exit(1); } });

foreach (array('DEBIAN_FRONTEND=noninteractive', 'APT_LISTCHANGES_FRONTEND=none', 'UCF_FORCE_CONFOLD=1', 'UCF_FORCE_CONFNEW=0', 'UCF_FORCE_CONFDEF=1', 'NEEDRESTART_MODE=a') as $envDefault) { putenv($envDefault); }

$GLOBALS['PMSS_PACKAGES_READY'] = false;
// PMSS_PACKAGE_PHASE exposes coarse progress while packages converge.
putenv('PMSS_PACKAGE_PHASE=initializing');

// Capture daemon package versions before recovery so any package work in this
// phase can trigger a rootless-Docker restart before user maintenance starts.
$pmssDockerPackageVersionsBefore = pmssDockerPackageVersions();

pmssRunProfiledCallable('Completing pending dpkg configurations', 'pmssCompletePendingDpkg');
pmssRunProfiledCallable('Checking /home inode density', 'pmssHomeInodeDensityCheck', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);

// Ensure the root cron template is restored even if the updater exits early.
// update.php disables `/etc/cron.d/pmss` only at the immediate phase-2 handoff;
// if phase 2 crashes, cron must come back before the process exits.
$pmssRootCronRestored = false;
register_shutdown_function(function () use (&$pmssRootCronRestored): void {
    if ($pmssRootCronRestored) {
        return;
    }
    if (pmssEnvFlagEnabled('PMSS_DRY_RUN')) {
        return;
    }
    $helper = '/scripts/util/setupRootCron.php';
    if (!is_file($helper)) {
        return;
    }
    runStep('Restoring root cron configuration (shutdown)', $helper);
});

// Preflight: ensure root can keep forking during long updates even if legacy TasksMax caps are present.
// Safe before the package phase; avoids "Cannot fork" cascades inside user-0.slice.
runStep('Ensuring root user slice TasksMax is unlimited (preflight)', "systemctl set-property --runtime 'user-0.slice' MemoryHigh=infinity MemoryMax=infinity TasksMax=infinity");

$distribution = pmssUpdateStep2DistroContextBuild(pmssRunProfiledCallable('Detecting distribution metadata', 'pmssDetectDistro'));

if ((int) $distribution['version'] > 0 && (int) $distribution['version'] < 10) {
    logmsg(sprintf('Detected unsupported Debian release %s; aborting', $distribution['version']));
    pmssLogJson(['event' => 'update-step2', 'status' => 'error', 'reason' => 'unsupported_debian', 'version' => $distribution['version']]);
    exit(1);
}

putenv('PMSS_DISTRO_NAME='.$distribution['name']);
putenv('PMSS_DISTRO_VERSION='.(string) (int) $distribution['version']);
putenv('PMSS_DISTRO_CODENAME='.$distribution['codename']);

logmsg('Update-step2 log: '.(defined('PMSS_LOG_FILE') ? PMSS_LOG_FILE : '/var/log/pmss/update.log'));
$jsonPath = pmssJsonLogPath();
$pmssCorrelationId = pmssCorrelationId();
if ($jsonPath !== '') {
    logmsg('JSON events: '.$jsonPath);
}
if ($pmssCorrelationId !== '') {
    logmsg('PMSS correlation ID: '.$pmssCorrelationId);
}
logmsg('update-step2.php starting');
pmssLogJson(['event' => 'phase', 'name' => 'update-step2', 'status' => 'start']);

pmssRunProfiledCallable('Preparing noninteractive apt defaults', 'pmssConfigureAptNonInteractive', ['logmsg']);
pmssRunProfiledStep('Cleaning mediaarea bootstrap package state', static function (): void {
    if (!pmssDpkgStatusIndicatesPresent(pmssRepoMediaareaDpkgStatus())) {
        return;
    }

    runStep(
        'Removing legacy MediaArea bootstrap package (repo-mediaarea)',
        dpkgCmd('--remove --force-remove-reinstreq repo-mediaarea').' || true'
    );

    $setSelection = "printf '%s\\t%s\\n' 'repo-mediaarea' 'deinstall' | ".dpkgCmd('--set-selections');
    runStep('Marking repo-mediaarea for deinstallation', $setSelection);
});
pmssRunProfiledCallable('Pruning legacy MediaArea repository entries', 'pmssPruneLegacyMediaArea');

// Remove the legacy bespoke libssl3/openssh APT pin (commit fee5cc71, reverted in
// 2ac6386d). The openssh trio is now held in the dpkg selection baseline, which is
// the canonical control point; the standalone preferences file is superseded cruft.
// Idempotent (rm -f no-ops when absent); self-heals hosts that ran update.php during
// the fee5cc71 window. Refs #436/#585.
runStep('Removing legacy bespoke libssl3/openssh APT pin (superseded by dpkg selection hold)',
    'rm -f /etc/apt/preferences.d/pmss-libssl3-openssh.pref');

// --- PACKAGE PHASE: DO NOT REORDER ---------------------------------------------------------
// Early dpkg recovery lets wedged hosts converge before PHP or apt-adjacent
// probes run. The invariant order is fix-broken -> repository refresh -> dpkg
// baseline -> recovery/autoremove; package state stays owned by dpkg selections.
// -------------------------------------------------------------------------------------------

pmssUpdateStep2PackagePhase($distribution, $pmssDockerPackageVersionsBefore);

// Decide before the quota-mount step: its remount turns journaled quota back on
// without recounting usage (ADR 0140).
$pmssQuotaRecalculationNeeded = pmssQuotaHomeRecalculationNeeded(null, 'logmsg');
pmssRunProfiledCallableBatch([
    ['Migrating legacy localnet config path', 'pmssMigrateLegacyLocalnet'],
    ['Applying runtime service templates', 'pmssApplyRuntimeTemplates', [], PMSS_UPDATE_STEP_CLASS_MUST_SUCCEED],
    ['Applying journald runtime limits', 'pmssApplyJournaldLimits', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL],
    ['Applying rsyslog kernel input rate limit', 'pmssApplyRsyslogKernelInputRateLimit', ['logmsg']],
    ['Applying remote logging configuration', 'pmssApplyRemoteLogging', ['logmsg']],
    ['Applying hostname configuration', 'pmssApplyHostnameConfig', ['logmsg']],
    ['Configuring quota mounts', 'pmssConfigureQuotaMount', ['logmsg']],
]);
if ($pmssQuotaRecalculationNeeded) {
    runStep('Recalculating quota integrity', 'php /scripts/util/quotaFix.php');
} else {
    logmsg('[SKIP] Recalculating quota integrity: the last recalculation completed and quota is on for every type /home declares (ADR 0140)');
}
pmssRunProfiledCallableBatch([
    ['Installing pinned kernel', 'pmssEnsurePinnedKernel', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL],
    ['Applying boot defaults', 'pmssEnsureBootDefaults', ['logmsg']],
    ['Applying legacy sysctl baseline', 'pmssEnsureLegacySysctlBaseline', ['logmsg']],
    ['Applying kernel module hardening', 'pmssApplyKernelHardening', ['logmsg']],
    ['Stripping ssh-keysign SUID', 'pmssEnsureSshKeysignSuidStrip', ['logmsg']],
    ['Applying boot-time tuning', 'pmssEnsureBootTuning', ['logmsg']],
    ['Configuring root shell defaults', 'pmssConfigureRootShellDefaults', ['logmsg']],
]);
// Read-only: warns about a grub-pc upgrade the running boot predates; never writes the MBR (ADR 0340, GH #691).
pmssRunProfiledCallable('Checking GRUB boot safety', 'pmssBootGrubStaleCoreImgCheck', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
runStep('Restricting world access to /home', 'chmod o-rw /home');

pmssRunProfiledCallableBatch([
    ['Ensuring cgroup configuration', 'pmssEnsureCgroupsConfigured', ['logmsg']],
    ['Ensuring systemd slices', 'pmssEnsureSystemdSlices', ['logmsg']],
    ['Hardening systemd D-Bus cross-user disclosure', 'pmssEnsureSystemdDbusDisclosureHardening', ['logmsg']],
]);
// ADR 0298: systemd writes only the memory limit on cgroup v1; put swap inside the same user.slice bound.
runStep('Bounding user.slice memory plus swap', '/scripts/cron/cgroupUserSliceMemswApply.php');
pmssRunProfiledCallable('Ensuring Intel render-node access', 'pmssEnsureIntelRenderNodeAccess', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
pmssRunProfiledCallable('Ensuring Intel render-group membership', 'pmssEnsureIntelRenderGroupMembers', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
pmssRunProfiledCallable('Ensuring Intel render-node denies', 'pmssEnsureIntelRenderNodeDenies', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
pmssRunProfiledCallable('Keeping i915 display power states off', 'pmssEnsureI915DisplayPowerStatesOff', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
pmssRunProfiledCallable('Pinning Realtek NIC ASPM off', 'pmssEnsureRealtekNicAspmOff', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
// Directories get traversal; files are only ever tightened here, never widened. A blanket
// file chmod 0755 made root-only files (per-user records, private keys) world-readable
// until setupPermissions re-restricted them later in this same pass.
runStep('Resetting /etc/seedbox directory permissions', 'find /etc/seedbox -type d -not -perm 0755 -exec chmod 0755 {} +');
runStep('Removing group/world write under /etc/seedbox', 'find /etc/seedbox -type f -perm /022 -exec chmod go-w {} +');
runStep('Resetting /scripts permissions', 'find /scripts -not -type l -not -perm 0750 -exec chmod 0750 {} +');
pmssRunProfiledCallable('Ensuring locale baseline', 'pmssEnsureLocaleBaseline');

// Web stack hardening and per-user HTTP refresh.
pmssRunProfiledCallable('Configuring web stack', 'pmssConfigureWebStack', [], PMSS_UPDATE_STEP_CLASS_MUST_SUCCEED);

// Configure OpenVPN via dedicated utility for better logging/observability.
runStep('Configuring OpenVPN', 'php /scripts/util/configureOpenvpn.php');
runStep('Configuring WireGuard', 'php /scripts/util/wireguardConfigure.php');
runStep('Configuring netconsole', 'php /scripts/util/netconsoleConfigure.php');

// Load application installers automatically (sorted for deterministic order),
// but skip helper-only modules and account-scoped app maintenance that no
// longer belongs in the system-wide updater.
$apps = glob('/scripts/lib/update/apps/*.php') ?: [];
sort($apps);
foreach ($apps as $app) {
    $appBase = basename($app);
    if (in_array($appBase, [
        'arr.php',
        'openvpn.php',
        'pythonVenv.php',
        'remoteBinary.php',
        'servarr.php',
    ], true)) {
        continue;
    }
    pmssRunProfiledStep('Loading app installer '.basename($app), static function () use ($app): void {
        include_once $app;
    });
}

require_once __DIR__.'/../lib/update/apps/arr.php';
pmssRunProfiledCallable('Converging shared ARR install ownership', 'pmssArrConvergeSharedInstallOwnership', [], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);

// Reapply system service disablement after app installers in case any package
// postinst scripts (re)started daemons mid-update.
pmssRunProfiledCallable('Applying system service disable/mask policy (post-app)', 'pmssStopDisableMaskSeedboxSystemServices');

// Root must never run an ARR application; when it happens by accident the app writes
// unauthenticated wildcard-bound defaults. Converge root-side ARR configs to
// authenticated loopback defaults so the accident is not rewarded.
pmssRunProfiledCallable('Blocking root execution of ARR applications', 'pmssEnsureArrRootExecutionBlocked', ['logmsg']);

$letsEncryptEmail = pmssSetupLetsEncryptEmailResolve(pmssHostnameRead());
if ($letsEncryptEmail === null) {
    logmsg('[SKIP] no valid Let\'s Encrypt email configured in /etc/seedbox/config/letsencrypt-email');
} else {
    runStep('Updating Let\'s Encrypt configuration', pmssBuildCommand('/scripts/util/setupLetsEncrypt.php', [$letsEncryptEmail]));
}
// Drop obsolete global autodl configuration
if (file_exists('/etc/autodl.cfg')) { unlink('/etc/autodl.cfg'); }

// These features follow the installed release; remove only the obsolete file or link (ADR 0272).
runStep('Removing retired host marker files',
    'for path in /etc/seedbox/config/qbittorrentLoopbackOwnerGuard.enabled /etc/seedbox/config/socket-table-privacy.enabled /etc/seedbox/config/qbittorrentWebuiEnforce.enabled /etc/seedbox/config/agentWebLogin.enabled /etc/seedbox/config/ext4-group-prealloc.enabled; do if [ -L "$path" ] || [ -f "$path" ]; then rm -f -- "$path"; fi; done');

// Legacy daemons that should never run globally.
foreach (['btsync', 'rslsync', 'pyload', 'sabnzbdplus'] as $legacySvc) {
    if (file_exists('/etc/init.d/'.$legacySvc)) {
        runStep("Stopping legacy service {$legacySvc}", "/etc/init.d/{$legacySvc} stop");
    }
    pmssSystemdUnitActionIfPresent($legacySvc, "Disabling {$legacySvc} systemd unit", 'disable');
}
pmssRunProfiledStep('Adjusting lighttpd security settings', static function (): void {
    $configDir  = '/etc/lighttpd';
    $configFile = $configDir.'/lighttpd.conf';
    $htpasswd   = $configDir.'/.htpasswd';

    if (!is_dir($configDir)) {
        logmsg('[SKIP] /etc/lighttpd missing; skipping lighttpd hardening');
        return;
    }

    runStep('Restricting /etc/lighttpd directory permissions', 'chmod 750 /etc/lighttpd');

    if (is_file($configFile)) {
        runStep('Adjusting /etc/lighttpd/lighttpd.conf permissions', 'chmod 750 '.$configFile);
        runStep('Setting ownership on /etc/lighttpd/lighttpd.conf', 'chown root:root '.$configFile);
    } else {
        logmsg('[SKIP] lighttpd.conf missing; skipping lighttpd permission adjustments');
    }

    if (is_file($htpasswd)) {
        runStep('Setting ownership on /etc/lighttpd/.htpasswd', 'chown root:root '.$htpasswd);
        runStep('Adjusting /etc/lighttpd/.htpasswd permissions', 'chmod 640 '.$htpasswd);
    } else {
        logmsg('[SKIP] lighttpd .htpasswd missing; per-user instances manage authentication');
    }
});

// Per-user updates ensure ruTorrent stays consistent. The SHA tracks the
// skeleton ruTorrent index version so user instances can be upgraded when the
// template changes.
$rutorrentIndexSha = sha1((string) @file_get_contents('/etc/skel/www/rutorrent/index.html'));
$userMaintenanceSummary = pmssRunProfiledCallable('Updating all user environments', 'pmssUpdateAllUsers', [$rutorrentIndexSha]);
// User maintenance can reload systemd or set slice properties, overwriting direct BFQ weights.
runStep('Restoring direct BFQ weights after user maintenance', '/scripts/cron/cgroupBfqWeightApply.php');
// A changed per-host file quota ratio (ADR 0342) reaches existing accounts only here; unchanged is a no-op.
pmssRunProfiledCallable('Re-applying the file quota ratio to existing accounts', 'pmssQuotaFilesReapplyRun', [], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
pmssUpdateStep2HandleUserMaintenanceSummary($userMaintenanceSummary);
// Root cron stays disabled through phase 2; retry account services now rather
// than leaving a transient per-user start failure until cron resumes.
runStep('Recovering lighttpd instances after user maintenance', '/scripts/cron/checkLighttpdInstances.php');
runStep('Recovering qBittorrent instances after user maintenance', '/scripts/cron/checkQbittorrentInstances.php');
// Ensure the standard download speed test file exists
$testfilePath = '/var/www/testfile';
if (!file_exists($testfilePath) || filesize($testfilePath) !== 104857600) {
    runStep('Generating /var/www/testfile sample', 'dd if=/dev/urandom of='.$testfilePath.' bs=1M count=100 status=none');
}
runStep('Restricting atop binary permissions', 'chmod 750 /usr/bin/atop');

pmssRunProfiledStep('Running post-update web refresh', static function (): void {
    $refreshRc = runStep('Post-update nginx configuration refresh', '/scripts/util/createNginxConfig.php --reload');
    if ($refreshRc === 0) {
        $GLOBALS['PMSS_UPDATE_STEP2_WEB_REFRESH_PENDING'] = false;
    }
});

pmssRunProfiledCallableBatch([
    ['Configuring /tmp disk-backed baseline', 'pmssConfigureTempDiskBackedMount', ['logmsg', $distribution['version']]],
    ['Configuring /tmp tmpfs mount policy', 'pmssConfigureTempTmpfsMount', ['logmsg']],
    ['Configuring /tmp noexec hardening', 'pmssConfigureTempMountNoexec', ['logmsg']],
]);

pmssLogJson(['event' => 'phase', 'name' => 'setupPermissions', 'status' => 'start']);
$setupPermissionsRc = runStep('Refreshing system permissions', '/scripts/util/setupPermissions.php');
pmssLogJson(['event' => 'phase', 'name' => 'setupPermissions', 'status' => 'end', 'rc' => $setupPermissionsRc]);
if ($setupPermissionsRc !== 0) {
    pmssUpdateStep2HandleClassifiedFailure(
        'Refreshing system permissions',
        PMSS_UPDATE_STEP_CLASS_SOFT_FAIL,
        $setupPermissionsRc,
        'setupPermissions_exit'
    );
}
pmssLogJson(['event' => 'phase', 'name' => 'transition', 'status' => 'leaving setupPermissions', 'rc' => $setupPermissionsRc]);
runStep('Refreshing FTP configuration', '/scripts/util/ftpConfig.php');

pmssRunProfiledCallable('Installing logrotate policies', 'pmssLogrotatePoliciesInstall', [], PMSS_UPDATE_STEP_CLASS_MUST_SUCCEED);

pmssRunProfiledCallable('Ensuring network template baseline', 'pmssEnsureNetworkTemplate', ['logmsg']);
runStep('Reapplying network configuration', '/scripts/util/setupNetwork.php');
pmssRunProfiledCallable('Hardening access to session and network binaries', 'pmssSessionHistoryPermissionsHarden', [], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
pmssRunProfiledCallable('Hardening access to the atop archive directory', 'pmssProcessArchiveDirHarden', [], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
// Socket-table privacy (ADR 0068): /proc/net tables root-only + no TCP metrics persistence.
pmssRunProfiledCallable('Applying socket-table privacy', 'pmssSocketTablePrivacyApply', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
// Stage 2: the sock_diag BPF-LSM filter. First ensure an autoattach-capable bpftool (Debian 12
// main ships 7.1.0 which cannot attach LSM programs — install 7.5 from bookworm-backports); then
// run the loader. The loader FAILS OPEN (exit 0) on any host lacking bpftool, kernel BTF, or a
// bpf LSM, so it can never block the update. See docs/adr/0068.
pmssRunProfiledCallable('Ensuring bpftool for socket-table privacy', 'pmssSocketTablePrivacyEnsureBpftool', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
runStep('Loading socket-table privacy filter', 'sh /scripts/lib/update/systemPrep/bpf/socket-privacy-load.sh');

// Cleanup legacy runtime metadata that should never have shipped with snapshots.
if (is_dir('/etc/seedbox/config/app-versions')) { runStep('Removing legacy app version records', 'rm -rf '.escapeshellarg('/etc/seedbox/config/app-versions')); }

$topLevelOwnershipOk = pmssRunProfiledCallable('Checking top-level root ownership invariant', 'pmssEnsureTopLevelRootOwnership', ['logmsg']);
if ($topLevelOwnershipOk !== true) {
    pmssUpdateStep2HandleClassifiedFailure(
        'Checking top-level root ownership invariant',
        PMSS_UPDATE_STEP_CLASS_SOFT_FAIL,
        1,
        'top_level_ownership_invariant'
    );
}

// On tenant-empty fresh installs, capture one idle storage baseline before root
// cron resumes. Failures stay soft: the benchmark has its own --require-idle
// gate and must never block normal update convergence.
$storageBenchmarkRc = pmssRunProfiledCallable('Running post-install storage benchmark', 'pmssStorageBenchmarkPostInstallRun', [], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
if ((int) $storageBenchmarkRc !== 0) {
    pmssUpdateStep2HandleClassifiedFailure(
        'Running post-install storage benchmark',
        PMSS_UPDATE_STEP_CLASS_SOFT_FAIL,
        (int) $storageBenchmarkRc,
        'storage_benchmark_exit'
    );
}

// Restore root cron at the very end. update.php only disables it for the
// phase-2 handoff window; we want it back for normal operations.
pmssRunProfiledCallable('Ensuring cron service is active before root cron restore', 'pmssEnsureCronServiceActive', ['update-step2 root cron restore']);
pmssRunProfiledCallable('Ensuring weekly TRIM timer', 'pmssEnsureFstrimTimer');
// Later service setup can reload systemd again; leave direct weights restored before cron resumes.
runStep('Restoring direct BFQ weights before root cron restore', '/scripts/cron/cgroupBfqWeightApply.php');
runStep('Refreshing root cron configuration', '/scripts/util/setupRootCron.php');
$pmssRootCronRestored = true;
// Cron setup can reload systemd too, overwriting the direct weights restored above.
runStep('Restoring direct BFQ weights after root cron restore', '/scripts/cron/cgroupBfqWeightApply.php');

// Record successful completion for MOTD/monitoring.
pmssWriteManagedPathFile('/var/run/pmss/updated', date('Y-m-d H:i:s'), 'update completion marker', 'logmsg');
// #1017: Persist the staged version that reached phase-2 completion.
pmssWriteCompletedVersionMarker('/etc/seedbox/config/version', '/etc/seedbox/config/version.completed', 'logmsg');

// Account tasks that kept the realtime I/O class from the retired root.cron line go back to best-effort: one bounded pass per host, after root cron is restored and the completion markers are written (ADR 0352).
pmssRunProfiledCallable('Returning account tasks to best-effort I/O', 'pmssIoPriorityAccountDemoteUpdateStep', [], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);

// Surface log locations for operators to review after updates.
try {
    $plainLog   = defined('PMSS_LOG_FILE') ? PMSS_LOG_FILE : '/var/log/pmss-update.log';
    $jsonLog    = getenv('PMSS_JSON_LOG') ?: '';
    $profileOut = getenv('PMSS_PROFILE_OUTPUT') ?: ($jsonLog !== '' ? $jsonLog.'.profile.json' : '');

    logmsg('Update logs saved to:');
    logmsg('  - Text:   '.$plainLog);
    if ($jsonLog !== '') { logmsg('  - JSON:   '.$jsonLog); }
    if ($profileOut !== '') { logmsg('  - Profile: '.$profileOut); }
} catch (\Throwable $e) {
    // Fail-soft: logging paths are best-effort only.
}

// Refresh MOTD at the very end so service status reflects final state.
// Consolidated on the Motd class generator for determinism.
pmssRunProfiledCallable('Refreshing MOTD', ['Motd', 'motdGenerate']);

// Mark the end of phase 2 and emit the final summary after all work completed.
$GLOBALS['PMSS_UPDATE_STEP2_COMPLETED'] = true;
pmssProfileSummary();

pmssLogJson(['event' => 'phase', 'name' => 'update-step2', 'status' => 'end']);
if ($pmssCorrelationId !== '') {
    logmsg('PMSS correlation ID: '.$pmssCorrelationId);
}
logmsg('update-step2.php completed');
logmsg('Completed at: '.date('Y-m-d H:i:s'));
