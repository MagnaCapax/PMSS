<?php
/** Verify peer median sample validation in scripts/lib/storageBenchmark/report.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

class StorageBenchmarkPeerMedianInputSafetyTest extends TextContainerTestCase
{
    /** Invalid samples must not become zeroes, infinities or partial comparison baselines. */
    public function testMalformedAndNonfiniteSamplesRefuseBeforeSorting(): void
    {
        $this->assertSame(array_fill(0, 3 * 4 * 14, [true, []]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['dd_mb', 'iop_ms', 'fio4k_mb'] as $key) {
    foreach ([false, true, '', 'bad', '12suffix', "12\0", 'INF', '-INF', 'NAN',
        '1e9999', '-1e9999', INF, -INF, NAN] as $bad) {
        foreach ([[$bad], [9, $bad, 7], [9, 1, $bad, 3], [null, 9, $bad, 1, 7]] as $samples) {
            $rows[] = medianObserve($samples, $key, 0.0);
        }
    }
}
PHP)));
    }

    /** Container refusal must precede sorting, conversion hooks and borrowed-stream consumption. */
    public function testContainersRemainUnconvertedUnconsumedAndCallerOwned(): void
    {
        $this->assertSame([[array_fill(0, 9 * 3 * 3, [true, []]), 0], true, false, 0, 0, 0],
            $this->pmssRunTextContainerRowsFixture($this->fixture(), '1', <<<'PHP'
    foreach ($containers as $bad) {
        foreach (['dd_mb', 'iop_ms', 'fio4k_mb'] as $key) {
            foreach ([[$bad], [9, $bad, 7], [9, 1, $bad, 3]] as $samples) {
                $rows[] = medianObserve($samples, $key, 0.0);
            }
        }
    }
PHP
                , [], 'conversion fault', '[$rows, ftell($stream)]'));
    }

    /** Validation must not normalize samples or alter legacy sum-then-divide rounding. */
    public function testFiniteSamplesPreserveNullOmissionStringsSignsAndRounding(): void
    {
        $this->assertSame(array_fill(0, 3 * 14, [true, [['sort']]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['dd_mb', 'iop_ms', 'fio4k_mb'] as $key) {
    foreach ([[[], 0.0], [[null], 0.0], [[9], 9.0], [[9, 1, 7], 7.0], [[9, 1, 7, 3], 5.0],
        [[null, '9', '1', '7'], 7.0], [['1e2', '+2', '-2'], 2.0], [[-9, -1, -7, -3], -5.0],
        [[0.1, 0.2], 0.15000000000000002], [[5.0e-324, 5.0e-324], 5.0e-324],
        [[PHP_FLOAT_MAX, PHP_FLOAT_MAX], PHP_FLOAT_MAX], [[-PHP_FLOAT_MAX, -PHP_FLOAT_MAX], -PHP_FLOAT_MAX],
        [[PHP_INT_MIN, PHP_INT_MAX], -0.5], [[0, 0], 0.0]] as [$samples, $expected]) {
        $rows[] = medianObserve($samples, $key, $expected);
    }
}
PHP)));
    }

    /** An unusable metric suppresses only its own warnings; other comparison text remains exact. */
    public function testInvalidMetricLeavesOtherPeerWarningsAvailable(): void
    {
        $warnings = ['dd_mb' => "WARN: /dev/fixture0 seqread < 60% median\n",
            'iop_ms' => "WARN: /dev/fixture0 ioping > 2x median\n",
            'fio4k_mb' => "WARN: /dev/fixture0 4k randread < 50% median\n"];
        $expected = [];
        foreach (array_keys($warnings) as $key) {
            $expected = array_merge($expected, array_fill(0, 5,
                [implode('', array_diff_key($warnings, [$key => true])), [['sort'], ['sort']]]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture()
            .FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['dd_mb', 'iop_ms', 'fio4k_mb'] as $key) {
    foreach ([true, 'bad', INF, -INF, NAN] as $bad) {
        $peer = ['/dev/fixture0' => ['dd_mb' => 1.0, 'iop_ms' => 200.0, 'fio4k_mb' => 1.0],
            '/dev/fixture1' => ['dd_mb' => 100.0, 'iop_ms' => 10.0, 'fio4k_mb' => 100.0],
            '/dev/fixture2' => ['dd_mb' => 100.0, 'iop_ms' => 10.0, 'fio4k_mb' => 100.0]];
        $peer['/dev/fixture1'][$key] = $bad;
        [[$value, $output], $events] = operationObserve('pmssTestingStdoutCapture',
            [__NAMESPACE__.'\\storageBenchmarkPrintPeerWarnings', [$peer]]);
        $rows[] = [$output, $events];
    }
}
PHP)));
    }

    /** Intercept only sorting; run the report's real numeric validation and warning consumer. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('BenchmarkPeerMedianInputFixture', 'scripts/lib/storageBenchmark/report.php',
            'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function sort(&$values) { observe(['sort']); return \sort($values); }
function medianObserve($samples, $key, $expected) {
    $peer = ['unrelated' => ['other' => 100], 'missing' => [$key => null]];
    foreach ($samples as $index => $sample) $peer['peer'.$index] = [$key => $sample];
    [$value, $events] = operationObserve(__NAMESPACE__.'\\storageBenchmarkPeerMedian', [$peer, $key]);
    return [$value === $expected, $events];
}
PHP
            , ['observe', 'operationObserve']);
    }
}
