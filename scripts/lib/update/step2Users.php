<?php
/** Refresh accounts and web configuration before final host convergence. @license GPL-3.0-only */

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
