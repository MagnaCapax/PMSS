<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
define('PMSS_USER_SHOW_LIMITS_LIBRARY', true);
require_once dirname(__DIR__, 4).'/etc/skel/bin/userShowLimits';

final class UserShowLimitsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        set_error_handler(function ($severity, $message) {
            if (error_reporting() & $severity) throw new \ErrorException($message, 0, $severity);
            return false;
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        parent::tearDown();
    }

    private function fixture(): array
    {
        $home = $this->pmssMakeTempDir('pmss-show-limits-');
        $slice = $home.'/slice';
        // Keep the customer files and kernel counters in their original write order.
        $this->pmssWriteFiles($home, [
            'slice/memory.stat' => "total_rss 1073741824\ntotal_cache 536870912\n",
            'slice/memory.usage_in_bytes' => "1610612736\n", 'slice/memory.limit_in_bytes' => "4294967296\n",
            'slice/pids.current' => "12\n", 'slice/pids.max' => "max\n",
            'slice/cpu.shares' => "1024\n", 'slice/cpu.cfs_quota_us' => "-1\n", 'slice/cpu.cfs_period_us' => "100000\n",
            'slice/blkio.throttle.read_bps_device' => "8:0 1000000000\n",
            'slice/blkio.throttle.write_bps_device' => "8:0 2000000\n", 'slice/blkio.throttle.read_iops_device' => "8:0 71\n",
            '.config/pmss-user.json' => json_encode(array('quota' => 10, 'ramMiB' => 4096, 'dockerEnabled' => true, 'IOReadBW' => '/dev/sda:20M', 'IOReadIOPS' => '/dev/sda:71')),
            '.quota' => "Disk quotas for user\nFilesystem blocks quota limit grace files quota limit grace\n/dev/mapper/data 1024 2048 3072 1 2 3\n",
            '.trafficLimit' => "10\n", '.bonusTraffic' => "20\n",
            '.trafficData' => serialize(array('raw' => array('month' => 1024))),
            '.trafficDataIngress' => serialize(array('raw' => array('month' => 500))),
            '.resourceData' => serialize(array('ram_hours' => array('raw' => array('month' => 8)), 'cpu' => array('raw' => array('month' => 3600000000000)))),
            'debian-version' => "11.10\n", 'pmss-version' => "12.15\n", 'proc/uptime' => "90060.00 0.00\n",
        ], 0777);
        return array('home' => $home, 'uid' => 1000, 'euid' => 1000, 'host' => "host\033[31mname", 'debian' => $home.'/debian-version', 'version' => $home.'/pmss-version', 'cgroups' => array('memory' => $slice, 'pids' => $slice, 'cpu' => $slice, 'io' => $slice), 'proc' => $home.'/proc', 'home_fs' => $home, 'now' => time(), 'cpu_count' => 4);
    }

    private function metric(array $data, string $section, string $name): array
    {
        foreach ($data['sections'][$section]['metrics'] as $metric) if ($metric['metric'] === $name) return $metric;
        throw new \RuntimeException('Missing metric: '.$section.'/'.$name);
    }

    public function testQuotaSnapshotVariantsAndMissing(): void
    {
        $o = $this->fixture();
        $path = $o['home'].'/.quota';
        $this->assertSame(1048576.0, \pmssUserShowLimitsCollect($o)['sections']['disk']['metrics'][2]['value']);
        $this->pmssWriteFile($path, "/dev/long\n  2G* 1G 3G 6days 9* 8 10 23:59\n");
        $data = \pmssUserShowLimitsCollect($o);
        $this->assertSame(2147483648.0, $this->metric($data, 'disk', 'blocks used')['value']);
        $this->assertSame(9.0, $this->metric($data, 'disk', 'files used')['value']);
        unlink($path);
        $this->assertSame(null, $this->metric(\pmssUserShowLimitsCollect($o), 'disk', 'blocks used')['value']);
    }

    public function testRealPanelReadersAndUnlimitedCounters(): void
    {
        $o = $this->fixture();
        $data = \pmssUserShowLimitsCollect($o);
        $this->pmssAssertArraySubsetSame(['value' => 1610612736.0, 'limit' => 4294967296.0, 'percent' => 37.5], $this->metric($data, 'memory', 'memory'));
        $this->pmssAssertArraySubsetSame(['value' => 1073741824.0, 'limit' => 4294967296.0, 'percent' => 25.0], $this->metric($data, 'memory', 'process memory'));
        $this->pmssAssertArraySubsetSame(['value' => 536870912.0, 'limit' => null, 'percent' => null], $this->metric($data, 'memory', 'page cache'));
        $this->assertSame(25.0, $this->metric($data, 'memory', 'memory pressure')['value']);
        $this->assertSame(null, $this->metric($data, 'processes', 'processes')['limit']);
        $this->assertSame(null, $this->metric($data, 'cpu', 'CPU quota enforced')['value']);
        $this->assertSame(32212254720.0, $this->metric($data, 'traffic', 'upload past 30 days')['limit']); // 10 GiB limit + 20 GiB bonus
        $this->pmssAssertArraySubsetSame(['value' => 20971520.0, 'unit' => 'bytes_per_second'], $this->metric($data, 'disk I/O', 'IOReadBW configured'));
        $this->assertSame('bytes_per_second', $this->metric($data, 'disk I/O', 'read bps enforced')['unit']);
        $this->assertSame('iops', $this->metric($data, 'disk I/O', 'IOReadIOPS configured')['unit']);
        $this->assertSame('iops', $this->metric($data, 'disk I/O', 'read IOPS enforced')['unit']);
        $this->pmssWriteFile($o['cgroups']['memory'].'/memory.limit_in_bytes', "9223372036854771712\n");
        $this->assertSame(null, $this->metric(\pmssUserShowLimitsCollect($o), 'memory', 'memory')['limit']);
        $this->assertSame(null, $this->metric(\pmssUserShowLimitsCollect($o), 'memory', 'process memory')['limit']);
        $this->pmssWriteFile($o['home'].'/.trafficLimit', "0\n");
        $this->assertSame(null, $this->metric(\pmssUserShowLimitsCollect($o), 'traffic', 'upload past 30 days')['limit']);
    }

    public function testMissingConfigAndHelperStayLocal(): void
    {
        $o = $this->fixture();
        unlink($o['home'].'/.config/pmss-user.json');
        $this->assertSame(null, $this->metric(\pmssUserShowLimitsCollect($o), 'disk', 'quota configured')['value']);
        $o['helper_paths']['webCgroupMemoryStatus.php'] = $o['home'].'/missing-panel-helper.php';
        $data = \pmssUserShowLimitsCollect($o);
        $this->assertSame(false, $data['sections']['memory']['available']);
        $this->assertSame(true, $data['sections']['traffic']['available']);
    }

    public function testMemoryBreakdownDoesNotSubstituteCacheForMissingProcessMemory(): void
    {
        $o = $this->fixture();
        // Missing or rejected counters stay unavailable; zero is a valid process reading.
        foreach (array(
            array("total_rss 0\ntotal_cache 536870912\n", 0.0, 536870912.0),
            array("total_cache 536870912\n", null, 536870912.0),
            array("total_rss invalid\ntotal_cache 536870912\n", null, 536870912.0),
            array("total_rss 1073741824\n", 1073741824.0, null),
            array("total_rss 1073741824\ntotal_cache invalid\n", 1073741824.0, null),
        ) as list($raw, $process, $cache)) {
            $this->pmssWriteFile($o['cgroups']['memory'].'/memory.stat', $raw);
            $data = \pmssUserShowLimitsCollect($o);
            $this->assertSame($process, $this->metric($data, 'memory', 'process memory')['value']);
            $this->assertSame($cache, $this->metric($data, 'memory', 'page cache')['value']);
            $this->assertSame(1610612736.0, $this->metric($data, 'memory', 'memory')['value']);
        }
    }

    public function testHelpOffersAQuotedQuestionWithoutCollectingAccountData(): void
    {
        foreach (['-h', '--help'] as $option) {
            list($exit, $help) = $this->pmssCaptureStdout(function () use ($option) {
                return \pmssUserShowLimitsMain(['userShowLimits', $option], ['euid' => 1000]);
            });
            $this->assertSame(0, $exit);
            $this->assertStringContainsAllStrings(['--json', '--jsonl', 'pikkumies "Explain my disk quota"'], $help);
        }
    }

    public function testJsonModesAndControlCharacters(): void
    {
        $o = $this->fixture();
        list(, $json) = $this->pmssCaptureStdout(function () use ($o) { \pmssUserShowLimitsMain(array('userShowLimits', '--json'), $o); });
        $data = $this->pmssDecodeJsonArray($json);
        $this->assertSame(1610612736, $this->metric($data, 'memory', 'memory')['value']);
        $this->assertSame(1073741824, $this->metric($data, 'memory', 'process memory')['value']);
        $this->assertSame(536870912, $this->metric($data, 'memory', 'page cache')['value']);
        $this->assertSame('11.10', $this->metric($data, 'account', 'Debian version')['value']);
        $this->assertSame('12.15', $this->metric($data, 'account', 'PMSS version')['value']);
        $this->assertStringNotContainsString('\\u001b', $json);
        list(, $jsonl) = $this->pmssCaptureStdout(function () use ($o) { \pmssUserShowLimitsMain(array('userShowLimits', '--jsonl'), $o); });
        foreach (explode("\n", trim($jsonl)) as $line) {
            $metric = $this->pmssDecodeJsonArray($line);
            $this->assertSame(array('section', 'metric', 'value', 'limit', 'unit', 'percent', 'source'), array_keys($metric));
            if ($metric['metric'] === 'Debian version') $this->assertSame('11.10', $metric['value']);
            if ($metric['section'] === 'memory' && $metric['metric'] === 'memory') $this->assertSame(1610612736, $metric['value']);
        }
    }

    public function testReadHistoryKeepsTheObservedLimitSeparateFromTheLiveController(): void
    {
        $o = $this->fixture();
        $path = $o['home'].'/.readLimit';
        $status = ['read_limit' => 3200, 'held' => false, 'updated' => $o['now'] - 30,
            'sample' => ['limit' => 20, 'rate' => 17.8, 'seconds' => 299, 'held' => true]];
        $this->pmssWriteFile($path, json_encode($status));
        list(, $json) = $this->pmssCaptureStdout(function () use ($o) { \pmssUserShowLimitsMain(['userShowLimits', '--json'], $o); });
        $data = $this->pmssDecodeJsonArray($json);
        $this->assertSame(71, $this->metric($data, 'disk I/O', 'read IOPS enforced')['value']);
        $this->assertSame(3200, $this->metric($data, 'disk I/O', 'read IOPS last applied')['value']);
        $this->assertSame($status['updated'], $this->metric($data, 'disk I/O', 'read limit updated')['value']);
        $this->assertSame(299, $this->metric($data, 'disk I/O', 'read sample duration')['value']);
        $this->assertSame(true, $this->metric($data, 'disk I/O', 'previous read limit held')['value']);
        $this->pmssAssertArraySubsetSame(['value' => 17.8, 'limit' => 20, 'percent' => 89, 'unit' => 'iops'],
            $this->metric($data, 'disk I/O', 'read requests last interval'));
        $this->assertSame(json_encode($status), file_get_contents($path));
        // These are requests arriving at the throttle. A queued burst may legitimately exceed 100%.
        $status['sample']['rate'] = 42;
        $this->pmssWriteFile($path, json_encode($status));
        list(, $jsonl) = $this->pmssCaptureStdout(function () use ($o) { \pmssUserShowLimitsMain(['userShowLimits', '--jsonl'], $o); });
        $metrics = array_map(static function ($line) { return json_decode($line, true); }, explode("\n", trim($jsonl)));
        $this->assertSame(210, array_column($metrics, 'percent', 'metric')['read requests last interval']);
        // Old documents, missing helpers and stale samples never hide live cgroup readings.
        foreach ([['updated' => $o['now'] - 901], ['sample' => null], ['sample' => ['rate' => 'bad']], []] as $override) {
            if (!$override) $o['helper_paths']['readLimitNotice.php'] = $o['home'].'/missing';
            $this->pmssWriteFile($path, json_encode($override + $status));
            $data = \pmssUserShowLimitsCollect($o);
            $this->assertSame(71.0, $this->metric($data, 'disk I/O', 'read IOPS enforced')['value']);
            $this->assertFalse(in_array('read requests last interval', array_column($data['sections']['disk I/O']['metrics'], 'metric'), true));
        }
    }

    public function testHumanViewShowsSharedStatsAndConfiguredLimit(): void
    {
        $o = $this->fixture();
        $this->pmssWriteFiles($o['cgroups']['pids'], ['pids.current' => "71\n", 'pids.max' => "16384\n"]);
        $this->pmssWriteSerializedFixture($o['home'].'/.resourceData', array('ram_hours' => array('raw' => array('month' => 0.086071551640828)), 'cpu' => array('raw' => array('month' => 5633041754))));
        touch($o['home'].'/.quota', $o['now'] - 65);
        list(, $human) = $this->pmssCaptureStdout(function () use ($o) {
            \pmssUserShowLimitsMain(array('userShowLimits'), $o);
        }, array('NO_COLOR' => '1'));
        $this->pmssAssertStringContract($human, [
            'required' => ['Server (shared by all accounts)', 'configured)', '11.10 [proc]', '12.15 [proc]',
                '953.7 MiB/s enforced', '20.0 MiB/s [account-config]', '71 IOPS enforced',
                '0.09 GiB-hours [resource-data]', '<0.01 hours [resource-data]', '25% [', '1d 1h 1m [proc]',
                '1m [quota-snapshot]', '71 / 16384 enforced', 'n/a [cgroup]'],
            'forbidden' => ["\033", '/ 100 percent enforced', 'count /'],
            'matches' => ['/CPU quota enforced\s+unlimited \[cgroup\]/',
                '/\n  memory\s+1.0 GiB \/ 4.0 GiB enforced \(4.0 GiB configured\) \[[#-]+\] 25% \[cgroup\]/',
                '/\n  page cache\s+512.0 MiB \[cgroup\]\n/',
                '/\n  memory including cache\s+1.5 GiB \[cgroup\]\n/'],
        ]);
        touch($o['home'].'/.quota', $o['now'] - 5);
        clearstatcache(true, $o['home'].'/.quota');
        list(, $human) = $this->pmssCaptureStdout(function () use ($o) { \pmssUserShowLimitsMain(array('userShowLimits'), $o); }, array('NO_COLOR' => '1'));
        $this->assertStringContainsString('5s [quota-snapshot]', $human);
    }

    public function testCpuUnlimitedAndUnreadableRemainDistinct(): void
    {
        $o = $this->fixture();
        $cpu = $o['cgroups']['cpu'];
        $this->pmssWriteFile($cpu.'/cpu.max', "max 100000\n");
        list(, $human) = $this->pmssCaptureStdout(function () use ($o) { \pmssUserShowLimitsMain(array('userShowLimits'), $o); }, array('NO_COLOR' => '1'));
        $this->assertStringContainsString('CPU quota enforced', $human);
        $this->assertMatches('/CPU quota enforced\s+unlimited \[cgroup\]/', $human);
        $this->assertSame(null, $this->metric(\pmssUserShowLimitsCollect($o), 'cpu', 'CPU quota enforced')['value']);
        unlink($cpu.'/cpu.max');
        unlink($cpu.'/cpu.cfs_quota_us');
        list(, $human) = $this->pmssCaptureStdout(function () use ($o) { \pmssUserShowLimitsMain(array('userShowLimits'), $o); }, array('NO_COLOR' => '1'));
        $this->assertMatches('/CPU quota enforced\s+n\/a \[cgroup\]/', $human);
    }

    public function testDeletedButOpenFilesAreCounted(): void
    {
        $o = $this->fixture();
        $this->assertSame(0.0, $this->metric(\pmssUserShowLimitsCollect($o), 'disk', 'held by deleted files')['value']);
        $o['proc'] = '/proc';
        $o['uid'] = posix_geteuid();
        $before = $this->metric(\pmssUserShowLimitsCollect($o), 'disk', 'held by deleted files')['value'];
        $path = $o['home'].'/held.bin';
        $handle = fopen($path, 'w+');
        fwrite($handle, str_repeat('x', 1048576));
        fflush($handle);
        unlink($path);
        $held = $this->metric(\pmssUserShowLimitsCollect($o), 'disk', 'held by deleted files')['value'];
        fclose($handle);
        $this->assertTrue($held - $before >= 1048576, 'held grew by '.($held - $before));
        $this->assertSame($before, $this->metric(\pmssUserShowLimitsCollect($o), 'disk', 'held by deleted files')['value']);
    }

    public function testRootRefusal(): void
    {
        $this->assertSame(false, \pmssUserShowLimitsRootCheck(0));
        $this->assertSame(true, \pmssUserShowLimitsRootCheck(1000));
    }
}
