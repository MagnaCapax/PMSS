<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/systemStats/observe.php';

/** Input-boundary coverage for scripts/lib/systemStats/parse.php without host probes. */
class SystemStatsTopMemoryInputSafetyTest extends TestCase
{
    public function testMalformedRowsCannotWarnThrowOrSupplyMetrics(): void
    {
        // Even plausible rows from conversion hooks are outside the probe contract.
        \pmssTestingTextContainerCapture('fixture03 123', function ($values): void {
            $values = array_merge([null], $values);
            unset($values['error']);
            $this->pmssAssertNoPhpWarnings(function () use ($values): void {
                foreach ($values as $value) {
                    // Invalid entries cannot discard, reorder or replace valid siblings.
                    $rows = ['fixture01 0', $value, 'fixture02 1024'];
                    $this->assertSame(['na', 'fixture01:0K,fixture02:1.0M', 'fixture01:0K,fixture02:1.0M'],
                        [\pmssSystemStatsTopMemoryFromPsRows([$value]), \pmssSystemStatsTopMemoryFromPsRows($rows),
                            \pmssSystemStatsTopMemoryProcesses(static function (array &$output, int &$rc) use ($rows): void {
                                $output = $rows;
                                $rc = 0;
                            })]);
                }
            });
        }, 'Unexpected row conversion');
    }

    public function testScalarRowsKeepFormattingAndUnavailableFallbacks(): void
    {
        foreach ([
            ['', 'na'], [false, 'na'], [true, 'na'], [0, 'na'], [123, 'na'], [1.5, 'na'],
            [NAN, 'na'], [INF, 'na'], ['fixture01 0', 'fixture01:0K'],
            [" \tfixture01\t000 \r\n", 'fixture01:0K'], ['000 000', '000:0K'],
            ['fixture01 1023', 'fixture01:1023K'], ['fixture01 1024', 'fixture01:1.0M'],
            ['fixture01 1048576', 'fixture01:1.0G'], ['fixture01 -1', 'na'],
            ['fixture01 1.5', 'na'], ['fixture01 1e2', 'na'], ['bad:name 123', 'na'],
            ["fixture01 123\0", 'na'],
        ] as [$row, $expected]) {
            $this->assertSame($expected, \pmssSystemStatsTopMemoryFromPsRows([$row]));
        }
        $this->assertSame('na', \pmssSystemStatsTopMemoryFromPsRows([]));
        $this->assertSame('fixture01:1K,fixture02:2K,fixture01:3K', \pmssSystemStatsTopMemoryFromPsRows([
            'fixture01 1', 'fixture02 2', 'fixture01 3',
        ]));
    }

    public function testMalformedCaptureContainersRetainUnavailableWithoutConversionOrConsumption(): void
    {
        $this->assertSame([0, true, false, 0, 0, 0], \pmssTestingTextContainerCapture('fixture03 123', function ($values, $stream) {
            // Arrays belong to the parser; every other capture type must stop at acquisition.
            $values = array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN, '', 'fixture03 123',
                new \ArrayObject(['fixture03 123']), new \ArrayIterator(['fixture03 123'])],
                array_filter($values, static function ($value): bool { return !is_array($value); }));
            $this->pmssAssertNoPhpWarnings(function () use ($values): void {
                foreach ($values as $value) foreach ([0, 1, 124] as $status) {
                    $this->assertSame('na', \pmssSystemStatsTopMemoryProcesses(
                        static function (&$output, &$rc) use ($value, $status): void {
                            $output = $value;
                            $rc = $status;
                        }
                    ));
                }
            });
            return ftell($stream);
        }));
    }

    public function testNativeArrayCapturesRetainRunnerDefaultsOrderAndFormatting(): void
    {
        foreach ([[[], 'na'], [[7 => 'fixture01 0', 2 => 'fixture02 1024'], 'fixture01:0K,fixture02:1.0M'],
            [['bad:name 1', ['malformed'], 'fixture03 1048576'], 'fixture03:1.0G']] as [$rows, $expected]) {
            $calls = 0;
            $this->assertSame($expected, \pmssSystemStatsTopMemoryProcesses(
                function (&$output, &$rc) use ($rows, &$calls): void {
                    $this->assertSame([[], 1], [$output, $rc]);
                    ++$calls;
                    $output = $rows;
                    $rc = 0;
                }
            ));
            $this->assertSame(1, $calls);
        }
    }

    public function testFailedCaptureStillDiscardsValidPartialRows(): void
    {
        foreach ([1, 124, 255] as $status) {
            $this->assertSame('na', \pmssSystemStatsTopMemoryProcesses(
                static function (array &$output, int &$rc) use ($status): void {
                    $output = ['fixture01 1024', ['malformed']];
                    $rc = $status;
                }
            ));
        }
    }
}
