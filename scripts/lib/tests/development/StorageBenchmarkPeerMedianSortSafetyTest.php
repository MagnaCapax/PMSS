<?php
/** Verify peer median sorting evidence in scripts/lib/storageBenchmark/report.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

class StorageBenchmarkPeerMedianSortSafetyTest extends TextContainerTestCase
{
    /** A plausible middle sample cannot compensate for missing sorting success. */
    public function testFailedAndMalformedSortResultsUseUnavailableBaseline(): void
    {
        $this->assertSame(array_fill(0, 3 * 3 * 4 * 13, [true, true, [['sort']]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['dd_mb', 'iop_ms', 'fio4k_mb'] as $key) {
    foreach (['unchanged', 'sorted', 'truncated'] as $mode) {
        foreach ([[9], [9, 1, 7], [9, 1, 7, 3], [null, 9, 1, 7]] as $samples) {
            foreach ([false, null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1'] as $status) {
                $rows[] = medianObserve($samples, $key, $status, $mode, 0.0);
            }
        }
    }
}
PHP)));
    }

    /** Returning a container must neither invoke hooks nor consume or close borrowed streams. */
    public function testSortResultContainersRetainOwnershipWithoutConversion(): void
    {
        $this->assertSame([array_fill(0, 27, [true, true, [['sort']]]), true, false, 0, 0, 0],
            $this->pmssRunTextContainerRowsFixture($this->fixture(), '1', <<<'PHP'
    foreach ($containers as $status) {
        foreach (['unchanged', 'sorted', 'truncated'] as $mode) {
            $rows[] = medianObserve([9, 1, 7, 3], 'dd_mb', $status, $mode, 0.0);
        }
    }
PHP));
    }

    /** Keep null omission, numeric strings, ordinary rounding and finite overflow handling. */
    public function testNativeSuccessPreservesSampleSelectionRoundingAndPeerKeys(): void
    {
        $this->assertSame(array_fill(0, 3 * 10, [true, true, [['sort']]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['dd_mb', 'iop_ms', 'fio4k_mb'] as $key) {
    foreach ([[[], 0.0], [[null], 0.0], [[9], 9.0], [[9, 1, 7], 7.0], [[9, 1, 7, 3], 5.0],
        [[null, '9', '1', '7'], 7.0], [[-9, -1, -7, -3], -5.0],
        [[0.1, 0.2], 0.15000000000000002], [[PHP_FLOAT_MAX, PHP_FLOAT_MAX], PHP_FLOAT_MAX],
        [[-PHP_FLOAT_MAX, -PHP_FLOAT_MAX], -PHP_FLOAT_MAX]] as [$samples, $expected]) {
        $rows[] = medianObserve($samples, $key, true, 'sorted', $expected);
    }
}
PHP)));
    }

    /** Partial local mutation must not affect caller data or replace the original fault. */
    public function testSortThrowablesRetainIdentityAndLeaveCallerPeersUnchanged(): void
    {
        $this->assertSame(array_fill(0, 6, [null, true, true, [['sort']]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['unchanged', 'sorted', 'truncated'] as $mode) {
    foreach ([new \RuntimeException('sort fault'), new \Error('sort fault')] as $fault) {
        $GLOBALS['sortMode'] = $mode;
        $GLOBALS['sortStatus'] = true;
        $GLOBALS['faults'] = ['sort' => $fault];
        $peer = ['last' => ['dd_mb' => 9], 8 => ['dd_mb' => 1], 'middle' => ['dd_mb' => 7]];
        $before = $peer;
        [$value, $caught, $events] = operationCaptureObserve(
            __NAMESPACE__.'\\storageBenchmarkPeerMedian', [$peer, 'dd_mb']);
        $rows[] = [$value, $caught === $fault, $peer === $before, $events];
    }
}
PHP)));
    }

    /** Exercise the warning consumer so an unavailable median cannot invent a device warning. */
    public function testUnavailableBaselinesSuppressWarningsAndSuccessfulSortKeepsExactText(): void
    {
        $warning = "WARN: /dev/fixture0 seqread < 60% median\n"
            ."WARN: /dev/fixture0 ioping > 2x median\n"
            ."WARN: /dev/fixture0 4k randread < 50% median\n";
        $expected = array_fill(0, 3, [[null, ''], [['sort'], ['sort'], ['sort']]]);
        $expected[] = [[null, $warning], [['sort'], ['sort'], ['sort']]];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture()
            .FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$peer = ['/dev/fixture0' => ['dd_mb' => 1.0, 'iop_ms' => 200.0, 'fio4k_mb' => 1.0],
    '/dev/fixture1' => ['dd_mb' => 100.0, 'iop_ms' => 10.0, 'fio4k_mb' => 100.0],
    '/dev/fixture2' => ['dd_mb' => 100.0, 'iop_ms' => 10.0, 'fio4k_mb' => 100.0]];
foreach ([[false, 'unchanged'], [false, 'sorted'], [false, 'truncated'], [true, 'sorted']] as [$status, $mode]) {
    $GLOBALS['sortStatus'] = $status;
    $GLOBALS['sortMode'] = $mode;
    $rows[] = operationObserve('pmssTestingStdoutCapture',
        [__NAMESPACE__.'\\storageBenchmarkPrintPeerWarnings', [$peer]]);
}
PHP)));
    }

    /** Intercept sorting only; run the report's real median arithmetic and warning decisions. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('BenchmarkPeerMedianSortFixture', 'scripts/lib/storageBenchmark/report.php',
            'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function sort(&$values) {
    // Vary mutation independently of status, including a partially completed failed sort.
    if ($GLOBALS['sortMode'] === 'sorted') \sort($values);
    elseif ($GLOBALS['sortMode'] === 'truncated') $values = [];
    return observe(['sort'], $GLOBALS['sortStatus'], 'sort');
}
function medianObserve($samples, $key, $status, $mode, $expected) {
    $GLOBALS['sortStatus'] = $status;
    $GLOBALS['sortMode'] = $mode;
    // Missing metric fields and associative peer identities must retain their existing handling.
    $peer = ['unrelated' => ['other' => 100]];
    foreach ($samples as $index => $sample) $peer['peer'.$index] = [$key => $sample];
    $before = $peer;
    [$value, $events] = operationObserve(__NAMESPACE__.'\\storageBenchmarkPeerMedian', [$peer, $key]);
    return [$value === $expected, $peer === $before, $events];
}
PHP
            , ['observe', 'operationObserve', 'operationCaptureObserve']);
    }
}
