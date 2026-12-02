<?php
/** Lock quota and cgroup payloads across the statistics acquisition modules. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/pmssStats.php';

class StatsProbeCharacterizationTest extends TestCase
{
    public function testQuotaMissingEmptyAndUnrecognizedRowsKeepTheirShape(): void
    {
        // scripts/lib/stats/collect.php retains the quota.php include surface.
        $home = $this->pmssMakeTempDir('pmss-stats-quota-lock-');
        $expected = ['path' => $home.'/.quota', 'raw' => '', 'used_text' => 'n/a',
            'soft_text' => 'n/a', 'hard_text' => 'n/a', 'used_bytes' => null,
            'soft_bytes' => null, 'hard_bytes' => null];
        $this->assertSame($expected, \pmssStatsReadQuotaSnapshot($home.'/'));
        foreach (['', " \n", 'unrecognized snapshot'] as $raw) {
            $this->pmssWriteFile($home.'/.quota', $raw);
            $expected['raw'] = trim($raw) === '' ? '' : $raw;
            $this->assertSame($expected, \pmssStatsReadQuotaSnapshot($home));
        }
    }

    public function testQuotaExplicitPathSelectsFirstDeviceRow(): void
    {
        $home = $this->pmssMakeTempDir('pmss-stats-quota-rows-');
        $raw = "Filesystem blocks quota limit\n/dev/md0 1G 2G 3G\n/dev/md1 4G 5G 6G\n";
        $path = $this->pmssWriteFile($home.'/snapshot', $raw);
        $quota = \pmssStatsReadQuotaSnapshot('/unused', $path);
        $this->pmssAssertArraySubsetSame(['path' => $path, 'raw' => $raw,
            'used_text' => '1G', 'soft_text' => '2G', 'hard_text' => '3G'], $quota);
        foreach (['used' => 1, 'soft' => 2, 'hard' => 3] as $key => $gib) {
            $this->assertEquals($gib * 1073741824, $quota[$key.'_bytes']);
        }
    }

    public function testCgroupMissingPathKeepsNullableAndZeroDefaults(): void
    {
        // scripts/lib/stats/cgroup.php preserves the existing optional v2 fallback.
        foreach (['', $this->pmssMakeTempDir('pmss-stats-missing-').'/absent'] as $path) {
            $this->assertSame(['memory_current' => null, 'memory_limit' => null,
                'pids_current' => null, 'cpu_usage_usec' => null, 'io_read_bytes' => 0,
                'io_write_bytes' => 0, 'io_pressure_avg10' => null], \pmssStatsReadCgroupStats($path));
        }
    }

    public function testCgroupProbePayloadPreservesCountersAndPressure(): void
    {
        $root = $this->pmssMakeTempDir('pmss-stats-cgroup-lock-');
        $this->pmssWriteFiles($root, [
            'slice/memory.current' => "128\n", 'slice/memory.max' => "max\n",
            'slice/pids.current' => "0\n", 'slice/cpu.stat' => "usage_usec 10\nusage_usec 20\n",
            'slice/io.stat' => "8:0 rbytes=3 wbytes=5\n8:1 wbytes=7 rbytes=11\ninvalid\n",
            'io.pressure' => "some avg10=1.5 avg60=0.0 total=1\n",
        ]);
        $this->assertSame(['memory_current' => 128, 'memory_limit' => 'max',
            'pids_current' => 0, 'cpu_usage_usec' => 20, 'io_read_bytes' => 14,
            'io_write_bytes' => 12, 'io_pressure_avg10' => 1.5], \pmssStatsReadCgroupStats($root.'/slice'));
    }

    public function testCgroupScalarBoundariesKeepHistoricalConversions(): void
    {
        $root = $this->pmssMakeTempDir('pmss-stats-cgroup-values-');
        foreach ([['0', 0, 0], [' 12 ', 12, 12], ['max', null, 'max'], ['', null, null],
            ['-1', null, null], ["1\0", null, 1]] as [$raw, $number, $limit]) {
            $this->pmssWriteFiles($root, ['slice/memory.current' => $raw, 'slice/memory.max' => $raw,
                'slice/pids.current' => $raw, 'io.pressure' => '']);
            $stats = \pmssStatsReadCgroupStats($root.'/slice');
            $this->assertSame($number, $stats['memory_current']);
            $this->assertSame($number, $stats['pids_current']);
            $this->assertSame($limit, $stats['memory_limit']);
        }
    }
}
