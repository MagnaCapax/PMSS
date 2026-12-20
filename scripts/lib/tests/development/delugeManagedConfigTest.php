<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/delugeManagedConfig.php';

class DelugeManagedConfigTest extends TestCase
{
    /** Converged core settings shared by no-change and hostlist-sync cases. */
    private const CONVERGED_CORE_CONFIG = <<<'JSON'
{
    "file": 1,
    "format": 1
}{
    "download_location": "/home/fixtur01/data",
    "max_active_downloading": 5,
    "max_active_limit": 500,
    "max_connections_global": 300,
    "max_upload_slots_global": 15,
    "pre_allocate_storage": true
}
JSON;

    private function pmssDelugeHostlistFixture(string $token, string $host = '127.0.0.1'): string
    {
        return json_encode(['file' => 1, 'format' => 1], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
            .json_encode(
                [
                    'hosts' => [
                        ['ThisFieldNeedsDocumentation', $host, 58846, 'localclient', $token],
                    ],
                ],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
            );
    }

    public function testApplyManagedConfigRestoresFleetSafetyLimits(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-deluge-managed-');
        $configPath = $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/core.conf', <<<'JSON'
{
    "file": 1,
    "format": 1
}{
    "download_location": "/srv/downloads",
    "max_active_downloading": 33,
    "max_active_limit": 999,
    "max_connections_global": 999,
    "max_upload_slots_global": 60
}
JSON
        );
        chmod($configPath, 0640);

        $this->assertTrue(\pmssDelugeApplyManagedConfig('fixtur01'));

        $updated = (string) file_get_contents($configPath);
        $this->assertStringContainsAllStrings(['"download_location": "/srv/downloads"', '"max_active_downloading": 5', '"max_active_limit": 500', '"max_connections_global": 300', '"max_upload_slots_global": 15', '"pre_allocate_storage": true'], $updated);
        $this->assertSame(0640, fileperms($configPath) & 0777);
    }

    public function testApplyManagedConfigPreservesUserOwnedSettings(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-deluge-managed-preserve-');
        $configPath = $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/core.conf', <<<'JSON'
{
    "file": 1,
    "format": 1
}{
    "download_location": "/home/fixtur01/data",
    "enabled_plugins": [
        "Label"
    ],
    "max_active_downloading": 1,
    "max_connections_global": 1,
    "max_upload_speed": 250.0
}
JSON
        );

        $this->assertTrue(\pmssDelugeApplyManagedConfig('fixtur01'));

        $updated = (string) file_get_contents($configPath);
        $this->assertStringContainsAllStrings(['"download_location": "/home/fixtur01/data"', '"enabled_plugins": [', '"Label"', '"max_upload_speed": 250', '"max_active_limit": 500', '"max_upload_slots_global": 15'], $updated);
    }

    public function testApplyManagedConfigReturnsFalseWhenAlreadyConverged(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-deluge-managed-nochange-');
        $configPath = $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/core.conf', self::CONVERGED_CORE_CONFIG);
        $original = (string) file_get_contents($configPath);

        $this->assertFalse(\pmssDelugeApplyManagedConfig('fixtur01'));
        $this->assertSame($original, (string) file_get_contents($configPath));
    }

    public function testApplyManagedConfigRejectsSymlinkTarget(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-deluge-managed-symlink-');
        $configDir = $homeRoot.'/fixtur01/.config/deluge';
        @mkdir($configDir, 0755, true);
        @symlink($homeRoot.'/missing-target', $configDir.'/core.conf');

        $this->assertFalse(\pmssDelugeApplyManagedConfig('fixtur01'));
    }

    public function testApplyManagedConfigSynchronizesHostlistPasswordFromAuth(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-deluge-hostlist-sync-');
        $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/core.conf', self::CONVERGED_CORE_CONFIG);
        $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/auth', "localclient:new-secret:10\n");
        $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/hostlist.conf', $this->pmssDelugeHostlistFixture('old-secret'));

        $this->assertTrue(\pmssDelugeApplyManagedConfig('fixtur01'));

        $updated = (string) file_get_contents($homeRoot.'/fixtur01/.config/deluge/hostlist.conf');
        $this->assertStringContainsString('"new-secret"', $updated);
        $this->assertStringNotContainsString('"old-secret"', $updated);
    }

    public function testHostlistSyncPreservesMode(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-deluge-hostlist-mode-');
        $authPath = $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/auth', "localclient:fresh-token:10\n");
        $hostlistPath = $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/hostlist.conf', $this->pmssDelugeHostlistFixture('stale-token'));
        chmod($hostlistPath, 0640);

        $this->assertTrue(\pmssDelugeHostlistSyncLocalclientPassword('fixtur01', $hostlistPath, $authPath));
        $this->assertSame(0640, fileperms($hostlistPath) & 0777);
    }

    public function testHostlistSyncAcceptsLocalhostEntry(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-deluge-hostlist-localhost-');
        $authPath = $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/auth', "localclient:fresh-token:10\n");
        $hostlistPath = $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/hostlist.conf', $this->pmssDelugeHostlistFixture('stale-token', 'localhost'));

        $this->assertTrue(\pmssDelugeHostlistSyncLocalclientPassword('fixtur01', $hostlistPath, $authPath));
        $this->assertStringContainsString('"fresh-token"', (string) file_get_contents($hostlistPath));
    }

    public function testHostlistSyncReturnsFalseWhenAlreadyConverged(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-deluge-hostlist-nochange-');
        $authPath = $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/auth', "localclient:same-token:10\n");
        $hostlistPath = $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/hostlist.conf', $this->pmssDelugeHostlistFixture('same-token'));
        $original = (string) file_get_contents($hostlistPath);

        $this->assertFalse(\pmssDelugeHostlistSyncLocalclientPassword('fixtur01', $hostlistPath, $authPath));
        $this->assertSame($original, (string) file_get_contents($hostlistPath));
    }

    public function testHostlistSyncReturnsFalseWhenAuthHasNoLocalclient(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-deluge-hostlist-noauth-');
        $authPath = $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/auth', "other:token:5\n");
        $hostlistPath = $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/hostlist.conf', $this->pmssDelugeHostlistFixture('old-secret'));

        $this->assertFalse(\pmssDelugeHostlistSyncLocalclientPassword('fixtur01', $hostlistPath, $authPath));
        $this->assertStringContainsString('"old-secret"', (string) file_get_contents($hostlistPath));
    }

    public function testHostlistSyncRejectsSymlinkTarget(): void
    {
        $homeRoot = $this->pmssMakeTrackedHomeRoot('pmss-deluge-hostlist-link-');
        $configDir = $homeRoot.'/fixtur01/.config/deluge';
        @mkdir($configDir, 0755, true);
        $authPath = $this->pmssWriteRelativeFile($homeRoot, 'fixtur01/.config/deluge/auth', "localclient:new-secret:10\n");
        $targetPath = $configDir.'/hostlist-real.conf';
        $linkPath = $configDir.'/hostlist.conf';
        file_put_contents($targetPath, $this->pmssDelugeHostlistFixture('old-secret'));
        if (!function_exists('symlink') || @symlink($targetPath, $linkPath) === false) {
            throw new SkipTest('symlink not supported in this environment');
        }

        $this->assertFalse(\pmssDelugeHostlistSyncLocalclientPassword('fixtur01', $linkPath, $authPath));
        $this->assertStringContainsString('"old-secret"', (string) file_get_contents($targetPath));
    }

    /** Run the Deluge watchdog's per-account state check for fixtur01 with the daemon, the hostlist sync and the stops supplied and recorded. */
    private function delugeWatchdogCheck(bool $daemonRunning, bool $hostlistDrifted): array
    {
        $source = $this->pmssReadRepoFile('scripts/cron/checkDelugeInstances.php');
        $source = str_replace('__DIR__', var_export($this->pmssRepoPath('scripts/cron'), true), substr($source, strpos($source, '<?php') + 5));
        return $this->pmssRunInlinePhpJson('namespace DelugeWatchdogCheckFixture; $GLOBALS["events"] = array();'
            .'function pmssUserWatchdogApplyManagedConfigWhenStopped($user, $running, $function) { $GLOBALS["events"][] = array("apply", $running, $function); }'
            .'function pmssCronLockAcquire(...$args) { return true; }'
            .'function pmssDelugeCredentialReadyForStart($user) { return true; }'
            .'function pmssUserWatchdogProcessRunning($user, $name) { return '.var_export($daemonRunning, true).'; }'
            .'function pmssUserWatchdogRestartProcessesIf($user, $running, ...$rest) { return $running; }'
            .'function pmssDelugeHostlistSyncLocalclientPassword($user) { $GLOBALS["events"][] = array("hostlist"); return '.var_export($hostlistDrifted, true).'; }'
            .'function pmssUserLog($user, $message) { $GLOBALS["events"][] = array("log", $message); }'
            .'function pmssTorrentClientNativeStop($user, $client, $timeout, $options = array()) { $GLOBALS["events"][] = array("stop", $client, $timeout, $options); }'
            .'function pmssUserWatchdogRunService($label, $flag, $processes, $message, $specs, $check, $library) { $state = $check("fixtur01"); echo json_encode(array($state, $GLOBALS["events"])); }'
            .'eval('.var_export('namespace DelugeWatchdogCheckFixture;'.$source, true).');');
    }

    public function testWatchdogHealsHostlistWhileDaemonRunsWithoutTouchingCoreConfig(): void
    {
        // Deluge's own hostlist migration resets the localclient password while deluged stays up (#721): a running daemon gets the hostlist
        // synced and deluge-web killed, and the managed-config appliers are told the daemon runs (so core.conf, which the daemon owns, is never
        // written); a stopped daemon gets them applied.
        $stop = ['stop', 'deluge', 9, ['processName' => 'deluge-web']];
        $log = ['log', 'deluge-web restarted to apply hostlist localclient password'];
        $apply = static function (bool $running): array { return [['apply', $running, 'pmssDelugeApplyManagedConfig'], ['apply', $running, 'pmssDelugeApplyUploadThrottle'], ['apply', $running, 'pmssDelugeApplyDaemonKeys']]; };
        $this->assertSame([['deluged' => true], array_merge([['hostlist'], $log, $stop], $apply(true))], $this->delugeWatchdogCheck(true, true));
        $this->assertSame([['deluged' => true], array_merge([['hostlist']], $apply(true))], $this->delugeWatchdogCheck(true, false));
        $this->assertSame([['deluged' => false], $apply(false)], $this->delugeWatchdogCheck(false, true));
    }
}
