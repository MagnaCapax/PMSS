<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../cgroup/dynamicIopsShadow.php';

/** Pure enforcement policy boundaries; no live controller or account data. */
class DynamicIopsEnforceTest extends TestCase
{
    private function policy(array $settings = []): array
    {
        return ['cgroup' => ['dynamicIops' => $settings + ['mode' => 'enforce']]];
    }

    private function users(array $source = []): array
    {
        return ['fixture' => ['source' => $source + ['quota' => 1000, 'IOWeight' => 100,
            'resourceIOPSReadMax' => 100000], 'weight' => 100]];
    }

    private function allocate(array $users, array $policy, $iowait = 80, ?float $capacity = 500.0, $psi = 15): ?array
    {
        return \pmssDynamicIopsAllocate($users, $policy, ['blend' => $psi, 'iowait_blend' => $iowait],
            $capacity, null, null, false);
    }

    public function testCurbEndpointsMidpointAndSaturation(): void
    {
        foreach ([[49, 1.0], [50, 1.0], [65, 0.875], [80, 0.75], [95, 0.75]] as [$wait, $factor]) {
            $result = $this->allocate($this->users(), $this->policy(), $wait);
            $this->pmssAssertArraySubsetSame(['iowait_blend' => (float) $wait, 'curb_factor' => $factor,
                'pool_uncurbed' => 1000.0, 'pool' => 1000.0 * $factor], $result);
        }
    }

    public function testEnforcePoolIgnoresBenchmarkFigure(): void
    {
        $pressure = ['blend' => 15, 'iowait_blend' => 10];
        $enforce = \pmssDynamicIopsAllocate($this->users(), $this->policy(), $pressure, 500.0, 900000.0, null, false);
        $this->assertSame(1000.0, $enforce['pool']);
        $missing = \pmssDynamicIopsAllocate($this->users(), $this->policy(), $pressure, null, 900000.0, null, false);
        $this->assertSame('missing-ceiling', $missing['fallback']);
    }

    public function testNearZeroCeilingIsRaisedToTheStorageClassFloor(): void
    {
        // #1361: a near-idle week published 0.37 reads/s, which pinned every account at the 20 floor on idle NVMe.
        $nvme = ['blend' => 15, 'iowait_blend' => 10, 'media' => 'nvme'];
        $low = \pmssDynamicIopsAllocate($this->users(), $this->policy(), $nvme, 0.37, null, null, false);
        $this->pmssAssertArraySubsetSame(['passive_read_iops' => 0.37, 'host_read_iops' => 10000.0, 'pool' => 20000.0, 'fallback' => null], $low);
        foreach ([['hdd', 3, 200], ['ssd', 3, 500], ['nvme', 5000, 10000], ['nvme', 10000, 10000],
            ['nvme', 15500, 15500], ['tape', 0.37, 0.37], [null, 0.37, 0.37]] as [$media, $ceiling, $expected]) {
            $row = \pmssDynamicIopsAllocate($this->users(), $this->policy(), ['media' => $media] + $nvme, $ceiling, null, null, false);
            $this->assertSame((float) $expected, $row['host_read_iops']);
        }
        // With media set, missing or invalid evidence must stay missing-ceiling: the floor never enforces on no measurement.
        foreach ([null, 0.0, NAN, INF, -1.0] as $none) {
            $missing = \pmssDynamicIopsAllocate($this->users(), $this->policy(), $nvme, $none, null, null, false);
            $this->pmssAssertArraySubsetSame(['host_read_iops' => 0.0, 'fallback' => 'missing-ceiling'], $missing);
        }
    }

    public function testPoolFloorDefaultsOnlyForAnAbsentMediaKeyAndRespectsTheClassFloor(): void
    {
        $policy = $this->policy();
        $policy['cgroup']['readIopsClassFloors'] = ['nvme' => 2000];
        foreach ([[[], 10000], [['ssd' => 800], 10000], [['nvme' => 12000], 12000], [['nvme' => 4000], 4000],
            [['nvme' => 900], 2000], [['nvme' => 0], 2000], [['nvme' => -1], 2000],
            [['nvme' => 'bad'], 2000], [['nvme' => null], 2000], [['nvme' => []], 2000], ['bad', 2000]] as [$floors, $expected]) {
            $policy['cgroup']['readPoolFloors'] = $floors;
            $row = \pmssDynamicIopsAllocate($this->users(), $policy, ['media' => 'nvme', 'blend' => 0], 0.37, null, null, false);
            $this->assertSame((float) $expected, $row['host_read_iops']);
        }
    }

    public function testIdleNvmeShareWithShippedPolicy(): void
    {
        // #1431: reproduce the 14.42% share with equal weights and no other demand.
        $policy = \pmssCgroupPolicyLoad($this->pmssRepoPath('etc/seedbox/config'));
        $policy['cgroup']['dynamicIops']['mode'] = 'enforce';
        $users = $this->users(['quota' => 1442]);
        $users['other'] = $this->users(['quota' => 8558])['fixture'];
        $row = \pmssDynamicIopsAllocate($users, $policy, ['media' => 'nvme', 'blend' => 0], 147.82, 930045.5, 'nvme', false);
        $this->assertSame(100000.0, $row['pool']);
        $this->assertSame(14000, \pmssDynamicIopsReadCaps($users, $policy, $row)['fixture']);
        $this->assertSame(750, \pmssCgroupPolicyDerivedReadIopsCap([], $policy, null, 100, 1, 'nvme'));
    }

    public function testMissingOrInvalidIowaitDoesNotSelectFallback(): void
    {
        foreach ([null, -1, 101, INF, NAN, [], 'bad'] as $wait) {
            $result = $this->allocate($this->users(), $this->policy(), $wait);
            $this->pmssAssertArraySubsetSame(['iowait_blend' => null, 'curb_factor' => 1.0,
                'pool' => 1000.0, 'fallback' => null], $result);
        }
    }

    public function testIowaitBlendUsesAvailableCompleteWindowsAndTwelveFourOne(): void
    {
        $now = 1800000000; $samples = [];
        for ($n = 0; $n < 12; $n++) $samples[] = ['time' => $now - 300 * $n,
            'cpuIowaitPct' => $n === 0 ? 12 : 0, 'psiFullAvg300' => 15];
        $this->assertSame(161 / 17, \pmssDynamicIopsPressure($samples, $now)['iowait_blend']);
        foreach ([0, 1, 2, 3, 11] as $missing) {
            $bad = $samples; unset($bad[$missing]['cpuIowaitPct']);
            $result = \pmssDynamicIopsPressure($bad, $now);
            $this->pmssAssertArraySubsetSame(['iowait_blend' => $missing === 0 ? null : ($missing < 3 ? 12.0 : 10.0),
                'blend' => 15.0], $result);
        }
    }

    public function testWarmupAndHoledHistoryProduceCurbedCapsInEverySteeringMode(): void
    {
        $now = 1800000000; $samples = [];
        for ($n = 0; $n < 12; $n++) $samples[] = ['time' => $now - 300 * $n,
            'psiFullAvg300' => 0, 'cpuIowaitPct' => 85, 'iopingHomeMs' => 0.2];
        $holed = $samples; unset($holed[2]); // #1449: the missing sample ten minutes back.
        $users = $this->users(); $policy = $this->policy();
        foreach (['ssd', 'nvme', 'hdd'] as $media) {
            foreach ([null, 0.2] as $reference) {
                foreach ([$samples, [$samples[0]], array_slice($samples, 0, 3), $holed] as $history) {
                    $pressure = \pmssDynamicIopsPressure($history, $now) + ['media' => $media,
                        'latency_reference_ms' => $reference, 'probe_multiplier' => 10.0];
                    $result = \pmssDynamicIopsAllocate($users, $policy, $pressure, 1000.0, null, null, false);
                    $this->pmssAssertArraySubsetSame(['fallback' => null, 'curb_factor' => 0.75,
                        'pool_uncurbed' => $media === 'nvme' ? 100000.0 : 10000.0, 'pool' => $media === 'nvme' ? 75000.0 : 7500.0,
                        'steer' => $media === 'hdd' ? 'probe' : ($reference === null ? 'pressure' : 'latency')], $result);
                    $this->assertSame(['fixture' => $media === 'nvme' ? 75000 : 7500], \pmssDynamicIopsReadCaps($users, $policy, $result));
                }
            }
        }
    }

    public function testMissingNewestEvidenceKeepsSolidStateCapsButPreservesProbeExemption(): void
    {
        $now = 1800000000; $users = $this->users(); $policy = $this->policy();
        foreach ([[], [['time' => $now - 300, 'psiFullAvg300' => 0, 'cpuIowaitPct' => 85]],
            [['time' => $now, 'psiFullAvg300' => 101, 'cpuIowaitPct' => 85]]] as $samples) {
            foreach (['ssd', 'nvme', 'hdd'] as $media) {
                foreach ([null, 0.2] as $reference) {
                    $pressure = array_replace(\pmssDynamicIopsPressure($samples, $now), ['media' => $media,
                        'latency_ms' => 0.2, 'latency_reference_ms' => $reference,
                        'previous_multiplier' => 10.0, 'probe_multiplier' => 10.0]);
                    $result = \pmssDynamicIopsAllocate($users, $policy, $pressure, 1000.0, null, null, false);
                    $this->assertSame($media === 'hdd' ? null : 'missing-pressure', $result['fallback']);
                    $curb = $pressure['iowait_blend'] === null ? 1.0 : 0.75;
                    $this->assertSame($curb, $result['curb_factor']);
                    $this->assertSame($media === 'hdd' ? ['fixture' => (int) (10000 * $curb)] : null,
                        \pmssDynamicIopsReadCaps($users, $policy, $result));
                }
            }
        }
    }

    public function testOffNeverProducesReadCaps(): void
    {
        foreach ([[], ['IOReadIOPS' => '/home:1000000']] as $source) {
            $users = $this->users($source); $policy = $this->policy(['mode' => 'off']);
            $this->assertSame(null, \pmssDynamicIopsReadCaps($users, $policy, $this->allocate($users, $policy, 95)));
        }
    }

    public function testExplicitLowerLimitWinsAndPlaceholdersAreReplaced(): void
    {
        foreach ([['/home:10', 10], ['/dev/md0:20', 20], ['/home:1000000', 750],
            [null, 750], ['bad:2', 750], ['/home:0', 750]] as [$explicit, $expected]) {
            $users = $this->users(['IOReadIOPS' => $explicit]); $policy = $this->policy();
            $this->assertSame(['fixture' => $expected], \pmssDynamicIopsReadCaps($users, $policy, $this->allocate($users, $policy)));
        }
    }

    public function testFloorAndTierCeilingAreAppliedBeforeExplicitMinimum(): void
    {
        foreach ([[[], 1.0, 20], [['resourceIOPSReadMin' => 30], 1.0, 30],
            [['resourceIOPSReadMax' => 20], 500.0, 20],
            [['resourceIOPSReadMax' => 8], 1.0, 8], [['IOReadIOPS' => '/home:5'], 1.0, 5]] as [$source, $capacity, $expected]) {
            $users = $this->users($source); $policy = $this->policy();
            $this->assertSame(['fixture' => $expected], \pmssDynamicIopsReadCaps($users, $policy, $this->allocate($users, $policy, 80, $capacity)));
        }
    }

    public function testOnlyComputedQuotaVariantsAreSelectable(): void
    {
        $users = $this->users(); $users['large'] = $this->users(['quota' => 32000])['fixture'];
        foreach ([1.0, 0.5] as $exponent) {
            $policy = $this->policy(['quotaExponent' => $exponent]); $result = $this->allocate($users, $policy);
            $label = $exponent === 1.0 ? '1.0' : '0.5';
            $this->assertSame(array_column($result['variants'][$label]['users'], 'would_be'),
                array_values(\pmssDynamicIopsReadCaps($users, $policy, $result)));
        }
    }

    public function testInvalidSettingsAndFailedAllocationCannotProduceReadCaps(): void
    {
        foreach ([['curbStartIowait' => 80], ['curbFullIowait' => 50], ['curbFullIowait' => 101],
            ['curbStartIowait' => -1], ['curbMaxCut' => -0.1], ['curbMaxCut' => 1.1], ['curbMaxCut' => INF],
            ['curbFullIowait' => []], ['quotaExponent' => 0.75], ['quotaExponent' => null]] as $settings) {
            $policy = $this->policy($settings);
            $this->assertSame(null, \pmssDynamicIopsSettings($policy));
            $this->assertSame(null, \pmssDynamicIopsReadCaps($this->users(), $policy, null));
        }
        foreach ([[null, 15], [0.0, 15], [500.0, null]] as [$capacity, $psi]) {
            $users = $this->users(['IOReadIOPS' => '/home:1000000']); $policy = $this->policy();
            $this->assertSame(null, \pmssDynamicIopsReadCaps($users, $policy, $this->allocate($users, $policy, 80, $capacity, $psi)));
        }
        foreach ([null, 0, -1, [], INF] as $quota) {
            $users = $this->users(['quota' => $quota]); $policy = $this->policy();
            $this->assertSame(null, \pmssDynamicIopsReadCaps($users, $policy, $this->allocate($users, $policy)));
        }
    }

    public function testIncompleteOrInvalidCapMapsNeverYieldPartialEnforcement(): void
    {
        $users = $this->users(); $policy = $this->policy();
        foreach ([null, 0, -1, 1.5, '50'] as $cap) {
            $result = $this->allocate($users, $policy);
            $result['variants']['1.0']['users']['fixture']['would_be'] = $cap;
            $this->assertSame(null, \pmssDynamicIopsReadCaps($users, $policy, $result));
        }
        $users['absent'] = $users['fixture'];
        $result = $this->allocate($users, $policy);
        unset($result['variants']['1.0']['users']['absent']);
        $this->assertSame(null, \pmssDynamicIopsReadCaps($users, $policy, $result));
    }
}
