<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/DynamicIopsEnforceFixture.php';
require_once __DIR__.'/../../cgroup/dynamicIopsPressure.php';

/** Exercise enforced caps through the actual cron and writer without real sysfs. */
class DynamicIopsEnforceCycleTest extends TestCase
{
    use DynamicIopsEnforceFixture;

    public function testFirstSampleAndHistoryHoleRestoreReadCapsAfterBoot(): void
    {
        $now = 1800000000; $samples = [];
        for ($n = 0; $n < 12; $n++) $samples[] = ['time' => $now - 300 * $n,
            'psiFullAvg300' => 0, 'cpuIowaitPct' => 85];
        $holed = $samples; unset($holed[2]);
        $readPath = '/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.throttle.read_iops_device';
        foreach ([[[$samples[0]], true], [$holed, true], [array_slice($samples, 1), false]] as [$history, $applies]) {
            // Feed the real sampler result into the existing memory-only cron/writer fixture.
            $pressure = \pmssDynamicIopsPressure($history, $now);
            // Idle multiplier 10 and 25% curb on the measured SSD base or the NVMe pool minimum.
            foreach (['ssd' => 7500, 'nvme' => 75000] as $media => $expected) {
                $row = $this->enforceCycle(['media' => $media, 'capacity' => 1000.0,
                    'pressure' => $pressure, 'kernel' => [$readPath => '']]);
                $this->pmssAssertArraySubsetSame(['fallback' => $applies ? null : 'missing-pressure',
                    'read_action' => $applies ? 'apply' : 'keep-kernel',
                    'read_caps' => $applies ? ['fixture' => $expected] : null], $row['logs']['PMSS_DYNAMIC_IOPS_LOG'][0]);
                $this->assertSame($applies ? '8:0 '.$expected : '', $row['kernel'][$readPath]);
            }
        }
    }

    public function testVirtioSsdTierChangesBothPoolAndSteering(): void
    {
        $options = ['media' => 'hdd', 'capacity' => 100.0, 'pressure' => ['blend' => 15.0, 'latency_ms' => 0.5]];
        foreach (['/dev/vda' => 'M1000-SSD', '/dev/vdaa2' => 'M10G-SSD'] as $device => $tier) {
            $row = $this->enforceCycle($options + ['device' => $device,
                'fleet' => ['tier' => $tier, 'ts' => 1800000000 - 259200, 'groupIopingMs' => 0.24]]);
            $record = $row['logs']['PMSS_DYNAMIC_IOPS_LOG'][0];
            $this->assertSame(['ssd', 'latency', 500, '8:0 1100'],
                [$record['pressure']['media'], $record['steer'], (int) $record['host_read_iops'], $row['writes'][0][1]]);
            $this->assertFalse(isset($record['probe']));
        }
        // A virtual disk gets SSD steering even on an NVMe plan. No raw namespace or latency is implied.
        $guest = ['device' => '/dev/vdb1', 'capacity' => 100.0, 'fleet' => ['tier' => 'M1000-NVMe', 'ts' => 1800000000]];
        $row = $this->enforceCycle($guest + ['pressure' => ['blend' => 15]]);
        $record = $row['logs']['PMSS_DYNAMIC_IOPS_LOG'][0];
        $this->assertSame(['fleet-tier', 'pressure', '8:0 1000'],
            [$record['pressure']['media_source'], $record['steer'], $row['writes'][0][1]]);
        $missing = $this->enforceCycle($guest + ['pressure' => ['blend' => null]]);
        $this->assertSame('missing-pressure', $missing['logs']['PMSS_DYNAMIC_IOPS_LOG'][0]['fallback']);
        $this->assertSame([], $missing['writes']);
    }

    public function testAmbiguousTierOrNonVirtioKeepsRotationalProbe(): void
    {
        $ssd = ['tier' => 'M1000-SSD', 'ts' => 1800000000];
        foreach ([['/dev/sda', $ssd], ['/dev/md0', $ssd], ['/dev/dm-0', $ssd], ["/dev/vda\n", $ssd],
            ['/dev/vda', null], ['/dev/vda', ['tier' => 'M1000'] + $ssd], ['/dev/vda', ['tier' => 'other-SSD'] + $ssd],
            ['/dev/vda', ['ts' => 1799740799] + $ssd], ['/dev/vda', ['ts' => 1800000001] + $ssd],
            ['/dev/vda', ['ts' => '1800000000'] + $ssd]] as [$device, $fleet]) {
            $row = $this->enforceCycle(['device' => $device, 'fleet' => $fleet, 'media' => 'hdd', 'capacity' => 100.0]);
            $record = $row['logs']['PMSS_DYNAMIC_IOPS_LOG'][0];
            $this->assertSame(['hdd', 'probe', 200], [$record['pressure']['media'], $record['steer'], (int) $record['host_read_iops']]);
        }
    }

    public function testMdAndPlainHostsReachGuardedWriterAndPrivateAudit(): void
    {
        foreach ([false, true] as $md) {
            $row = $this->enforceCycle(['md' => $md]);
            $this->assertSame([1, '8:0 1900'], [count($row['writes']), $row['writes'][0][1]]);
            $this->pmssAssertArraySubsetSame(['mode' => 'enforce', 'md_enforcement_excluded' => false,
                'read_action' => 'apply', 'read_caps' => ['fixture' => 1900]], $row['logs']['PMSS_DYNAMIC_IOPS_LOG'][0]);
            $this->pmssAssertArraySubsetSame(['source' => 'dynamic-iops', 'old' => 123,
                'new' => 1900, 'control' => 'read_iops'], $row['logs']['PMSS_CGROUP_APPLY_LOG'][0]);
        }
    }

    public function testNvmePoolFloorReachesTheWriterButNeverTheOffModeDerivedCap(): void
    {
        $options = ['media' => 'nvme', 'source' => ['quota' => 1000, 'IOWeight' => 100]];
        // At the busy multiplier and full curb the pool is 10,000 x 2 x 0.75.
        $enforced = $this->enforceCycle($options);
        $this->assertSame('8:0 15000', $enforced['writes'][0][1]);
        $off = $this->enforceCycle($options + ['mode' => 'off', 'capacity' => null, 'kernel' => $enforced['kernel']]);
        $this->assertSame('8:0 750', $off['writes'][0][1]);
    }

    public function testFallbackKeepsKernelReadCapsAndContinuesLegacyWriteCaps(): void
    {
        foreach ([['capacity' => null], ['capacity' => 0.0], ['capacity' => PHP_FLOAT_MAX],
            ['badConfig' => true], ['media' => 'ssd', 'pressure' => ['blend' => null]],
            ['source' => ['quota' => null, 'IOReadIOPS' => '/home:1000000', 'IOWriteIOPS' => '/home:60']]] as $options) {
            $row = $this->enforceCycle($options);
            $readPath = '/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.throttle.read_iops_device';
            $this->assertSame('8:0 123', $row['kernel'][$readPath]);
            foreach ($row['writes'] as $write) $this->assertStringContainsString('write_iops_device', $write[0]);
            $this->pmssAssertArraySubsetSame(['read_action' => 'keep-kernel', 'read_caps' => null], $row['logs']['PMSS_DYNAMIC_IOPS_LOG'][0]);
            $this->pmssAssertMessagesContain($row['messages'], 'read_action=keep-kernel fallback=');
        }
    }

    public function testInvalidPolicyOrFailedLogCannotReleaseReadCaps(): void
    {
        foreach ([['settings' => ['quotaExponent' => 0.7]], ['settings' => ['curbMaxCut' => 2]],
            ['logFailure' => true], ['throw' => true]] as $options) {
            $row = $this->enforceCycle($options);
            $this->assertSame([], $row['writes']);
            $this->pmssAssertMessagesContain($row['messages'], 'keeping kernel read caps');
            $this->assertStringContainsString('errors=1', end($row['messages']));
        }
    }

    public function testDryRunFlagAndEnvironmentWriteNeitherCapsNorLogs(): void
    {
        foreach ([[[], ['--dry-run']], [['envDryRun' => '1'], []]] as [$options, $args]) {
            $row = $this->enforceCycle($options, $args);
            $this->pmssAssertArraySubsetSame(['writes' => [], 'logs' => []], $row);
            $this->assertStringContainsString('8:0 1900', $row['output']);
        }
    }

    public function testOffRestoresLegacyValueAndAuditSource(): void
    {
        $enforced = $this->enforceCycle();
        $rolledBack = $this->enforceCycle(['mode' => 'off', 'kernel' => $enforced['kernel']]);
        $this->assertSame([1, '8:0 1000000', 'cgroupIopsLimitApply.php', false],
            [count($rolledBack['writes']), $rolledBack['writes'][0][1],
                $rolledBack['logs']['PMSS_CGROUP_APPLY_LOG'][0]['source'], isset($rolledBack['logs']['PMSS_DYNAMIC_IOPS_LOG'])]);
    }

    public function testOffClearsDynamicCapWhereNoLegacyCapApplies(): void
    {
        $source = ['quota' => 1000, 'IOWeight' => 100, 'IOWriteIOPS' => '/home:90'];
        $enforced = $this->enforceCycle(['md' => true, 'source' => $source]);
        $readPath = '/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.throttle.read_iops_device';
        $this->assertSame('8:0 1900', $enforced['kernel'][$readPath]);
        $off = $this->enforceCycle(['md' => true, 'source' => $source, 'mode' => 'off', 'kernel' => $enforced['kernel']]);
        $this->assertSame([[$readPath, '8:0 0']], $off['writes']);
        $this->pmssAssertArraySubsetSame(['source' => 'dynamic-iops-off', 'old' => 1900, 'new' => 0], $off['logs']['PMSS_CGROUP_APPLY_LOG'][0]);
        $again = $this->enforceCycle(['md' => true, 'source' => $source, 'mode' => 'off', 'kernel' => [$readPath => '']]);
        $this->assertSame([], $again['writes']);
    }

    public function testRemovedShadowModeEnforces(): void
    {
        $row = $this->enforceCycle(['mode' => 'shadow']);
        $this->assertSame(['8:0 1900', 'enforce'], [$row['writes'][0][1], $row['logs']['PMSS_DYNAMIC_IOPS_LOG'][0]['mode']]);
    }

    public function testRepeatedEnforcementIsIdempotent(): void
    {
        $first = $this->enforceCycle();
        $next = $this->enforceCycle(['kernel' => $first['kernel']]);
        $this->assertSame([[], false, 1],
            [$next['writes'], isset($next['logs']['PMSS_CGROUP_APPLY_LOG']), count($next['logs']['PMSS_DYNAMIC_IOPS_LOG'])]);
    }
}
