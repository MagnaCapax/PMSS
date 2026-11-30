<?php
/** Lock resource acquisition and billing projection snapshots using private cgroup files. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/resources/metrics.php';

class ResourceAcquisitionCharacterizationTest extends TestCase
{
    /** Exercise scripts/lib/resources/v1.php and scripts/lib/resources/counters.php via existing entrypoints. */
    public function testIoSelectionAndBothProjectionOrders(): void
    {
        $bfq = ['io_bytes_read' => 100, 'io_bytes_write' => 200, 'io_source' => 'bfq',
            'io_scope' => 'recursive', 'io_ops_read' => 10, 'io_ops_write' => 20];
        $throttle = ['io_bytes_read' => 300, 'io_bytes_write' => 400, 'io_source' => 'throttle',
            'io_scope' => 'recursive', 'io_ops_read' => 30, 'io_ops_write' => 40];
        $zero = ['io_bytes_read' => 0, 'io_bytes_write' => 0, 'io_source' => 'bfq',
            'io_scope' => 'recursive', 'io_ops_read' => 0, 'io_ops_write' => 0];
        // Bytes choose the family; absent ops keep telemetry partial and billing empty.
        foreach ([
            [[100, 200], [10, 20], [300, 400], [30, 40], $bfq],
            [[0, 0], [0, 0], [300, 400], [30, 40], $throttle],
            [null, null, [300, 400], [30, 40], $throttle],
            [[0, 0], [0, 0], [0, 0], [0, 0], $zero],
            [[0, 0], [0, 0], null, null, $zero],
            [null, null, null, null, []],
            [[100, 200], null, [300, 400], [30, 40], array_slice($bfq, 0, 4)],
            [[100, 0], [10, 0], [300, 400], [30, 40],
                ['io_bytes_read' => 100, 'io_bytes_write' => 400, 'io_source' => 'bfq-read-throttle-write',
                    'io_scope' => 'recursive', 'io_ops_read' => 10, 'io_ops_write' => 40]],
            [[100, 0], [10, 0], [300, 400], null,
                ['io_bytes_read' => 100, 'io_bytes_write' => 0, 'io_source' => 'bfq',
                    'io_scope' => 'recursive', 'io_ops_read' => 10, 'io_ops_write' => 0]],
        ] as [$bfqBytes, $bfqOps, $throttleBytes, $throttleOps, $expected]) {
            $root = $this->pmssMakeTempDir('pmss-acquisition-', 0700);
            foreach (['bfq' => [$bfqBytes, $bfqOps], 'throttle' => [$throttleBytes, $throttleOps]] as $family => $pairs) {
                foreach (['io_service_bytes_recursive', 'io_serviced_recursive'] as $index => $file) {
                    if ($pairs[$index] === null) continue;
                    $this->pmssWriteFile($root.'/blkio/user.slice/user-1234.slice/blkio.'.$family.'.'.$file,
                        '8:0 Read '.$pairs[$index][0]."\n8:0 Write ".$pairs[$index][1]."\n");
                }
            }
            $this->assertSame($expected, \pmssResourceV1ReadMetrics(1234, $root, []));
            $billing = isset($expected['io_ops_read']) ? [
                'io_read' => $expected['io_bytes_read'], 'io_write' => $expected['io_bytes_write'],
                'io_read_ops' => $expected['io_ops_read'], 'io_write_ops' => $expected['io_ops_write'],
                'io_source' => $expected['io_source'], 'io_scope' => $expected['io_scope'],
            ] : null;
            $this->assertSame($billing, \pmssResourceLogReadCountersV1(1234, $root));
            unset($expected['io_source'], $expected['io_scope']);
            $this->assertSame($expected, \pmssUserMetricsCollect(1234, $root));
        }
    }

    /** Lock scripts/lib/resources/v1Counters.php and scripts/lib/resources/v1Devices.php semantics.
     * Billing snapshots also cover scripts/lib/resources/v1Billing.php.
     */
    public function testScalarStatAndDeviceBoundariesKeepIndependentResults(): void
    {
        $root = $this->pmssWriteFiles($this->pmssMakeTempDir('pmss-acquisition-', 0700), [
            'cpuacct/user.slice/user-1234.slice/cpuacct.usage' => "17\n",
            'memory/user.slice/user-1234.slice/memory.usage_in_bytes' => "0\n",
            'memory/user.slice/user-1234.slice/memory.stat' => "rss 7\ntotal_rss 0\ncache 8\ntotal_cache 0\n",
            'pids/user.slice/user-1234.slice/pids.current' => "2\n",
            'counter' => (string) PHP_INT_MAX,
            'stat' => "rss invalid\nrss 7\nrss 9\ncache ".PHP_INT_MAX."\ncache 8\n",
        ]);
        $this->assertSame(null, \pmssResourceLogReadSysfsCounter($root.'/counter'));
        $this->assertSame(['rss' => 7], \pmssResourceLogReadMemoryStatFields($root.'/stat', ['rss', 'cache']));
        $this->assertSame(7, \pmssResourceLogReadMemoryStatField($root.'/stat', 'rss'));
        foreach (['008:016' => '8:16', '0:0' => '0:0', '8:-1' => null, 'invalid' => null,
            PHP_INT_MAX.'0:1' => null] as $input => $expected) {
            $this->assertSame($expected, \pmssResourceLogDeviceKey($input));
        }
        $this->assertSame(['cpu_nsec' => 17, 'memory' => 0, 'tasks' => 2,
            'memory_anon' => 0, 'memory_file' => 0], \pmssResourceLogReadCountersV1(1234, $root));
    }

    /** scripts/lib/resources/v1Blkio.php retains device scoping and custom byte-file selectors. */
    public function testCustomBlkioFilesKeepFallbackAndDeviceSelection(): void
    {
        $root = $this->pmssWriteFiles($this->pmssMakeTempDir('pmss-acquisition-', 0700), [
            'first' => "8:0 Read 0\n8:0 Write 0\n8:1 Read 900\n",
            'second' => "8:0 Read 3\n8:0 Write 4\n",
        ]).'/';
        $this->assertSame(['read' => 900, 'write' => 0, 'source' => 'bfq'],
            \pmssResourceLogReadBlkioBytesWithSource($root, 'first', 'second'));
        $this->assertSame(['read' => 3, 'write' => 4, 'source' => 'throttle'],
            \pmssResourceLogReadBlkioBytesWithSource($root, 'first', 'second', ['8:0' => true]));
        $this->assertSame(null, \pmssResourceLogReadBlkioReadWrite($root.'first', ['8:2' => true]));
    }
}
