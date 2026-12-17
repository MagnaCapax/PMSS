<?php
/** Recover packages and establish the phase-2 distribution context. @license GPL-3.0-only */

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
    if ($pmssRootCronRestored || pmssEnvFlagEnabled('PMSS_DRY_RUN')
        || !is_file('/scripts/util/setupRootCron.php')) return;
    runStep('Restoring root cron configuration (shutdown)', '/scripts/util/setupRootCron.php');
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
