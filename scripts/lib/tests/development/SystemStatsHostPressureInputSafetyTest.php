<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/runtime.php';
require_once dirname(__DIR__, 2).'/systemStats/hostPressure.php';

/** Pure input-boundary coverage for scripts/lib/systemStats/hostPressure.php. */
class SystemStatsHostPressureInputSafetyTest extends TestCase
{
    public function testMalformedContainersCannotWarnThrowOrSupplyMetrics(): void
    {
        // Conversion hooks must never run, even if they offer plausible metric text.
        \pmssTestingTextContainerCapture('1/2/3/4/5/6.5/7/8', function ($values): void {
            unset($values['error']);
            $this->pmssAssertNoPhpWarnings(function () use ($values): void {
                foreach ($values as $value) {
                    // One unavailable source must not discard the valid sibling or reorder fields.
                    $this->assertSame([
                        'timestamp' => 42, 'psi_io_full_avg300' => null, 'ioping_home_ms' => 123.4,
                    ], \pmssSystemStatsHostPressurePayloadBuild(['psiIo' => $value, 'iopingHome' => '123.4ms'], 42));
                    $this->assertSame([
                        'timestamp' => 42, 'psi_io_full_avg300' => 6.5, 'ioping_home_ms' => null,
                    ], \pmssSystemStatsHostPressurePayloadBuild(['psiIo' => '1/2/3/4/5/6.5/7/8', 'iopingHome' => $value], 42));
                }
            });
        }, 'Unexpected metric conversion');
    }

    public function testPsiRecordCorruptionCannotHideOutsideProjectedMetric(): void
    {
        // Check every byte boundary, including discarded fields and both record edges.
        $psi = '1/2/3/4/5/6.5/7/8';
        for ($offset = 0, $length = strlen($psi); $offset <= $length; ++$offset) {
            $corrupt = substr($psi, 0, $offset)."\0".substr($psi, $offset);
            $this->assertSame([
                'timestamp' => 42, 'psi_io_full_avg300' => null, 'ioping_home_ms' => 123.4,
            ], \pmssSystemStatsHostPressurePayloadBuild(['psiIo' => $corrupt, 'iopingHome' => '123.4ms'], 42));
        }
    }

    public function testScalarInputsKeepExistingConversionsAndMissingValueFallbacks(): void
    {
        foreach ([
            [null, null], ['', null], [false, null], [true, null], [0, null], [6.5, null],
            ['na', null], ['1/2/3', null], ['1/2/3/4/5/0/7/8', 0.0],
            ['1/2/3/4/5/6.5/7/8', 6.5], ["1/2/3/4/5/ \t6.5 \r\n/7/8", 6.5],
            ['na/na/na/na/na/6.5/na/na', 6.5],
            ['1/2/3/4/5/1e2/7/8', 100.0], ['1/2/3/4/5/-1/7/8', null],
        ] as [$value, $expected]) {
            $this->assertSame([
                'timestamp' => 42, 'psi_io_full_avg300' => $expected, 'ioping_home_ms' => 0.0,
            ], \pmssSystemStatsHostPressurePayloadBuild(['psiIo' => $value, 'iopingHome' => '0ms'], 42));
        }
        // Missing sources retain the same complete payload with nullable metrics.
        $this->assertSame([
            'timestamp' => 42, 'psi_io_full_avg300' => null, 'ioping_home_ms' => null,
        ], \pmssSystemStatsHostPressurePayloadBuild([], 42));
    }
}
