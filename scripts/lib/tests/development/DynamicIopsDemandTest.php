<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/DynamicIopsEnforceFixture.php';
require_once __DIR__.'/../../cgroup/dynamicIopsPressure.php';

/** Reuse a full cycle's pool between steering decisions, including the quiet interval after a burst. */
final class DynamicIopsDemandTest extends TestCase
{
    use DynamicIopsEnforceFixture;

    private const START = 1800000000;
    private const STEER = '/var/run/pmss/dynamic-iops-steer.json';
    private const COUNTERS = '/var/run/pmss/dynamic-iops-contention.json';
    private const SLICE = '/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.throttle.';
    private const READ = self::SLICE.'read_iops_device';
    private const COUNT = self::SLICE.'io_serviced';

    private function burst(): array
    {
        // The 1% share of 1,600 rounds up to 20. The other 99% is idle.
        return ['now' => self::START + 100, 'source' => ['quota' => 1, 'IOWeight' => 100],
            'other' => ['quota' => 99, 'IOWeight' => 100],
            'state' => [self::STEER => ['time' => self::START, 'device' => '8:0', 'pool' => 1600],
                self::COUNTERS => ['time' => self::START, 'counts' => [1001 => 100, 1002 => 0]]],
            'kernel' => ['/sys/fs/cgroup/memory/memory.limit_in_bytes' => '1',
                '/sys/fs/cgroup/blkio/blkio.throttle.read_iops_device' => '',
                self::READ => '8:0 20', self::COUNT => '8:0 Read 1100',
                '/sys/fs/cgroup/blkio/user.slice/user-1002.slice/blkio.throttle.read_iops_device' => '8:0 1600',
                '/sys/fs/cgroup/blkio/user.slice/user-1002.slice/blkio.throttle.io_serviced' => '8:0 Read 0']];
    }

    public function testFullCycleFundsABurstAndNextQuietIntervalTakesItBack(): void
    {
        $options = $this->burst();
        $initial = $options;
        $initial['kernel'][self::COUNT] = '8:0 Read 100';
        unset($initial['state']);
        $full = $this->enforceCycle(['now' => self::START, 'capacity' => 320, 'pressure' => ['blend' => 0]] + $initial);
        $options['state'] = array_column($full['stateWrites'], 1, 0);
        $this->pmssAssertArraySubsetSame(['time' => self::START, 'pool' => 1600, 'device' => '8:0'], $options['state'][self::STEER] ?? []);
        $options['kernel'] = $full['kernel'];
        $options['kernel'][self::COUNT] = '8:0 Read 1100';
        $options['kernel'][self::SLICE.'write_iops_device'] = '8:0 40';
        $options['kernel'][self::SLICE.'read_bps_device'] = '8:0 4000000';
        $options['source'] += ['IOWriteIOPS' => '/home:90', 'IOReadBW' => '/home:10M'];
        $options['throw'] = true; // A short pass must not re-sample host pressure.
        $raised = $this->enforceCycle($options, ['--demand']);
        $this->assertTrue(!empty($full['lock']));
        $this->assertSame($full['lock'], $raised['lock']);
        $this->assertSame([[self::READ, '8:0 1600']], $raised['writes']);
        $this->assertSame(['limit' => 20, 'rate' => 10, 'seconds' => 100, 'held' => false], $raised['notices']['fixture']['sample']);
        $this->assertSame(['PMSS_CGROUP_APPLY_LOG'], array_keys($raised['logs']));
        $this->pmssAssertArraySubsetSame(['old' => 20, 'new' => 1600, 'control' => 'read_iops'], $raised['logs']['PMSS_CGROUP_APPLY_LOG'][0]);
        $this->assertSame([self::COUNTERS], array_column($raised['stateWrites'], 0));
        $this->assertSame(0600, $raised['stateWrites'][0][2]);
        $options['state'] = array_column($raised['stateWrites'], 1, 0) + $options['state'];
        $options['kernel'] = $raised['kernel'];
        $options['now'] += 100;
        $quiet = $this->enforceCycle($options, ['--demand']);
        $this->assertSame([[self::READ, '8:0 20']], $quiet['writes']);
    }

    public function testArrivalsUseActualElapsedTimeAndExistingCeilings(): void
    {
        foreach ([[999, 100, [], null, 30], [1000, 100, [], null, 1600], [1000, 101, [], null, 30],
            [1800, 100, ['IOReadIOPS' => '/home:55'], null, 55], [1800, 100, ['resourceIOPSReadMax' => 70], null, 70],
            [1800, 100, [], 30, 30]] as [$arrivals, $elapsed, $source, $budget, $cap]) {
            $options = $this->burst();
            $options['now'] = self::START + $elapsed;
            $options['kernel'][self::COUNT] = '8:0 Read '.(100 + $arrivals);
            $options['source'] += $source;
            $row = $this->enforceCycle(['budget' => $budget] + $options, ['--demand']);
            $this->assertSame([[self::READ, '8:0 '.$cap]], $row['writes']);
            if ($budget) $this->assertSame('monthly-iops-budget', $row['logs']['PMSS_CGROUP_APPLY_LOG'][0]['source']);
        }
    }

    public function testFirstVirtioSsdSampleFundsOnlyTheCurbedPool(): void
    {
        $options = $this->burst();
        unset($options['state']);
        $options['kernel'][self::COUNT] = '8:0 Read 100';
        $pressure = \pmssDynamicIopsPressure([['time' => self::START - 10, 'psiFullAvg300' => 15, 'cpuIowaitPct' => 80]], self::START);
        $row = $this->enforceCycle(['now' => self::START, 'capacity' => 100, 'pressure' => $pressure, 'device' => '/dev/vda',
            'media' => 'hdd', 'fleet' => ['tier' => 'M1000-SSD', 'ts' => self::START]] + $options);
        $options['state'] = array_column($row['stateWrites'], 1, 0);
        $options['kernel'] = $row['kernel'];
        $this->assertSame(750, $options['state'][self::STEER]['pool']); // 500 * 2 * 0.75
        $options['kernel'][self::COUNT] = '8:0 Read 1900';
        // Charge 25% of the 7.5 floor lift, reserve 15 for the quiet reader, then round 733.125 to two figures.
        $this->assertSame([[self::READ, '8:0 730']], $this->enforceCycle($options, ['--demand'])['writes']);
    }

    public function testHeldEvidenceSurvivesAQuietCheckUntilFullObservation(): void
    {
        $options = $this->burst();
        $options['kernel'][self::COUNT] = '8:0 Read 1600';
        $options['kernel']['/proc/pressure/io'] = 'full avg10=0 avg60=0 avg300=34 total=10';
        foreach ([100, 200, 300, 600] as $offset) {
            $options['now'] = self::START + $offset;
            $row = $this->enforceCycle($options, $offset < 300 ? ['--demand'] : []);
            $options['kernel'] = $row['kernel'];
            $options['state'] = array_column($row['stateWrites'], 1, 0) + $options['state'];
            $state = $options['state'][self::COUNTERS];
            if ($offset < 300) {
                $this->pmssAssertArraySubsetSame(['probe_held' => true, 'held' => [1001], 'rows' => []], $state);
            } else {
                $this->assertFalse(isset($state['probe_held']));
                $this->assertSame($offset === 300 ? 1 : 0, $row['logs']['PMSS_DYNAMIC_IOPS_LOG'][0]['contention']['excluded']);
            }
        }
    }

    public function testTwoPinnedAccountsKeepWeightedSharesDespiteDifferentQueueDepths(): void
    {
        $options = $this->burst();
        $options['kernel'][self::COUNT] = '8:0 Read 200000';
        $options['kernel'][str_replace('1001', '1002', self::COUNT)] = '8:0 Read 80000';
        $row = $this->enforceCycle($options, ['--demand']);
        $this->pmssAssertArraySubsetSame(['writes' => [], 'notices' => []], $row);
        $this->assertSame([1001, 1002], $row['stateWrites'][0][1]['held']);
    }

    public function testFailedFullPassRetiresPoolAndPreservesLatencySeed(): void
    {
        $options = $this->burst();
        $options['state'][self::STEER]['multiplier'] = 4;
        foreach ([['logFailure' => true], ['capacity' => null], ['badConfig' => true], ['throw' => true],
            ['settings' => ['quotaExponent' => 0.7]]] as $failure) {
            $row = $this->enforceCycle($failure + $options);
            $state = array_column($row['stateWrites'], 1, 0);
            $this->assertSame(['time' => self::START, 'multiplier' => 4], $state[self::STEER] ?? []);
        }
    }

    public function testNoBorrowingFromAnotherSlotDeviceOrInvalidPool(): void
    {
        foreach ([['time' => self::START - 1], ['time' => self::START + 101], ['time' => self::START + 41], ['device' => '8:1'],
            ['pool' => null], ['pool' => 0], ['pool' => -1], ['pool' => 'bad'], ['pool' => INF]] as $bad) {
            $options = $this->burst();
            $options['state'][self::STEER] = $bad + $options['state'][self::STEER];
            $this->assertSame([], $this->enforceCycle($options, ['--demand'])['writes']);
        }
        foreach ([self::START - 1800, self::START - 1, self::START + 41, self::START + 101] as $time) {
            $options = $this->burst();
            $options['state'][self::COUNTERS]['time'] = $time;
            $options['kernel'][self::COUNT] = '8:0 Read 50000';
            $this->pmssAssertArraySubsetSame(['writes' => [], 'stateWrites' => []], $this->enforceCycle($options, ['--demand']));
        }
    }

    public function testNoWritesOnUnsafeOrIncompleteRuns(): void
    {
        foreach ([['busy' => true], ['mode' => 'off'], ['release' => '6.1.0'], ['badConfig' => true], ['stateFailure' => true],
            ['envDryRun' => '1'], ['settings' => ['quotaExponent' => 0.7]]] as $bad) {
            $row = $this->enforceCycle($bad + $this->burst(), ['--demand']);
            $this->pmssAssertArraySubsetSame(['writes' => [], 'notices' => []], $row);
        }
        foreach (['--dry-run', '--census'] as $flag) {
            $row = $this->enforceCycle($this->burst(), ['--demand', $flag]);
            $this->pmssAssertArraySubsetSame(['writes' => [], 'logs' => [], 'stateWrites' => [], 'notices' => []], $row);
        }
        foreach (['', '8:0 Read 99', '8:1 Read 1100'] as $bad) {
            $options = $this->burst();
            $options['kernel'][self::COUNT] = $bad;
            $this->assertSame([], $this->enforceCycle($options, ['--demand'])['writes']);
        }
    }
}
