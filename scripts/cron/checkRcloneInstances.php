#!/usr/bin/env php
<?php
/**
 * Cron task: check Rclone Instances.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
require_once __DIR__.'/../lib/user/watchdog.php';
// The skeleton's launcher definition is shared with the panel toggle; root takes only the function from it.
define('PMSS_RCLONE_LIBRARY_ONLY', true);
require_once __DIR__.'/../../etc/skel/www/rclone.php';

$pmssCheckRcloneLock = pmssCronLockAcquire('checkRcloneInstances', 'pmssCronLockSkipLog', 'pmssUserWatchdogLockAcquire');

pmssUserWatchdogRunService('Rclone', 'rcloneEnable', ['rclone'], 'rclone stopped: suspended or moved', [
    pmssUserWatchdogServiceSpec('rclone', static function (string $thisUser): string {
        // The command is built on every pass, and the probe below costs a login shell: build it only for a start.
        if (pmssUserWatchdogProcessRunning($thisUser, 'rclone')) return '';
        $port = pmssReadRegularFileNetworkPort("/home/{$thisUser}/.rclonePort");
        // The version probe runs as the account, never as root.
        $address = pmssRcloneAddress("/home/{$thisUser}", $port, static function (string $command) use ($thisUser): string {
            $probe = pmssCommandCapture(pmssBuildUserShellCommand($thisUser, $command), 8);
            return $probe['rc'] === 0 ? $probe['stdout'] : '';
        });
        if ($address === null) {
            pmssUserLog($thisUser, 'rclone start skipped due to invalid port');
            return '';
        }

        return pmssBuildUserServiceShellCommand($thisUser, $address['prepare']."cd ~; nohup rclone rcd --rc-web-gui --rc-addr {$address['address']} --rc-htpasswd /home/$(whoami)/.lighttpd/.htpasswd --rc-baseurl user-$(whoami)/rclone/ --log-file /home/$(whoami)/.rcloneLog --log-level INFO >> /dev/null 2>&1 &");
    }, 'rclone start requested'),
]);
