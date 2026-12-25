<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../cgroup/dynamicIopsShadow.php';

/** Hermetic shadow allocation coverage; never invokes a live cron or controller. */
class DynamicIopsShadowTest extends TestCase
{
    /** Independent baseline; scenarios copy it before mutating individual accounts. */
    private const USERS = ['small' => ['source' => ['quota' => 1000, 'IOWeight' => 100, 'resourceIOPSReadMax' => 100000], 'weight' => 100],
        'large' => ['source' => ['quota' => 32000, 'IOWeight' => 100, 'resourceIOPSReadMax' => 100000], 'weight' => 100]];

    private function allocate(array $users, $blend = 15.0, array $policy = [], ?float $passive = 3300.0): array
    {
        return \pmssDynamicIopsAllocate($users, $policy, ['blend' => $blend], $passive, null, 'hdd', true);
    }

    /** Freeze complete payload bytes, including types and field order, before restructuring. */
    public function testAllocationPayloadCharacterization(): void
    {
        $source = ['quota' => 1000, 'IOWeight' => 100, 'resourceIOPSReadMax' => 100000];
        $row = ['quota' => 1000.0, 'weight' => 100, 'share' => 1.0, 'floor' => 15,
            'ceiling' => 100000, 'explicit' => false, 'legacy' => 2000, 'proposed' => 2000];
        // Expected variant facts are literals, independent of the allocation implementation.
        foreach ([
            'ordinary' => [],
            'explicit-zero' => ['source' => ['IOReadIOPS' => 0],
                'row' => ['explicit' => true, 'legacy' => null, 'proposed' => null]],
            'missing-pressure' => ['pressure' => null, 'fallback' => 'missing-pressure'],
            'invalid-quota' => ['source' => ['quota' => null], 'row' => ['quota' => null],
                'fallback' => 'missing-quota-or-weight'],
            'invalid-weight' => ['weight' => 0, 'row' => ['quota' => null, 'weight' => 0, 'share' => 0.0],
                'fallback' => 'missing-quota-or-weight', 'lift' => 15.0, 'charged' => 1996.25],
            'missing-capacity' => ['passive' => null, 'fallback' => 'missing-ceiling',
                'row' => ['legacy' => 200, 'proposed' => 200], 'lift' => 15.0, 'charged' => 0.0],
            'stale-capacity' => ['passive' => null, 'legacyPassive' => 5000.0, 'fallback' => 'missing-ceiling',
                'row' => ['legacy' => 10000, 'proposed' => 10000], 'lift' => 15.0, 'charged' => 0.0],
            'disabled-legacy' => ['allowed' => false, 'row' => ['legacy' => null]],
        ] as $label => $case) {
            $pressure = ['blend' => array_key_exists('pressure', $case) ? $case['pressure'] : 15.0];
            $passive = array_key_exists('passive', $case) ? $case['passive'] : 1000.0;
            $pool = $passive === null ? 0.0 : 2000.0;
            $expected = ['pressure' => $pressure, 'passive_read_iops' => $passive,
                'benchmark_read_iops' => null, 'host_read_iops' => $passive ?? 0.0,
                'multiplier' => 2.0, 'steer' => 'pressure', 'pool' => $pool, 'fallback' => $case['fallback'] ?? null, 'variants' => []];
            foreach (['1.0' => 1.0, '0.5' => 0.5] as $variant => $alpha) {
                $expectedRow = array_replace($row, $case['row'] ?? []);
                $expectedRow['would_be'] = isset($case['fallback']) ? null : 2000;
                $expected['variants'][$variant] = ['alpha' => $alpha, 'floor_lift' => $case['lift'] ?? 0.0,
                    'charged_pool' => $case['charged'] ?? $pool, 'users' => ['account' => $expectedRow],
                    'would_be_floor_lift' => $case['lift'] ?? 0.0, 'would_be_charged_pool' => $case['charged'] ?? $pool];
            }
            $expected += ['iowait_blend' => null, 'curb_factor' => 1.0, 'pool_uncurbed' => $pool];
            $actual = \pmssDynamicIopsAllocate(['account' => [
                'source' => array_replace($source, $case['source'] ?? []), 'weight' => $case['weight'] ?? 100,
            ]], [], $pressure, $passive, null, 'hdd', $case['allowed'] ?? true, $case['legacyPassive'] ?? null);
            $this->assertSame(json_encode($expected, JSON_PRESERVE_ZERO_FRACTION),
                json_encode($actual, JSON_PRESERVE_ZERO_FRACTION), $label);
        }
    }

    public function testSettingsRejectUnsafeTypesAndRanges(): void
    {
        $this->assertSame('enforce', \pmssDynamicIopsSettings([])['mode']);
        $this->assertEquals(15, \pmssDynamicIopsSettings([])['floor']);
        // Shadow mode was removed: a stale host setting enforces.
        $this->assertSame('enforce', \pmssDynamicIopsSettings(['cgroup' => ['dynamicIops' => ['mode' => 'shadow']]])['mode']);
        foreach ([['mode' => 'invalid'], ['mode' => true], ['floor' => 0], ['floorCharge' => 1.1],
            ['idlePressure' => 15], ['busyPressure' => 101], ['busyMultiplier' => 1], ['idleMultiplier' => INF],
            ['floor' => []], ['idleMultiplier' => 1], ['idleMultiplier' => 101]] as $settings) {
            $this->assertSame(null, \pmssDynamicIopsSettings(['cgroup' => ['dynamicIops' => $settings]]));
        }
        $this->assertSame(null, \pmssDynamicIopsSettings(['cgroup' => ['dynamicIops' => 'shadow']]));
        $this->assertTrue(\pmssDynamicIopsShadowCycle([], ['cgroup' => ['dynamicIops' => ['mode' => 'off']]]));
        $this->assertFalse(\pmssDynamicIopsShadowCycle([], ['cgroup' => ['dynamicIops' => ['floor' => 0]]]));
        $this->assertSame('enforce', \pmssDynamicIopsSettings(['cgroup' => ['dynamicIops' => ['mode' => 'enforce']]])['mode']);
    }

    public function testPressureUsesCompleteWindowsAndRequiresNewestEvidence(): void
    {
        $now = 1800000000; $samples = [];
        for ($n = 0; $n < 12; $n++) $samples[] = ['time' => $now - $n * 300,
            'psiFullAvg300' => $n === 0 ? 12 : 0, 'psiMemFullAvg300' => 3, 'psiCpuFullAvg300' => null];
        $result = \pmssDynamicIopsPressure(array_reverse($samples), $now);
        $this->assertEquals([5 => 12, 15 => 4, 60 => 1], $result['io']);
        $this->assertEquals(161 / 17, $result['blend']);
        $this->assertEquals(3, $result['memory'][60]);
        $this->assertSame(null, $result['cpu'][5]);
        foreach ([[], array_slice($samples, 1),
            [['time' => $now + 1]], [['time' => $now - 3600]], [['time' => (string) $now]]] as $bad) {
            $this->assertSame(null, \pmssDynamicIopsPressure($bad, $now)['blend']);
        }
        // Duplicates still fill only one bucket, but that complete five-minute window is enough.
        $duplicates = \pmssDynamicIopsPressure(array_fill(0, 12, $samples[0]), $now);
        $this->assertSame([5 => 12.0, 15 => null, 60 => null], $duplicates['io']);
        $this->assertSame(12.0, $duplicates['blend']);
        // A gap invalidates only windows reaching it, including a missing final bucket.
        foreach ([1 => [5 => 12.0, 15 => null, 60 => null], 3 => [5 => 12.0, 15 => 4.0, 60 => null], 11 => [5 => 12.0, 15 => 4.0, 60 => null]] as $bucket => $expected) {
            $bad = $samples; unset($bad[$bucket]);
            $this->assertSame($expected, \pmssDynamicIopsPressure($bad, $now)['io']);
        }
        foreach ([101, -1, NAN, INF, [], null] as $value) {
            $samples[0]['psiFullAvg300'] = $value;
            $this->assertSame(null, \pmssDynamicIopsPressure($samples, $now)['blend']);
        }
    }

    public function testBothBlendsRenormaliseDuringWarmupAndAfterEveryHistoricalGap(): void
    {
        $now = 1800000000; $samples = [];
        for ($n = 0; $n < 12; $n++) $samples[] = ['time' => $now - 300 * $n,
            'psiFullAvg300' => $n === 0 ? 12 : 0, 'cpuIowaitPct' => $n === 0 ? 60 : 0];
        // At three samples the 15-minute window joins; the hour joins only at twelve.
        for ($count = 1; $count <= 12; $count++) {
            $expected = $count < 3 ? 12.0 : ($count < 12 ? 10.0 : 161 / 17);
            $wait = $count < 3 ? 60.0 : ($count < 12 ? 50.0 : 805 / 17);
            $result = \pmssDynamicIopsPressure(array_slice($samples, 0, $count), $now);
            $this->pmssAssertArraySubsetSame(['blend' => $expected, 'iowait_blend' => $wait], $result);
            $this->assertSame([5 => 12.0, 15 => $count < 3 ? null : 4.0,
                60 => $count < 12 ? null : 1.0], $result['io']);
        }
        // Older samples beyond a hole cannot complete a window or dilute the newest evidence.
        for ($missing = 0; $missing < 12; $missing++) {
            $holed = $samples; unset($holed[$missing]);
            $result = \pmssDynamicIopsPressure(array_reverse($holed), $now);
            $this->pmssAssertArraySubsetSame([
                'blend' => $missing === 0 ? null : ($missing < 3 ? 12.0 : 10.0),
                'iowait_blend' => $missing === 0 ? null : ($missing < 3 ? 60.0 : 50.0),
            ], $result);
        }
    }

    public function testBlendInputsValidateIndependentlyAndDoNotReuseOlderNewestBucketValues(): void
    {
        $now = 1800000000;
        foreach (['psiFullAvg300' => 'blend', 'cpuIowaitPct' => 'iowait_blend'] as $field => $blend) {
            foreach ([null, -1, 101, INF, NAN, [], true, 'bad'] as $bad) {
                $samples = [['time' => $now - 1, 'psiFullAvg300' => 0, 'cpuIowaitPct' => 0],
                    ['time' => $now, 'psiFullAvg300' => 0, 'cpuIowaitPct' => 0]];
                $samples[1][$field] = $bad;
                foreach ([$samples, array_reverse($samples)] as $ordered) {
                    $result = \pmssDynamicIopsPressure($ordered, $now);
                    $this->assertSame(null, $result[$blend]);
                    $this->assertSame(0.0, $result[$blend === 'blend' ? 'iowait_blend' : 'blend']);
                }
            }
        }
        foreach ([0, 100] as $value) {
            $sample = ['time' => $now - 299, 'psiFullAvg300' => $value, 'cpuIowaitPct' => $value];
            $this->pmssAssertArraySubsetSame(['blend' => (float) $value, 'iowait_blend' => (float) $value],
                \pmssDynamicIopsPressure([$sample], $now));
            $sample['time'] = $now - 300;
            $this->pmssAssertArraySubsetSame(['blend' => null, 'iowait_blend' => null],
                \pmssDynamicIopsPressure([$sample], $now));
        }
    }

    public function testQuotaFairnessPoolAndMonotonicPressureResponse(): void
    {
        $previous = null;
        foreach ([0, 5, 7.5, 10, 12.5, 15, 100] as $pressure) {
            $result = $this->allocate(self::USERS, $pressure);
            $rows = $result['variants']['1.0']['users'];
            $this->assertEquals(32, $rows['large']['share'] / $rows['small']['share']);
            $this->assertTrue(abs(array_sum(array_column($rows, 'proposed')) - $result['pool']) <= $result['pool'] * 0.05);
            if ($previous !== null) foreach ($rows as $user => $row) $this->assertTrue($row['proposed'] <= $previous[$user]['proposed']);
            $previous = $rows;
        }
        $this->assertEquals(200, $previous['small']['proposed']);
        $this->assertEquals(6400, $previous['large']['proposed']);
        $half = $result['variants']['0.5']['users'];
        $this->assertEquals(sqrt(32), $half['large']['share'] / $half['small']['share']);
        $users = self::USERS; $users['small']['weight'] = 400;
        $this->assertTrue($this->allocate($users)['variants']['1.0']['users']['small']['share'] > $rows['small']['share']);
    }

    public function testCapsRoundUpToTheTensTheKernelDelivers(): void
    {
        foreach ([[15, 20], [20, 20], [21, 30], [22, 30], [99, 100], [155, 160], [1234, 1200]] as [$value, $expected]) {
            $row = ['floor' => 15, 'share' => 1.0, 'ceiling' => null];
            $this->assertSame($expected, \pmssDynamicIopsProposal($row, (float) $value), (string) $value);
        }
        $this->assertSame(25, \pmssDynamicIopsProposal(['floor' => 20, 'share' => 1.0, 'ceiling' => 25], 22.0));
    }

    public function testFloorsCeilingsExplicitLimitsAndFractionalFloorCharge(): void
    {
        $users = self::USERS; $users['small']['source']['resourceIOPSReadMin'] = 1000;
        $result = $this->allocate($users);
        $this->assertEquals(1000, $result['variants']['1.0']['users']['small']['proposed']);
        $this->assertEquals(800, $result['variants']['1.0']['floor_lift']);
        $this->assertEquals(6400, $result['variants']['1.0']['charged_pool']);
        $users['small']['source']['resourceIOPSReadMax'] = 10;
        $this->assertSame(10, $this->allocate($users)['variants']['1.0']['users']['small']['proposed']);
        foreach (['/home:777', '0', '/home:max', '', 0] as $explicit) {
            $users['small']['source']['IOReadIOPS'] = $explicit;
            $row = $this->allocate($users)['variants']['1.0']['users']['small'];
            $this->assertTrue($row['explicit']); $this->assertSame(null, $row['proposed']);
        }
        $this->assertSame([], $this->allocate([])['variants']['1.0']['users']);
    }

    public function testMissingInputsPreserveLegacyProposalsAndRejectOverflow(): void
    {
        foreach ([null, NAN, INF, -1, 101] as $pressure) {
            $result = $this->allocate(self::USERS, $pressure);
            $this->assertSame('missing-pressure', $result['fallback']);
            foreach ($result['variants']['1.0']['users'] as $row) $this->assertSame($row['legacy'], $row['proposed']);
        }
        foreach ([null, 0.0, NAN, INF, -1.0] as $host) $this->assertSame('missing-ceiling', $this->allocate(self::USERS, 15, [], $host)['fallback']);
        foreach ([null, 0, -1, [], INF] as $quota) {
            $users = self::USERS; $users['small']['source']['quota'] = $quota;
            $result = $this->allocate($users);
            $this->assertSame('missing-quota-or-weight', $result['fallback']);
            foreach ($result['variants']['1.0']['users'] as $row) $this->assertSame($row['legacy'], $row['proposed']);
        }
        $this->assertSame(null, \pmssDynamicIopsAllocate(self::USERS, [], [], PHP_FLOAT_MAX, null, null, true));
        $result = \pmssDynamicIopsAllocate(self::USERS, [], ['blend' => 15], 100.0, 3300.0, null, false);
        // Caps never size the pool from a benchmark figure.
        $this->assertEquals(100, $result['host_read_iops']);
        $this->assertSame(null, $result['variants']['1.0']['users']['small']['legacy']);
        $stale = \pmssDynamicIopsAllocate(self::USERS, [], ['blend' => 15], null, null, 'hdd', true, 3300.0);
        $this->assertSame('missing-ceiling', $stale['fallback']);
        $this->assertSame(3300, $stale['variants']['1.0']['users']['small']['proposed']);
    }

    public function testBoundedReadersRejectRedirectedMalformedAndPartialRecords(): void
    {
        $root = $this->pmssMakeTempDir('pmss-dynamic-iops-', 0700); $path = $root.'/history';
        $sample = ['time' => 1800000000, 'psiFullAvg300' => 10];
        $line = '2026-01-01 00:00:00 || '.serialize($sample)."\n";
        $this->pmssWriteFile($path, str_repeat('x', 70000)."\n".$line.'partial');
        $this->assertSame([$sample], iterator_to_array(\pmssDynamicIopsHistory($path), false));
        $this->pmssCreateSymlinkOrSkip($path, $root.'/link');
        $this->assertSame([], \pmssDynamicIopsTailLines($root.'/link'));
        $this->assertSame([], \pmssDynamicIopsTailLines($root));
        $this->assertSame([], \pmssDynamicIopsTailLines($root.'/missing'));
        $this->assertSame([], \pmssDynamicIopsTailLines($path."\0"));
        $base = ['ok' => true, 'device' => '/dev/example', 'test' => 'home-device-randread-4k',
            'run_ts' => gmdate('c', time() - 3600), 'metrics' => ['read_iops' => 4000]];
        foreach ([['ok' => false], ['device' => '/dev/other'], ['test' => 'dev-randread-4k'],
            ['run_ts' => 'invalid'], ['metrics' => ['read_iops' => INF]]] as $bad) {
            $this->pmssWriteFile($path, json_encode(array_replace($base, $bad))."\n");
            $this->assertSame(null, \pmssDynamicIopsBenchmark($path, '/dev/example'));
        }
        $this->pmssWriteFile($path, json_encode($base)."\n".json_encode(array_replace($base, ['metrics' => ['read_iops' => 9000]])));
        $this->assertEquals(4000, \pmssDynamicIopsBenchmark($path, '/dev/example'));
    }
}
