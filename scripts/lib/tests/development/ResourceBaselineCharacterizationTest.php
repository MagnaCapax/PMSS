<?php
/** Lock resource IO baseline transitions, persisted state and legacy typed-value behavior. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/resources/log.php';

class ResourceBaselineCharacterizationTest extends TestCase
{
    /** Exercise scripts/lib/resources/log.php through its existing state-update entrypoint. */
    public function testIdentityAndTypedDecreaseSnapshots(): void
    {
        $base = ['io_read' => 100, 'io_write' => 200, 'io_read_ops' => 10, 'io_write_ops' => 20,
            'cpu_nsec' => 1000, 'io_source' => 'bfq', 'io_scope' => 'recursive'];
        $current = ['memory' => 7, 'tasks' => 2, 'io_read' => 110, 'io_write' => 220,
            'io_read_ops' => 13, 'io_write_ops' => 24, 'cpu_nsec' => 1050,
            'memory_anon' => 0, 'memory_file' => 5, 'io_source' => 'bfq', 'io_scope' => 'recursive'];
        $growth = ['io_read' => 10, 'io_write' => 20, 'io_read_ops' => 3, 'io_write_ops' => 4, 'cpu_nsec' => 50];
        $reset = ['io_read' => 0, 'io_write' => 0, 'io_read_ops' => 0, 'io_write_ops' => 0, 'cpu_nsec' => 50];
        foreach ([
            [$base, $current, $growth],
            [['io_source' => 'throttle'] + $base, $current, $reset],
            [['io_scope' => 'home-recursive'] + $base, $current, $reset],
            [['io_read' => 111] + $base, $current, $reset],
            [['io_write_ops' => 25] + $base, $current, $reset],
            // String baselines participate in deltas but do not trigger the integer-only reset guard.
            [['io_read' => '111'] + $base, $current, ['io_read' => 110] + $growth],
            [['io_read' => 111.0] + $base, $current, ['io_read' => 110] + $growth],
            [['io_read' => null] + $base, $current, ['io_read' => 110] + $growth],
            [$base, ['io_source' => ''] + $current, $reset],
        ] as [$previous, $counters, $expected]) {
            $path = $this->pmssMakeTempDir('pmss-baseline-', 0700).'/state';
            $this->pmssWriteFile($path, (string) json_encode($previous, JSON_PRESERVE_ZERO_FRACTION));
            $result = \pmssResourceLogUpdateState($path, $counters);
            $this->assertSame($expected, $result['delta']);
            $this->assertSame(['memory', 'tasks', 'ts', 'io_read', 'io_write', 'io_read_ops', 'io_write_ops',
                'cpu_nsec', 'memory_anon', 'memory_file', 'io_source', 'io_scope'], array_keys($result['state']));
            $this->assertSame($result['state'], $this->pmssReadJsonArrayFile($path));
            $this->assertSame(array_replace($current, $counters), array_diff_key($result['state'], ['ts' => true]));
        }
    }

    public function testLegacyUnlabelledCountersRetainResetToCurrentValue(): void
    {
        $path = $this->pmssMakeTempDir('pmss-baseline-', 0700).'/state';
        $this->pmssWriteFile($path, '{"io_read":200,"io_write":300,"cpu_nsec":500}');
        $result = \pmssResourceLogUpdateState($path, ['io_read' => 100, 'io_write' => 310, 'cpu_nsec' => 550]);
        $this->assertSame(['io_read' => 100, 'io_write' => 10, 'io_read_ops' => 0,
            'io_write_ops' => 0, 'cpu_nsec' => 50], $result['delta']);
        $this->assertSame(['memory', 'tasks', 'ts', 'io_read', 'io_write', 'io_read_ops',
            'io_write_ops', 'cpu_nsec'], array_keys($result['state']));
    }
}
