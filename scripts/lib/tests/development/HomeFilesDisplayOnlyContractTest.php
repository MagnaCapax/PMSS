<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/MiniMachineCaseTrait.php';
require_once __DIR__.'/../../user/homeMarkerRegistry.php';

/**
 * ADR 0213: a file under a home directory is display only; root code takes settings from root stores.
 *
 * Root-run code under scripts/ may name a per-account home file only where listed here, and each
 * listing says why: it writes or repairs the display copy, it moves or rebuilds the home itself,
 * or it reads an account switch or preference that only selects among the
 * account's own services (ADR 0213 Decision 4). A new reference fails until it is reviewed and
 * listed. Code under etc/skel runs as the account and is not covered.
 */
class HomeFilesDisplayOnlyContractTest extends TestCase
{
    use MiniMachineCaseTrait;

    private const WATCHED = [
        '.bonus', '.bonusTraffic', '.bonusQuota', '.billingId', '.billingServiceId', '.billingClientId', '.notifyEmail',
        '.trafficLimit', '.trafficData', '.trafficDataLocal', '.trafficDataIngress', '.torrentThrottle', '.throttle',
        '.delugeWebPort', '.delugePort', '.rclonePort', '.qbittorrentPort', '.quota', '.resourceData', '.iopsLimit',
        '.media-stack-status.json', 'pmss-user.json', '.product', '.planDisplay',
        '.rtorrentDisable', '.delugeEnable', '.transmissionDisable', '.usageAlertsEnabled', '.rcloneEnable', '.qbittorrentEnable',
    ];

    private const ALLOWED = [
        // Writers and repairers of display copies.
        'scripts/util/writePlanDisplay.php' => ['.planDisplay'],
        'scripts/lib/user/planDisplay.php' => ['.planDisplay'],
        'scripts/lib/quota/snapshotRefresh.php' => ['.quota'],
        // Ownership inventory (ADR 0359): names the root-owned files to expect, reads no content.
        'scripts/lib/user/homeOwnerScanPolicy.php' => ['.planDisplay', '.resourceData', '.throttle', '.torrentThrottle', '.iopsLimit',
            '.media-stack-status.json', 'pmss-user.json'],
        // Compares the display copy only to skip rewriting identical content.
        'scripts/lib/quotaSnapshot.php' => ['.quota'],
        'scripts/lib/resources/processor.php' => ['.resourceData'],
        'scripts/lib/traffic/storage.php' => ['.trafficLimit', '.trafficData', '.trafficDataLocal', '.trafficDataIngress'],
        'scripts/lib/user/add/artifactVerification.php' => ['.quota'],
        'scripts/lib/user/bonusQuota.php' => ['.bonusQuota'],
        'scripts/lib/user/homeMarkerRegistry.php' => ['.bonus', '.bonusTraffic', '.bonusQuota', '.billingId', '.billingServiceId', '.billingClientId', '.trafficLimit'],
        'scripts/lib/user/iopsLimit.php' => ['.iopsLimit'],
        'scripts/lib/user/rootArtifactPermissions.php' => ['.billingId', '.billingServiceId', '.billingClientId', '.notifyEmail', '.quota'],
        'scripts/lib/user/traffic.php' => ['.torrentThrottle', '.quota'],
        'scripts/lib/user/trafficLimit.php' => ['.trafficLimit'],
        'scripts/lib/user/trafficLimitCommands.php' => ['.bonusTraffic', '.trafficLimit'],
        'scripts/lib/user/trafficLimitThrottle.php' => ['.throttle'],
        'scripts/lib/user/userConfigStore.php' => ['pmss-user.json'],
        'scripts/lib/user/permissionsPolicy.php' => ['.billingId', '.billingServiceId', '.billingClientId', '.notifyEmail', '.trafficData', '.quota', '.trafficDataIngress'],
        'scripts/lib/user/permissionsOwnership.php' => ['.billingId', '.billingServiceId', '.billingClientId', '.notifyEmail', '.throttle', '.quota', '.resourceData', '.planDisplay'],
        // Moving or rebuilding the home itself.
        'scripts/lib/user/recreateRestore.php' => ['.billingId', '.billingServiceId', '.billingClientId', '.notifyEmail'],
        'scripts/lib/userTransfer/rsyncScripts.php' => ['.bonusTraffic', '.bonusQuota', '.billingId', '.billingServiceId', '.billingClientId', '.trafficLimit', '.trafficData', '.qbittorrentPort', '.quota', 'pmss-user.json', '.resourceData', '.trafficDataIngress', '.trafficDataLocal'],
        // Display for the account (panel text, account-run stats and support reports, ADR 0152).
        'scripts/lib/stats/collect.php' => ['.bonusTraffic', '.trafficLimit', '.trafficData', '.resourceData', '.trafficDataIngress'],
        'scripts/lib/stats/quota.php' => ['.quota'],
        'etc/skel/bin/pmssSupport/collect.php' => ['.billingId', '.billingServiceId', '.billingClientId'],
        'scripts/lib/welcomeMessage.php' => ['pmss-user.json', '.product'],
        // Account switches and the account's own applications (ADR 0213 Decision 4).
        'scripts/cron/checkRcloneInstances.php' => ['.rclonePort'],
        'scripts/cron/checkRtorrent.php' => ['.rtorrentDisable'],
        'scripts/lib/lighttpd/delugeWebConf.php' => ['.delugeWebPort', '.delugePort'],
        // Port candidates and the account's own on/off switches: a route follows a port only while the kernel shows
        // the account itself listening on it, and a switch only selects among the account's own apps.
        'scripts/lib/lighttpd/proxyTargets.php' => ['.delugeWebPort', '.delugePort', '.rclonePort', '.qbittorrentPort', '.rcloneEnable', '.qbittorrentEnable', '.delugeEnable'],
        'scripts/lib/lighttpd/userConfigApply.php' => ['.rclonePort', '.qbittorrentPort'],
        'scripts/lib/mediaStackWatchdog.php' => ['.media-stack-status.json'],
        'scripts/lib/trackerCleaner/run.php' => ['.rtorrentDisable'],
        'scripts/lib/user/add/userConfigApply.php' => ['.delugeWebPort', '.delugePort', '.rclonePort', '.qbittorrentPort'],
        'scripts/lib/user/appSwitch.php' => ['.rtorrentDisable', '.delugeEnable', '.rcloneEnable', '.qbittorrentEnable'],
        'scripts/lib/user/deluge.php' => ['.delugePort', '.delugeEnable'],
        'scripts/lib/user/delugeManagedConfig.php' => ['.delugeEnable'],
        'scripts/lib/user/delugeProvisioning.php' => ['.delugeWebPort'],
        'scripts/lib/user/qbittorrentPortCollision.php' => ['.qbittorrentPort'],
        'scripts/lib/user/qbittorrentPortRepair.php' => ['.qbittorrentPort'],
        'scripts/lib/user/restart.php' => ['.media-stack-status.json', '.rtorrentDisable'],
        'scripts/lib/user/torrentPort.php' => ['.delugeWebPort', '.delugePort', '.qbittorrentPort'],
        'scripts/lib/user/transmissionSettings.php' => ['.transmissionDisable'],
        'scripts/lib/user/usageAlerts.php' => ['.media-stack-status.json', '.usageAlertsEnabled'],
        'scripts/lib/userTransfer/qbittorrentRestart.php' => ['.qbittorrentEnable'],
        'scripts/lib/userTransfer/rtorrentRestart.php' => ['.rtorrentDisable'],
        'scripts/util/userConfig.php' => ['.rclonePort', '.qbittorrentPort'],
    ];

    public function testEveryRegistryMarkerIsDisplayOnly(): void
    {
        foreach (\pmssHomeMarkerRegistry() as $marker => $entry) {
            $this->assertSame('display', $entry['class'], $marker);
            $this->assertTrue(array_key_exists('store', $entry), $marker.' must name its root store key or null');
        }
    }

    public function testRootCodeNamesHomeFilesOnlyWhereAllowed(): void
    {
        $found = [];
        foreach ($this->pmssRepoFiles('scripts') as $path => $file) {
            if (strpos($path, 'scripts/lib/tests/') === 0 || strpos($path, 'scripts/lib/testing/') === 0) continue;
            $source = (string) @file_get_contents($file->getPathname());
            if (strpos(substr($source, 0, 64), '<?php') === false) continue;
            $strings = '';
            foreach (token_get_all($source) as $token) {
                if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) $strings .= $token[1]."\n";
            }
            foreach (self::WATCHED as $name) {
                if (preg_match('~[\'"/]'.preg_quote($name, '~').'(?![A-Za-z0-9_.-])~', $strings) === 1) $found[$path][] = $name;
            }
        }

        $unexpected = [];
        foreach ($found as $path => $names) {
            $extra = array_diff($names, self::ALLOWED[$path] ?? []);
            if ($extra !== []) $unexpected[] = $path.': '.implode(', ', $extra);
        }
        $this->assertSame([], $unexpected, 'Root code names a home file outside the ADR 0213 allowlist');
        $this->assertTrue(isset($found['scripts/lib/user/permissionsPolicy.php']), 'scanner found nothing; check the scan');
    }

    public function testStoreValuesSurviveWholeRecordWritesAndReadBackValidated(): void
    {
        require_once __DIR__.'/../../user/userConfigStore.php';
        require_once __DIR__.'/../../cgroup/policy.php';
        $store = new \UserConfigStore($this->pmssMakeTempDir('pmss-store-values-').'/config');
        $base = ['ramMiB' => 512, 'rtorrentPort' => 5000, 'quota' => 5, 'quotaBurst' => 6];
        $this->assertTrue($store->set('fixtur01', $base));
        $this->assertTrue($store->setValue('fixtur01', 'bonusPercent', 100));
        $this->assertTrue($store->setValue('fixtur01', 'bonusTrafficGiB', 50));
        // A whole-record write (userConfig.php) keeps the values the provisioning CLIs set.
        $this->assertTrue($store->set('fixtur01', $base + ['bonusPercent' => 0, 'bonusTrafficGiB' => 1]));
        $record = $store->get('fixtur01');
        $this->assertSame(100, $record['bonusPercent']);
        $this->assertSame(100, \pmssUserBonusPercentFromConfig($record));
        $this->assertSame(50, $store->getInt('fixtur01', 'bonusTrafficGiB'));
        $this->assertTrue($store->setValue('fixtur01', 'bonusTrafficGiB', null));
        $this->assertSame(0, $store->getInt('fixtur01', 'bonusTrafficGiB'));
        $this->assertSame(0, \pmssUserBonusPercentFromConfig(['bonusPercent' => 301]));
        $this->assertSame(0, \pmssUserBonusPercentFromConfig(['bonusPercent' => '50']));
        $this->assertFalse($store->setValue('fixtur02', 'bonusPercent', 10));
    }

    /** A machine whose account has put a decoy of every watched setting in its home, with the true values in the root stores. */
    private function machineWithDecoys(): MiniMachine
    {
        $m = $this->miniMachine();
        $m->account('fixtur01', 1001);
        $decoys = ['.bonus' => "100\n", '.bonusTraffic' => "999\n", '.trafficLimit' => "999\n", '.torrentThrottle' => "77\n", '.throttle' => "999\n",
            '.delugeWebPort' => "1111\n", '.notifyEmail' => "decoy@example.invalid\n",
            '.quota' => "Disk quotas for user fixtur01 (uid 1001):\n  Filesystem  space  quota  limit  grace  files  quota  limit  grace\n  /dev/md0  9000M*  4000M  5000M  120  0  0\n",
            '.trafficData' => serialize(['raw' => ['month' => 99999999.0]])];
        foreach ($decoys as $name => $content) {
            $m->put('/home/fixtur01/'.$name, $content);
        }
        $m->owner('/home/fixtur01', 1001, 1001, true);
        $m->mkdir('/var/lib/pmss');
        $m->mkdir('/var/log/pmss');
        $m->mkdir('/run/pmss/locks', 0700);
        $m->put('/etc/seedbox/config/users/fixtur01.json', json_encode(['RAM' => 1024, 'IOWeight' => 400, 'CPUWeight' => 200, 'bonusPercent' => 50,
            'bonusTrafficGiB' => 5, 'uploadThrottleKib' => 500, 'notificationEmail' => 'store@example.invalid'])."\n", 0600);
        return $m;
    }

    public function testSettingReadersUseRootStores(): void
    {
        // The account can write every file in its home. Each root reader is run with a decoy of its setting in the home and the true
        // value in its root store; each must answer with the store's value (ADR 0213).
        $m = $this->machineWithDecoys();
        $run = $this->phpIn($m, <<<'CODE'
require_once "/scripts/lib/user/traffic.php"; require_once "/scripts/lib/user/trafficLimit.php"; require_once "/scripts/lib/network/fireqos.php";
require_once "/scripts/lib/user/userConfigStore.php"; require_once "/scripts/lib/user/resourcesListModel.php"; require_once "/scripts/lib/quotaSnapshot.php";
require_once "/scripts/lib/lighttpd/watchdogQuotaProbe.php"; require_once "/scripts/lib/nginxConfig/userConfigsGenerate.php"; require_once "/scripts/lib/traffic/storage.php";
function rootFile($path, $content) { pmssDirEnsureExists(dirname($path), 0700); file_put_contents($path, $content); chmod($path, 0600); }
rootFile("/etc/seedbox/runtime/trafficLimits/fixtur01", "10\n");
rootFile("/var/run/pmss/trafficLimits/fixtur01.enabled", "25\n");
rootFile("/var/run/pmss/quota/fixtur01", "Disk quotas for user fixtur01 (uid 1001):\n  Filesystem  space  quota  limit  grace  files  quota  limit  grace\n  /dev/md0  1000M  4000M  5000M  120  0  0\n");
rootFile("/var/run/pmss/trafficStats/fixtur01", serialize(["raw" => ["month" => 2048.0]]));
rootFile("/etc/seedbox/runtime/ports/deluge-web-fixtur01", "23456\n");
$store = new UserConfigStore();
$r = [];
$r["traffic limit"] = (function ($s) { return [$s["limitGiB"], $s["bonusGiB"], $s["effectiveLimitGiB"]]; })(pmssTrafficLimitRootStateRead("fixtur01", $store));
$r["upload throttle"] = pmssReadTorrentThrottle("fixtur01");
$r["shaping cap"] = networkFireqosUserCaps(["throttle" => ["max" => 100]], ["fixtur01"])["fixtur01"]["cap"] ?? null;
$r["notification email"] = $store->readNotificationEmail("fixtur01");
$r["quota"] = (function ($s) { return $s === null ? null : $s["usedBytes"] / 1048576; })(pmssLighttpdWatchdogQuotaStateRead("fixtur01", "/home/fixtur01"));
$r["deluge web port"] = pmssCreateNginxConfigLegacyDelugeWebPort("/etc/seedbox/runtime/ports", "fixtur01");
$props = array_fill_keys(["MemoryHigh", "MemoryMax", "CPUWeight", "IOWeight", "IOReadBandwidthMax", "IOWriteBandwidthMax", "IOReadIOPSMax", "IOWriteIOPSMax", "TasksMax", "CPUQuotaPerSecUSec"], "");
$entry = pmssUserResourcesListEntryBuild("fixtur01", ["uid" => 1001], $props, $store->get("fixtur01"));
$r["resources list"] = [$entry["network_limit_gib"], $entry["network_used_gib"]];
echo "RESULT ", json_encode($r), "\n";
CODE
        );
        $this->assertSame([
            'traffic limit' => [10, 5, 15],
            'upload throttle' => 500,
            'shaping cap' => 25,
            'notification email' => 'store@example.invalid',
            'quota' => 1000,
            'deluge web port' => 23456,
            'resources list' => [10, 2],
        ], $this->resultOf($run), 'a root reader took the value of a file in the home');
    }

    public function testCgroupWeightCronsReadTheBonusFromTheRootStore(): void
    {
        $m = $this->machineWithDecoys();
        $m->mkdir('/run/pmss/locks', 0700);
        $m->put('/etc/seedbox/config/users/fixtur01.json', "{\"RAM\": 1024, \"IOWeight\": 400, \"CPUWeight\": 200, \"bonusPercent\": 50}\n", 0600);
        $m->put('/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.bfq.weight', "100\n");
        $m->put('/sys/block/sda/queue/scheduler', "mq-deadline [bfq] none\n");
        $m->standIn('systemctl', 0, "ActiveState=active\nCPUWeight=100\nMemoryMax=4294967296\nMemoryHigh=infinity");
        $bfq = $m->run(['php', '/scripts/cron/cgroupBfqWeightApply.php']);
        $this->assertSame(0, $bfq['rc'], 'the bfq weight cron: '.$bfq['output']);
        $this->assertSame('600', trim((string) $m->read('/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.bfq.weight')), 'the block weight follows a bonus of the home file, not the store');
        $cpu = $m->run(['php', '/scripts/cron/cgroupBonusCpuWeightApply.php']);
        $this->assertSame(0, $cpu['rc'], 'the cpu weight cron: '.$cpu['output']);
        $this->assertSame(['systemctl', 'set-property', 'user-1001.slice', 'CPUWeight=300'], end($cpu['calls']), 'the cpu weight follows a bonus of the home file, not the store');
    }
}
