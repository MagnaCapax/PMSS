<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

/**
 * Run scripts/util/userConfig.php unchanged for an account called fixtur01 with every host operation recorded, never executed.
 * The account is new: no rclone port, no qBittorrent config; its rTorrent lock names a process the account owns.
 */
trait UserConfigFlowTrait
{
    /**
     * Scenario: live (pids of a running qBittorrent), user (fields added to the prepared account), present (files that exist).
     *
     * @return array<int, array> the recorded events in order
     */
    protected function pmssRunUserConfigFlow(array $scenario = []): array
    {
        $source = EntrypointFixtureTestCase::pmssEntrypointSource($this->pmssReadRepoFile('scripts/util/userConfig.php'), '/^\h*require_once [^\n]+;\n/m');
        $script = 'namespace UserConfigFlowFixture; $GLOBALS["scenario"] = '.var_export($scenario + ['live' => [], 'user' => [],
            'present' => ['/home/fixtur01/session/rtorrent.lock', '/bin/bash']], true).';'.<<<'PHP'
$GLOBALS['events'] = [];
register_shutdown_function(static function () { echo "\n@@EVENTS@@".json_encode($GLOBALS['events'])."\n"; });
function ev(string $kind, ...$data): void { $GLOBALS['events'][] = array_merge([$kind], $data); }
class Store { public function persist($name, $payload) { ev('persist', $payload); return true; } }
class rtorrentConfig {
    public function __construct($resources) {}
    public function createConfig($options) { ev('rtorrent-config'); return ['configFile' => '/fixture/rtorrent.rc', 'config' => ['scgiPort' => 5001]]; }
    public function writeConfig($user, $file) { ev('rtorrent-write'); }
}
function pmssUserConfigPrepare($argv) {
    ev('prepare');
    return ['user' => $GLOBALS['scenario']['user'] + ['name' => 'fixtur01', 'memory' => 1024, 'quota' => 100, 'id' => 1500],
        'expectedHome' => '/home/fixtur01', 'configMode' => 'full', 'store' => new Store(), 'payload' => []];
}
function pmssUserConfigLimitsApply($user, $home) { ev('limits', $user['bonusQuotaGiB'] ?? null); }
function pmssReadOptionalSerializedArrayFile($path, $label) { return []; }
function pmssReadTorrentThrottle($user) { return 256; }
function pmssRtorrentPortReservationReusable($payload) { return []; }
function pmssReadRequiredRegularFile($path, $label) { return 'config ##username ##port ##uploadThrottleLine'; }
function updateRutorrentConfig($user, $port) { ev('rutorrent', $port); }
function file_exists($path) { return in_array($path, $GLOBALS['scenario']['present'], true); }
function pmssPortManagerAssignServicePort($user, $service) { ev('port', $service); return 6000; }
function pmssNetworkPortFileWrite($file, $port, $min, $max, $mode) { return true; }
function userConfigureDeluge($user, $configuration) { ev('deluge'); }
function pmssEnsureUserHomeDir($user, $home, $dir, $mode) { return true; }
function pmssQbittorrentWebUiAuthForce($config) { ev('qbittorrent-config'); return $config; }
function pmssWriteUserFile($path, $content, $user, $mode) { ev('managed-write', $path, $mode); return true; }
function file_put_contents($path, $data, $flags = 0) { ev('raw-write', $path); return strlen((string) $data); }
function pmssQbittorrentThrottleSeedRecord($user, $home, $throttle) { return true; }
function pmssTorrentClientLauncherLivenessPids($user, $client) { return $GLOBALS['scenario']['live']; }
function pmssQbittorrentApplyUploadThrottle($user, $throttle) { ev('qbittorrent-throttle', $throttle); return true; }
function pmssUserConfigDiskQuotaShouldApply($mode) { return true; }
function userApplyDiskQuota($user) { ev('disk-quota'); }
function pmssUserConfigRtorrentLockPid($file) { return 4242; }
function pmssUserConfigRtorrentProcessOwnedBy($pid, $uid) { return true; }
function runStep($label, $command) { ev('step', $label, $command); return 0; }
function pmssUserConfigApplyCgroupAndDocker($user, $store) { ev('cgroup-docker'); }
PHP
            .'eval('.var_export('namespace UserConfigFlowFixture;'.$source, true).');';
        $run = $this->pmssExecInlinePhp($script);
        $parts = explode('@@EVENTS@@', $run['output']);
        $events = json_decode((string) end($parts), true);
        $this->assertTrue(is_array($events) && $events !== [], 'userConfig flow run failed: '.substr($run['output'], 0, 1500));
        return $events;
    }
}
