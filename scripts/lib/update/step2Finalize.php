<?php
/** Finish host convergence, restore cron and publish completion. @license GPL-3.0-only */

pmssLogJson(['event' => 'phase', 'name' => 'setupPermissions', 'status' => 'start']);
$setupPermissionsRc = runStep('Refreshing system permissions', '/scripts/util/setupPermissions.php');
pmssLogJson(['event' => 'phase', 'name' => 'setupPermissions', 'status' => 'end', 'rc' => $setupPermissionsRc]);
pmssUpdateStep2HandleSoftResult('Refreshing system permissions', $setupPermissionsRc, 'setupPermissions_exit');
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
pmssUpdateStep2HandleSoftResult('Checking top-level root ownership invariant', (int) ($topLevelOwnershipOk !== true), 'top_level_ownership_invariant');

// On tenant-empty fresh installs, capture one idle storage baseline before root
// cron resumes. Failures stay soft: the benchmark has its own --require-idle
// gate and must never block normal update convergence.
$storageBenchmarkRc = pmssRunProfiledCallable('Running post-install storage benchmark', 'pmssStorageBenchmarkPostInstallRun', [], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL);
pmssUpdateStep2HandleSoftResult('Running post-install storage benchmark', (int) $storageBenchmarkRc, 'storage_benchmark_exit');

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

// A package baseline that failed after recovery is not a completed update (#1428): no completion stamps for this run.
$pmssPackagesConverged = ($GLOBALS['PMSS_PACKAGES_CONVERGED'] ?? true) !== false;
// The same for a bus access rule that is not in effect (ADR 0423).
$pmssAccessRulesLoaded = ($GLOBALS['PMSS_ACCESS_RULES_LOADED'] ?? true) !== false;
if (!$pmssAccessRulesLoaded) {
    logmsg('[ERROR] A bus access rule is not in effect; update completion stamps are not written for this run');
}
if ($pmssPackagesConverged && $pmssAccessRulesLoaded) {
    // Record successful completion for MOTD/monitoring.
    pmssWriteManagedPathFile('/var/run/pmss/updated', date('Y-m-d H:i:s'), 'update completion marker', 'logmsg');
    // #1017: Persist the staged version that reached phase-2 completion.
    pmssWriteCompletedVersionMarker('/etc/seedbox/config/version', '/etc/seedbox/config/version.completed', 'logmsg');
    // ADR 0388: completed with a failing source left out of the install (ADR 0386): say so where the run ends.
    $pmssExcludedSource = (string) ($GLOBALS['PMSS_PACKAGES_EXCLUDED_SOURCE'] ?? '');
    if ($pmssExcludedSource !== '') {
        logmsg('[WARN] Completion recorded with the '.$pmssExcludedSource.' source left out of the package install; its packages keep their installed versions until a run can fetch them');
    }
} elseif (!$pmssPackagesConverged) {
    logmsg('[ERROR] The package step failed after recovery; update completion stamps are not written for this run');
}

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

if (!$pmssPackagesConverged) {
    // Every step above ran (fail soft); the run still ends as failed so no reader takes it for a converged update.
    pmssLogJson(['event' => 'phase', 'name' => 'update-step2', 'status' => 'error', 'reason' => 'package_phase_not_converged']);
    if ($pmssCorrelationId !== '') {
        logmsg('PMSS correlation ID: '.$pmssCorrelationId);
    }
    logmsg('[ERROR] update-step2.php finished with a failed package step: the package upgrades were not applied');
    exit(1);
}
if (!$pmssAccessRulesLoaded) {
    pmssLogJson(['event' => 'phase', 'name' => 'update-step2', 'status' => 'error', 'reason' => 'access_rule_not_in_effect']);
    if ($pmssCorrelationId !== '') {
        logmsg('PMSS correlation ID: '.$pmssCorrelationId);
    }
    logmsg('[ERROR] update-step2.php finished with a bus access rule not in effect');
    exit(1);
}
pmssLogJson(['event' => 'phase', 'name' => 'update-step2', 'status' => 'end']);
if ($pmssCorrelationId !== '') {
    logmsg('PMSS correlation ID: '.$pmssCorrelationId);
}
logmsg('update-step2.php completed');
logmsg('Completed at: '.date('Y-m-d H:i:s'));
