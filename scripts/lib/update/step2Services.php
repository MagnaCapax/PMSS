<?php
/** Converge system services and permissions before configuring the web stack. @license GPL-3.0-only */

pmssRunProfiledCallableBatch([
    ['Ensuring cgroup configuration', 'pmssEnsureCgroupsConfigured', ['logmsg']],
    ['Ensuring systemd slices', 'pmssEnsureSystemdSlices', ['logmsg']],
    ['Hardening systemd D-Bus cross-user disclosure', 'pmssEnsureSystemdDbusDisclosureHardening', ['logmsg']],
]);
// ADR 0298: systemd writes only the memory limit on cgroup v1; put swap inside the same user.slice bound.
runStep('Bounding user.slice memory plus swap', '/scripts/cron/cgroupUserSliceMemswApply.php');
// ADR 0394: each account's own memory plus swap limit, on top of its RAM limit.
runStep('Bounding per-account memory plus swap', '/scripts/cron/cgroupAccountMemswApply.php');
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
