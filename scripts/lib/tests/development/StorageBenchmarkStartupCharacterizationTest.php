<?php
/** Lock benchmark mode selection, preparation order, idle evidence and fallback dispatch. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/storageBenchmark.php';
require_once __DIR__.'/StorageBenchmarkStartupFixture.php';

class StorageBenchmarkStartupCharacterizationTest extends TestCase
{
    use StorageBenchmarkStartupFixture;

    private const LOG = '/var/log/pmss/benchmark-storage.jsonl';
    private const BASE = ['timestamp' => 'now', 'label' => null, 'run_id' => 'stamp-616161', 'run_ts' => 'now'];
    private const DEVICE = ['device' => '/dev/fixture0', 'size' => 1048576, 'mode' => 'home-device', 'ok' => true];

    /** Expected observations are independent of the runtime controller's source layout. */
    private function preparation(bool $home, bool $members = false): array
    {
        $trace = [['int', $home ? 'device-runtime' : 'runtime', $home ? 30 : 60, 1, 'positive']];
        if (!$home && $members) $trace[] = ['int', 'device-runtime', 30, 1, 'positive'];
        $trace[] = ['int', 'idle-latency-ms', 100, 0, 'non-negative'];
        $trace[] = ['int', 'idle-util', 85, 0, 'non-negative'];
        if (!$home) {
            $trace[] = ['size', '--size', '500G', 1, 'positive size'];
            if ($members) $trace[] = ['size', '--dd-size', '1G', 1048576, '1 MiB'];
        }
        $trace[] = ['log', self::LOG];
        $trace[] = ['target', '/home', !$home];
        if (!$home) $trace[] = ['command', 'fio'];
        return array_merge($trace, [['clock', 'YmdHis'], ['random', 3], ['clock', 'c']], $home
            ? [['resolve', '/home']]
            : [['field', "stat -f -c %T '/home'", 'filesystem type'],
                ['field', "df -P '/home' | awk 'NR==2 {print \$1}'", 'mount device']]);
    }

    private function idle(bool $home): array
    {
        return ['idle', self::LOG, self::BASE + ($home ? self::DEVICE : []) + ['target_dir' => '/home'], '/home', 100, 85];
    }

    public function testFileModesKeepValidationDiscoverySummaryAndMemberOrder(): void
    {
        foreach ([false, true] as $members) {
            $trace = array_merge($this->preparation(false, $members), [$this->idle(false),
                ['file', '/home', self::LOG, 'now', '', 'stamp-616161', '/dev/fixture0', 'ext4', 2097152, 60],
                ['summary', '/home', self::LOG, '', ['fixture summary']]]);
            if ($members) $trace[] = ['members', self::LOG, 'now', '', 'stamp-616161', 1048576, 30];
            $this->assertSame([[0, "file summary\n", null, $trace]], $this->startupObserve([['args' => $members ? ['--devices'] : []]]));
        }
    }

    public function testMountedModeIgnoresFileOptionsAndRetainsReadOnlyFioJobs(): void
    {
        $trace = array_merge($this->preparation(true), [$this->idle(true), ['command', 'fio'],
            ['fio-jobs', self::LOG, '/dev/fixture0', 1048576, 30, \PMSS_STORAGE_BENCHMARK_HOME_DEVICE_JOBS,
                array_diff_key(self::BASE + self::DEVICE, ['ok' => true]),
                array_fill_keys(['rw', 'bs', 'iodepth', 'numjobs', 'direct', 'readonly', 'runtime'], null), 'fio failed', null]]);
        $output = "/dev/fixture0\thome-device-randread-4k\tread_MB/s=12.50\tread_IOPS=40.0\n"
            ."/dev/fixture0\thome-device-seqread-1M\tread_MB/s=12.50\tread_IOPS=40.0\n";
        $this->assertSame([[0, $output, null, $trace]], $this->startupObserve([[
            'args' => ['--home-device', '--devices', '--runtime=bad', '--size=bad', '--dd-size=bad']]]));
    }

    public function testMountedFallbackValidatesDdAfterIdleAndRecordsUnmeasuredRandomFirst(): void
    {
        $row = array_diff_key(self::BASE + self::DEVICE, ['ok' => true]);
        $trace = array_merge($this->preparation(true), [$this->idle(true), ['command', 'fio'],
            ['size', '--dd-size', '1G', 1048576, '1 MiB'],
            ['append', self::LOG, $row + ['test' => 'home-device-randread-4k', 'ok' => false,
                'measured' => false, 'error' => 'fio unavailable; random read not measured']],
            ['dd', self::LOG, '/dev/fixture0', $row, 'home-device-seqread-dd', 1048576, 1048576,
                "%s\thome-device-seqread-dd\tdd_seqread_MB/s=%s\n", null]]);
        $this->assertSame([[0, "/dev/fixture0\thome-device-randread-4k\tnot measured (fio unavailable)\n", null, $trace]],
            $this->startupObserve([['args' => ['--home-device'], 'fio' => false]]));
    }

    public function testFallbackSizeFailurePrecedesUnmeasuredPublication(): void
    {
        $trace = array_merge($this->preparation(true), [$this->idle(true), ['command', 'fio'],
            ['size', '--dd-size', '1G', 1048576, '1 MiB']]);
        $this->assertSame([[null, '', 'injected failure', $trace]], $this->startupObserve([[
            'args' => ['--home-device'], 'fio' => false, 'fail' => 'size:--dd-size']]));
    }

    public function testCustomOptionsReachTheSelectedModeAndSharedPreflight(): void
    {
        foreach ([false, true] as $home) {
            $args = ['--target=/fixture/target/', '--json=/fixture/log', '--label=fixturelabel',
                '--runtime=17', '--device-runtime=19', '--idle-latency-ms=7', '--idle-util=9'];
            if ($home) $args[] = '--home-device';
            $observed = $this->startupObserve([['args' => $args]]);
            [$rc, , $error, $trace] = $observed[0];
            $events = array_column($trace, null, 0);
            $this->assertSame([0, null], [$rc, $error]);
            $this->assertSame(['target', '/fixture/target/', !$home], $events['target']);
            $base = array_replace(self::BASE, ['label' => 'fixturelabel']);
            $this->assertSame(['idle', '/fixture/log', $base + ($home ? self::DEVICE : [])
                + ['target_dir' => '/fixture/target'], '/fixture/target', 7, 9], $events['idle']);
            $this->assertSame($home ? 19 : 17, $home ? $events['fio-jobs'][4] : $events['file'][9]);
            if ($home) $this->assertSame($observed, $this->startupObserve([['args' => $args,
                'direct' => ['/fixture/target/', '/fixture/log', 'fixturelabel', '1G', false]]]));
        }
    }

    public function testBusyGateStopsBothModesBeforeJobsButOnlyWhenRequested(): void
    {
        foreach ([false, true] as $home) {
            $args = $home ? ['--home-device'] : [];
            $trace = array_merge($this->preparation($home), [$this->idle($home),
                ['stderr', "Busy system (--require-idle): aborting.\n", 2]]);
            $this->assertSame([[2, '', null, $trace]], $this->startupObserve([[
                'args' => array_merge($args, ['--require-idle']), 'idle' => false]]));
            $row = $this->startupObserve([['args' => $args, 'idle' => false]])[0];
            $this->assertSame([0, null], [$row[0], $row[2]]);
        }
    }

    public function testUnavailableDeviceAndMissingFioKeepEarlyFailureShapes(): void
    {
        $device = ['ok' => false, 'error' => 'fixture unavailable'];
        $trace = array_merge($this->preparation(true), [['append', self::LOG,
            self::BASE + $device + ['test' => 'home-device-preflight']], ['stderr', "fixture unavailable\n", 3]]);
        $this->assertSame([[3, '', null, $trace]], $this->startupObserve([['args' => ['--home-device'], 'device' => $device]]));
        $trace = array_slice($this->preparation(false), 0, 7);
        $trace[] = ['stderr', "Error: 'fio' not found.\n", 1];
        $this->assertSame([[1, '', null, $trace]], $this->startupObserve([['fio' => false]]));
    }

    public function testEveryPreparationFailureStopsAtItsOriginalBoundary(): void
    {
        foreach ([false, true] as $home) {
            $trace = array_merge($this->preparation($home, true), [$this->idle($home)]);
            foreach ($trace as $index => $event) {
                $this->assertSame([[null, '', 'injected failure', array_slice($trace, 0, $index + 1)]],
                    $this->startupObserve([['args' => $home ? ['--home-device'] : ['--devices'], 'fail' => $event[0].':'.$event[1]]]));
            }
        }
        $this->assertSame([[0, '', null, []], [17, '', null, [['show-last', '/fixture/log']]]],
            $this->startupObserve([['args' => ['--help']], ['args' => ['--show-last', '--json=/fixture/log', '--runtime=bad']]]));
    }
}
