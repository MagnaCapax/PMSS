<?php
/** Converge host policy before web and application setup. @license GPL-3.0-only */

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
    ['Pruning superseded kernel images', 'pmssKernelRetentionApply', ['logmsg'], PMSS_UPDATE_STEP_CLASS_SOFT_FAIL],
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
