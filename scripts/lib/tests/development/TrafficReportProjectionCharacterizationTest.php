<?php
/** Characterize scripts/lib/traffic/model.php and reportDisplay.php through report.php. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/traffic/report.php';

final class TrafficReportProjectionCharacterizationTest extends TestCase
{
    public function testCounterProjectionPreservesOrderTypesAndRefusals(): void
    {
        $raw = ['15min' => '15', 'hour' => 3600, 'day' => '86400', 'week' => 604800, 'month' => '2.5', 'extra' => 99];
        $this->assertSame(['month' => 2.5, 'week' => 604800.0, 'day' => 86400.0, 'hour' => 3600.0, '15min' => 15.0],
            \pmssShowTrafficRawCounters(['raw' => $raw]));
        foreach ([[], ['raw' => false], ['raw' => array_replace($raw, ['month' => 0])],
            ['raw' => array_diff_key($raw, ['week' => true])], ['raw' => array_replace($raw, ['day' => INF])],
            ['raw' => array_replace($raw, ['hour' => '1e309'])]] as $invalid) {
            $this->assertSame(null, \pmssShowTrafficRawCounters($invalid));
        }
    }

    public function testSortingKeepsNaturalTiesAndUnknownModeFallback(): void
    {
        $rows = [
            ['user' => 'fixtur10', 'rawMiB' => ['month' => 10], 'pctUsed' => null, 'rates' => ['15min' => 2]],
            ['user' => 'fixtur02', 'rawMiB' => ['month' => 20], 'pctUsed' => 100, 'rates' => ['15min' => 2]],
            ['user' => 'fixtur01', 'rawMiB' => ['month' => 20], 'pctUsed' => 100, 'rates' => ['15min' => 3]],
        ];
        foreach (['name', 'month', 'pct', 'rate', 'unknown'] as $mode) {
            $sorted = $rows;
            \pmssShowTrafficRowsSort($sorted, $mode);
            $this->assertSame($mode === 'name' ? ['fixtur10', 'fixtur02', 'fixtur01'] : ['fixtur01', 'fixtur02', 'fixtur10'],
                array_column($sorted, 'user'));
        }
    }

    public function testRatesKeepPeriodOrderAndExtendedScalingBoundary(): void
    {
        $rates = ['15min' => 1024, 'day' => 1000, 'week' => 999.5, 'hour' => -3.1, 'extra' => 1];
        $this->assertSame(['999.50', '1000.00', '-3.10', '1024.00'], \pmssShowTrafficRateColumns($rates, false));
        $this->assertSame(['999.50MiB/s', '0.98GiB/s', '-3.10MiB/s', '1.00GiB/s'], \pmssShowTrafficRateColumns($rates, true));
        $root = $this->pmssMakeTempDir('pmss-traffic-projection-');
        $this->pmssTrackEnvOverrides(['PMSS_RUNTIME_DIR' => $root.'/runtime', 'PMSS_HOME_DIR' => $root.'/home']);
        $this->pmssWriteSerializedFixture($root.'/fixtur01', ['raw' => [
            'month' => 10, 'week' => 604800, 'day' => 86400, 'hour' => 3600, '15min' => 900,
        ]]);
        $report = \pmssShowTrafficReportBuild(['fixtur01'], $root);
        $this->assertSame(['week' => 1.0, 'day' => 1.0, 'hour' => 1.0, '15min' => 1.0], $report['rows'][0]['rates']);
    }

    public function testSummaryBytesKeepBothLayoutsAndMissingListPolicies(): void
    {
        $rule = str_repeat('-', 72)."\n";
        $brief = "* Month Total: 1.25TiB - Local Total: 0.50TiB\n";
        $extended = $rule." Total users: 3  |  Over limit: 1  |  Near limit (>=80%): 1\n"
            ." Month egress: 1.25TiB  |  Local: 0.50TiB\n";
        $missing = ['fixtur02', 'fixtur10'];
        foreach ([
            [false, false, [], $brief],
            [false, true, [], $brief],
            [false, false, $missing, $brief."* Missing traffic stats for 2 users (run trafficStats to rebuild).\n"],
            [false, true, $missing, $brief."* Missing traffic stats for 2 users (run trafficStats to rebuild).\n* Missing: fixtur02 fixtur10\n"],
            [true, false, [], $extended." Missing stats: 0 users\n".$rule],
            [true, true, [], $extended." Missing stats: 0 users\n".$rule],
            [true, false, $missing, $extended." Missing stats: 2 users (--show-missing to list)\n".$rule],
            [true, true, $missing, $extended." Missing stats: 2 users\n Missing: fixtur02 fixtur10\n".$rule],
        ] as [$isExtended, $showMissing, $users, $expected]) {
            $report = ['missingStats' => $users, 'totals' => ['monthTiB' => 1.25, 'monthLocalTiB' => 0.5],
                'summary' => ['totalUsers' => 3, 'overLimit' => 1, 'nearLimit' => 1]];
            [, $output] = $this->pmssCaptureStdout(static function () use ($report, $isExtended, $showMissing): void {
                \pmssShowTrafficPrintSummary($report, $isExtended, $showMissing);
            });
            $this->assertSame($expected, $output);
        }
    }
}
