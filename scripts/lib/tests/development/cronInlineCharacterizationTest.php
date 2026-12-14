<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class CronInlineCharacterizationTest extends TestCase
{
    public function testLighttpdBusyLockDistinguishesAccountCheckFromMinuteRun(): void
    {
        $lockDir = $this->pmssMakeTempDir('pmss-lighttpd-busy-lock-', 0700);
        $lock = fopen($lockDir.'/pmss-checkLighttpdInstances.lock', 'c');
        $this->assertTrue(is_resource($lock));
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            foreach ([['account', 75], [null, 0]] as [$user, $expectedRc]) {
                $result = $this->pmssRunRepoPhpScriptCommand(
                    'scripts/cron/checkLighttpdInstances.php',
                    $user === null ? [] : [$user],
                    ['PMSS_RUNTIME_LOCK_DIR' => $lockDir]
                );
                $this->assertSame($expectedRc, $result['rc'], $result['output']);
                $this->assertSame(1, substr_count($result['output'], 'checkLighttpdInstances already running; skipping'));
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function testWebPublicCertFlagsUseAccountBoundary(): void
    {
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/cron/webPublicCertsProcess.php', [
            "require_once __DIR__.'/../lib/user/webCertFlags.php';",
            'pmssWebCertFlagWrite($user, $home, \'.request-web-certs.failed\'',
            'pmssWebCertFlagsClear($user, $home)',
        ], ['@unlink($flag)' => 'root must not unlink account flags',
            'pmssReplaceAccountFileWithLegacyFallback' => 'root must not replace account flags']);
    }

    public function testWebPublicCertActivatesCurrentVhostBeforeCertbot(): void
    {
        $source = $this->pmssReadRepoFile('scripts/cron/webPublicCertsProcess.php');
        $this->assertOrderedStrings([
            '$names = pmssWebPublicCertNames(',
            "exec('/scripts/util/createNginxConfig.php --user '.escapeshellarg(\$user).' 2>&1', \$configOut, \$configRc);",
            "exec('systemctl reload nginx 2>&1 || /etc/init.d/nginx reload 2>&1', \$reloadOut, \$reloadRc);",
            "\$cmd = 'certbot '.pmssCommandArgvShellQuote(\$args)",
        ], $source, 'ACME must use the activated current vhost: ');
        $this->assertStringContainsAllStrings(['if ($configRc !== 0)', 'if ($reloadRc !== 0)'], $source);
    }

    public function testBootTuningUsesSharedManagedPathWrites(): void
    {
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/update/systemPrep/bootTuning.php', [
            "[\$cfgDir.'/template.pmss-boot-tuning.sh', \$scriptTarget, 0755, 'Boot tuning script']",
            "[\$cfgDir.'/template.systemd.pmss-boot-tuning.service', \$serviceTarget ?? '/etc/systemd/system/pmss-boot-tuning.service', 0644, 'Boot tuning service']",
            'pmssInstallManagedPathFile($target, $content, $label, $log, [\'mode\' => $mode])',
        ], ['$write'.'Target = static function' => 'pmssEnsureBootTuning() should keep its two file writes inline rather than via a local wrapper']);
    }

    public function testServiceWatchdogsUseSharedHelpersAndKeepCommands(): void
    {
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/cron/checkQbittorrentInstances.php',
            ['$pmssCheckQbittorrentLock = pmssCronLockAcquire(\'checkQbittorrentInstances\', \'pmssCronLockSkipLog\', \'pmssUserWatchdogLockAcquire\')', 'pmssUserWatchdogRunService(', 'pmssQbittorrentWatchdogRunning(', 'torrentClientsResolve.php qbittorrent --launch --held', "'qbittorrent-nox stopped: suspended or moved'", "'qbittorrent-nox start requested'", 'pmssBuildUserServiceShellCommand($thisUser,'],
            ['su '.'{$thisUser}' => 'qBittorrent watchdog must quote su shell boundaries through the shared helper']);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/cron/checkRcloneInstances.php',
            ['$pmssCheckRcloneLock = pmssCronLockAcquire(\'checkRcloneInstances\', \'pmssCronLockSkipLog\', \'pmssUserWatchdogLockAcquire\')', 'pmssUserWatchdogRunService(', '--rc-web-gui --rc-addr 127.0.0.1:{$port}', "'rclone stopped: suspended or moved'", "'rclone start requested'", 'pmssBuildUserServiceShellCommand($thisUser,'],
            ['su '.'{$thisUser}' => 'rclone watchdog must quote su shell boundaries through the shared helper']);
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/cron/checkDelugeInstances.php',
            ['$pmssCheckDelugeLock = pmssCronLockAcquire(\'checkDelugeInstances\', \'pmssCronLockSkipLog\', \'pmssUserWatchdogLockAcquire\')', 'pmssUserWatchdogRunService(', 'pmssUserWatchdogApplyManagedConfigWhenStopped(', 'pmssUserWatchdogRestartProcessesIf(', "'pmssDelugeApplyManagedConfig'", "'deluge stopped: suspended or moved'", "'deluge restarted to apply upload throttle'", "'deluged start requested'", "'deluge-web start requested'", 'pmssBuildUserServiceShellCommand($thisUser,'],
            ['su '.'{$thisUser}' => 'deluge watchdog must quote su shell boundaries through the shared helper']);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/runtime/commandShell.php',
            ['function pmssBuildUserShellCommand(', 'escapeshellarg($username)', 'escapeshellarg($command)']);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/user/serviceLaunch.php',
            ['function pmssBuildUserServiceShellCommand(', "'--scope'", "'--slice='.\$slice", "pmssBuildCommand('systemd-run'", "pmssBuildCommand('systemctl', ['start', \$slice])"]);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/user/watchdog.php', [
            "pmssRequireRelativeFiles(__DIR__, ['log.php', 'selection.php', 'serviceLaunch.php']);",
            "pmssRequireRelativeFiles(__DIR__, ['watchdogProcess.php', 'watchdogPolicy.php']);",
            'function pmssUserWatchdogServiceSpec(',
            'function pmssUserWatchdogEnsureServices(',
            'function pmssUserWatchdogRunService(',
        ]);
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/user/watchdogProcess.php', [
            'function pmssUserWatchdogLockAcquire(',
            'function pmssUserWatchdogRestartProcessesIf(',
            'function pmssUserWatchdogApplyManagedConfigWhenStopped(',
        ]);
    }

    public function testLighttpdWatchdogUsesSharedHelpersAndKeepsRestartFlow(): void
    {
        $source = $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/cron/checkLighttpdInstances.php', [
            "require_once __DIR__.'/../lib/runtime.php';",
            "pmssCronLockAcquire('checkLighttpdInstances', \$onBusy, 'pmssUserWatchdogLockAcquire')",
            "require_once __DIR__.'/../lib/lighttpd/watchdogSocketProbe.php';",
            "pmssUserLighttpdEnabled(\$thisUser)",
            "pmssLighttpdWatchdogDeleteErrorPage(\$thisUser, \$watchdogWebRoot)",
            'pmssLighttpdWatchdogDetectReason(',
            'pmssLighttpdWatchdogUnhealthyReport($thisUser, $portDir, $lighttpdRunningBeforeRestart, $watchdogReason, $watchdogWebRoot)',
            'pmssLighttpdWatchdogSocketRestartRequired($thisUser, $homeDir, $socketPaths, $phpCgiRunning)',
            'pmssLighttpdWatchdogRestartVerify($homeDir, $socketPaths)',
            '$restartVerification[\'status\'] !== \'healthy\'',
            'pmssUserWatchdogHandleSuspended(',
            "'lighttpd stopped: suspended or moved'",
            'pmssUserWatchdogProcessRunning($thisUser, \'php-cgi\')',
            'pmssUserWatchdogRestartProcessesIf(',
            'pmssUserWatchdogTerminateProcesses($thisUser, [\'lighttpd\', \'php-cgi\'], 15);',
            'pmssUserWatchdogTerminateProcesses($thisUser, [\'lighttpd\', \'php-cgi\'], 9);',
            "pmssUserWatchdogServiceSpec('lighttpd'",
            'lighttpd disabled by config; terminating web stack',
            'Killing (if any) lighttpd for user: {$thisUser}',
            "'lighttpd restart requested'",
            "'lighttpd start requested'",
        ]);
        $this->assertOrderedStrings([
            "pmssCronLockAcquire('checkLighttpdInstances', \$onBusy, 'pmssUserWatchdogLockAcquire')",
            "pmssUserWatchdogServiceSpec('lighttpd'",
        ], $source, 'lighttpd shared lock-fd close contract: ');
        // Socket decision wiring moved intact behind the cron-facing helper.
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/lighttpd/watchdogSocketHealth.php', [
            'pmssLighttpdWatchdogSocketProbeWithRetry($socketPath);',
            "pmssLighttpdWatchdogListeningSocketSnapshot(\$homeDir)['paths']",
            'pmssLighttpdWatchdogSocketFailureIsStaleIndex(',
        ]);
        // The diagnosis page and log line moved intact behind the unhealthy-report helper (#1106).
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/lighttpd/watchdogPortHolder.php', [
            "'pmssLighttpdWatchdogWriteErrorPage'",
            "'lighttpd watchdog: '.(\$detail ?? \$reason)",
            "'pmssUserLog'",
        ]);
    }

    public function testMediaStackWatchdogKeepsRootGuardAndUserLoopSingleInstance(): void
    {
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/cron/mediaStackInstancesCheck.php', [
            'pmssRootGuardAuditAndKill(',
            "\$pmssMediaStackInstancesLock = pmssCronLockAcquire('mediaStackInstancesCheck'",
            'return $rootGuardFindings > 0 ? 1 : 0;',
            "foreach (\$result['users'] as \$username) {",
        ], 'media-stack watchdog guard contract: ');
    }

    public function testWireguardSyncconfRejectsPartialTempfileWrites(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('scripts/lib/wireguard/watchdogCommands.php', [
            '$config = (string) $strip[\'stdout\'];',
            '$written = @file_put_contents($tmp, $config);',
            '$secured = @chmod($tmp, 0600);',
            '$written === false || $written !== strlen($config) || !$secured',
            "pmssWireguardCommandCapture('wg', ['syncconf', 'wg0', \$tmp])",
        ]);
    }

}
