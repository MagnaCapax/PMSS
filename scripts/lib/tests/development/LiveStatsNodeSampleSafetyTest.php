<?php
/** Verify liveStats.php node-snapshot types and arithmetic without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/liveStats.php';

class LiveStatsNodeSampleSafetyTest extends TestCase
{
    private const PREV = ['time' => 1000, 'busy' => 100, 'total' => 1000, 'rx' => 10, 'tx' => 20];
    private const CUR = ['busy' => 400, 'total' => 1600, 'rx' => 110, 'tx' => 220, 'mem_used' => 5, 'mem_total' => 8];
    private const SAMPLE = ['t' => 1300, 'dt' => 300, 'cb' => 3.0, 'ct' => 6.0,
        'mu' => 5, 'mt' => 8, 'tx' => 200, 'rx' => 100];

    /** JSON strings/floats/containers must not be coerced into native counters. */
    private function malformedValues(): array
    {
        return [null, false, true, '', '1000', '1000tail', "1000\0", 1000.0, 1.5,
            INF, -INF, NAN, [], ['value' => 1000], new \stdClass()];
    }

    public function testRequiredCountersRejectMalformedMissingAndNegativeFields(): void
    {
        foreach (['busy', 'total', 'rx', 'tx'] as $field) {
            foreach ([0, 1] as $side) {
                foreach (array_merge($this->malformedValues(), [-1, PHP_INT_MIN]) as $value) {
                    $snapshots = [self::PREV, self::CUR];
                    $snapshots[$side][$field] = $value;
                    $this->assertSame(null, \pmssLiveStatsNodeSample($snapshots[0], $snapshots[1], 1300), $field);
                }
                $snapshots = [self::PREV, self::CUR];
                unset($snapshots[$side][$field]);
                $this->assertSame(null, \pmssLiveStatsNodeSample($snapshots[0], $snapshots[1], 1300), $field);
            }
        }
    }

    public function testPreviousTimeMustBePresentAndUsableBeforeSubtracting(): void
    {
        foreach (array_merge($this->malformedValues(), [-1, PHP_INT_MIN, PHP_INT_MAX]) as $value) {
            $this->assertSame(null, \pmssLiveStatsNodeSample(['time' => $value] + self::PREV, self::CUR, 1300));
        }
        $prev = self::PREV;
        unset($prev['time']);
        $this->assertSame(null, \pmssLiveStatsNodeSample($prev, self::CUR, 1300));
        $this->assertSame(null, \pmssLiveStatsNodeSample(self::PREV, self::CUR, PHP_INT_MIN));
    }

    public function testMemoryRequiresNativeFieldsButKeepsSignedUsage(): void
    {
        foreach (['mem_used', 'mem_total'] as $field) {
            foreach ($this->malformedValues() as $value) {
                $this->assertSame(null, \pmssLiveStatsNodeSample(self::PREV, [$field => $value] + self::CUR, 1300));
            }
            $cur = self::CUR;
            unset($cur[$field]);
            $this->assertSame(null, \pmssLiveStatsNodeSample(self::PREV, $cur, 1300));
        }
        foreach ([-1, PHP_INT_MIN] as $value) {
            $this->assertSame(null, \pmssLiveStatsNodeSample(self::PREV, ['mem_total' => $value] + self::CUR, 1300));
        }
        // The proc parser already permits available memory to exceed total memory.
        foreach ([-1024, 0, PHP_INT_MAX] as $usage) {
            $this->assertSame(array_replace(self::SAMPLE, ['mu' => $usage]),
                \pmssLiveStatsNodeSample(self::PREV, ['mem_used' => $usage] + self::CUR, 1300));
        }
    }

    public function testOptionalStealCorruptionOmitsOnlyThatField(): void
    {
        foreach ([0, 1] as $side) {
            foreach (array_merge($this->malformedValues(), [-1, PHP_INT_MIN]) as $value) {
                $snapshots = [['steal' => 50] + self::PREV, ['steal' => 80] + self::CUR];
                $snapshots[$side]['steal'] = $value;
                $this->assertSame(self::SAMPLE, \pmssLiveStatsNodeSample($snapshots[0], $snapshots[1], 1300));
            }
        }
        foreach ([[[], []], [['steal' => 50], []], [[], ['steal' => 80]], [['steal' => 90], ['steal' => 80]]] as [$prev, $cur]) {
            $this->assertSame(self::SAMPLE, \pmssLiveStatsNodeSample($prev + self::PREV, $cur + self::CUR, 1300));
        }
        $this->assertSame(self::SAMPLE + ['cs' => 0.3],
            \pmssLiveStatsNodeSample(['steal' => 50] + self::PREV, ['steal' => 80] + self::CUR, 1300));
    }

    public function testNativeIntegerLimitsAndIntervalBoundariesRetainExactResults(): void
    {
        $this->assertSame(self::SAMPLE, \pmssLiveStatsNodeSample(self::PREV, self::CUR, 1300));
        foreach ([0, PHP_INT_MAX - 1801] as $time) {
            foreach ([29, 30, 300, 1800, 1801] as $dt) {
                $sample = \pmssLiveStatsNodeSample(['time' => $time] + self::PREV, self::CUR, $time + $dt);
                $this->assertSame($dt >= 30 && $dt <= 1800 ? ['t' => $time + $dt, 'dt' => $dt] + self::SAMPLE : null, $sample);
            }
        }
        foreach ([0, PHP_INT_MAX - 300] as $base) {
            $prev = ['time' => PHP_INT_MAX - 300];
            $cur = ['mem_used' => -1024, 'mem_total' => PHP_INT_MAX];
            foreach (['busy', 'total', 'rx', 'tx', 'steal'] as $field) {
                $prev[$field] = $base;
                $cur[$field] = $base + 300;
            }
            $this->assertSame(['t' => PHP_INT_MAX, 'dt' => 300, 'cb' => 3.0, 'ct' => 3.0,
                'mu' => -1024, 'mt' => PHP_INT_MAX, 'tx' => 300, 'rx' => 300, 'cs' => 3.0],
                \pmssLiveStatsNodeSample($prev, $cur, PHP_INT_MAX));
        }
    }
}
