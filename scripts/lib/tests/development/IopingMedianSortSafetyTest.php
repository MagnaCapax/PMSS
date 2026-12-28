<?php
/** Verify median sorting evidence in scripts/lib/runtime/ioping.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

class IopingMedianSortSafetyTest extends TextContainerTestCase
{
    public function testFailedAndMalformedSortResultsCannotPublishAnyMedian(): void
    {
        $this->assertSame(array_fill(0, 3 * 4 * 13, [null, true, [['sort', SORT_NUMERIC]]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['unchanged', 'sorted', 'truncated'] as $mode) {
    foreach ([[9], [9, 1, 7], [9, 1, 7, 3], ['last' => 9, 8 => 1, 'middle' => 7]] as $samples) {
        foreach ([false, null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1'] as $status) {
            $rows[] = medianObserve($samples, $status, $mode);
        }
    }
}
PHP)));
    }

    public function testSortResultContainersStayUnconvertedUnconsumedAndCallerOwned(): void
    {
        $this->assertSame([array_fill(0, 27, [null, true, [['sort', SORT_NUMERIC]]]),
            true, false, 0, 0, 0], $this->pmssRunTextContainerRowsFixture($this->fixture(), '1', <<<'PHP'
    foreach ($containers as $status) {
        foreach (['unchanged', 'sorted', 'truncated'] as $mode) {
            $rows[] = medianObserve([9, 1, 7, 3], $status, $mode);
        }
    }
PHP));
    }

    public function testNativeSuccessPreservesOrderingArithmeticAndCallerKeys(): void
    {
        $this->assertSame(array_fill(0, 8, [true, true, [['sort', SORT_NUMERIC]]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[[9], 9.0], [[9, 1, 7], 7.0], [[9, 1, 7, 3], 5.0],
    [['last' => '9', 8 => '1', 'middle' => '7'], 7.0], [[-9, -1, -7, -3], -5.0],
    [[0.1, 0.2], 0.15000000000000002], [[1.0e308, 1.0e308], 1.0e308],
    [[-1.0e308, -1.0e308], -1.0e308]] as [$samples, $expected]) {
    [$value, $unchanged, $events] = medianObserve($samples, true, 'sorted');
    $rows[] = [$value === $expected, $unchanged, $events];
}
PHP)));
    }

    public function testEmptyAndInvalidSamplesRefuseBeforeSorting(): void
    {
        $this->assertSame(array_fill(0, 7, [null, true, []]), $this->pmssRunInlinePhpJson(
            $this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[], [null], [true], ['bad', 1, 2], [1, INF], [1, 2, NAN], [1, [], 2]] as $samples) {
    $rows[] = medianObserve($samples, true, 'sorted');
}
PHP)));
    }

    public function testSortingFaultsRetainIdentityAfterPartialMutation(): void
    {
        $this->assertSame(array_fill(0, 6, [null, true, true, [['sort', SORT_NUMERIC]]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['unchanged', 'sorted', 'truncated'] as $mode) {
    foreach ([new \RuntimeException('sort fault'), new \Error('sort fault')] as $fault) {
        $GLOBALS['sortMode'] = $mode;
        $GLOBALS['sortStatus'] = true;
        $GLOBALS['faults'] = ['sort' => $fault];
        $samples = ['last' => 9, 8 => 1, 'middle' => 7];
        $before = $samples;
        [$value, $caught, $events] = operationCaptureObserve(
            __NAMESPACE__.'\\pmssIopingMedianMsFromSamples', [$samples]);
        $rows[] = [$value, $caught === $fault, $samples === $before, $events];
    }
}
PHP)));
    }

    /** Intercept only sort; sample validation and median calculation use the real runtime helpers. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('IopingMedianSortFixture', 'scripts/lib/runtime/ioping.php', <<<'PHP'
function sort(&$values, $flags) {
    // Model untouched, fully sorted and partially mutated arrays independently of the status.
    if ($GLOBALS['sortMode'] === 'sorted') \sort($values, $flags);
    elseif ($GLOBALS['sortMode'] === 'truncated') $values = [];
    return observe(['sort', $flags], $GLOBALS['sortStatus'], 'sort');
}
function medianObserve($samples, $status, $mode) {
    $GLOBALS['sortStatus'] = $status;
    $GLOBALS['sortMode'] = $mode;
    $before = $samples;
    [$value, $events] = operationObserve(__NAMESPACE__.'\\pmssIopingMedianMsFromSamples', [$samples]);
    return [$value, $samples === $before, $events];
}
PHP
            , ['observe', 'operationObserve', 'operationCaptureObserve'], ['values.php']);
    }
}
