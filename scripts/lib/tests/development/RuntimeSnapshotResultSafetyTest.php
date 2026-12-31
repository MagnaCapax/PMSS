<?php
/** Verify callback result evidence in scripts/lib/runtime/snapshot.php with memory-only boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/RuntimeSnapshotFixture.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

class RuntimeSnapshotResultSafetyTest extends TextContainerTestCase
{
    use RuntimeSnapshotFixture;

    /** Malformed statuses cannot become success, invoke conversion hooks or consume caller-owned streams. */
    public function testMalformedStatusesRetainFailureAndCleanup(): void
    {
        $this->assertSame([[92, [], 0], true, false, 0, 0, 0], $this->pmssRunTextContainerFixture(
            $this->fixture(), '0', <<<'PHP'
    $failures = []; $count = 0;
    foreach (array_merge([null, false, true, 0.0, -0.0, 1.5, INF, -INF, NAN, '', '0', '7', 'failure', "\0"],
        $containers) as $status) foreach ([false, true] as $closeEarly) foreach ([false, true] as $closed) {
        if (snapshotObserve($status, $closeEarly, true, $closed)
            !== [1, true, 0, 0027, ['callback', 'close'], "snapshot\n"]) $failures[] = $count;
        ++$count;
    }
    return [$count, $failures, ftell($stream)];
PHP));
    }

    /** Native integer codes preserve bytes, callback-owned closure and completion-failure precedence. */
    public function testIntegerStatusesKeepExistingCompletionContracts(): void
    {
        $this->assertSame([56, []], $this->pmssRunInlinePhpJson(
            $this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
foreach ([-1, 0, 1, 7, 255, PHP_INT_MIN, PHP_INT_MAX] as $status) {
    foreach ([false, true] as $closeEarly) foreach ([false, true] as $flushed) foreach ([false, true] as $closed) {
        $events = ['callback'];
        if ($status === 0 && !$closeEarly) $events[] = 'flush';
        $events[] = 'close';
        $expected = $status === 0 && !$closeEarly && (!$flushed || !$closed) ? 1 : $status;
        if (snapshotObserve($status, $closeEarly, $flushed, $closed)
            !== [$expected, true, 0, 0027, $events, "snapshot\n"]) $failures[] = $count;
        ++$count;
    }
}
PHP, '[$count, $failures]', '$failures = []; $count = 0;')));
    }

    /** Cleanup throwables still propagate unchanged after an invalid callback result. */
    public function testMalformedStatusDoesNotSuppressCloseFaults(): void
    {
        $this->assertSame(array_fill(0, 2, [null, true, 0, 0027, ['callback', 'close'], "snapshot\n"]), $this->pmssRunInlinePhpJson(
            $this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([\RuntimeException::class, \Error::class] as $type) {
    $rows[] = snapshotObserve(null, false, true, true, new $type('close fault'));
}
PHP)));
    }

    /** Failed callback results never flush; cleanup faults keep their identity and a fresh call still works. */
    public function testFailedStatusesSkipPendingFlushFaultsAndPermitRecovery(): void
    {
        $expected = [];
        foreach ([-1, 1, 7, 255, null, false, '0'] as $status) foreach ([false, true] as $closeEarly) {
            foreach ([0, 1] as $pending) foreach ([false, false, true, true] as $throws) {
                $expected[] = [[$throws ? null : (is_int($status) ? $status : 1), true, 0, 0027,
                    ['callback', 'close'], "snapshot\n"], [0, true, 0, 0027, ['callback', 'flush', 'close'], "snapshot\n"]];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson(
            $this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([-1, 1, 7, 255, null, false, '0'] as $status) foreach ([false, true] as $closeEarly) {
    foreach ([\RuntimeException::class, \Error::class] as $kind) {
        foreach ([true, false, new \RuntimeException('cleanup'), new \Error('cleanup')] as $closed) {
            $failed = snapshotObserve($status, $closeEarly, true, is_bool($closed) ? $closed : true,
                is_bool($closed) ? null : $closed, new $kind('pending flush'));
            $rows[] = [$failed, snapshotObserve(0, false, true, true)];
        }
    }
}
PHP)));
    }

    /** Successful callback-owned closure skips flush faults too, retaining cleanup results and next-call state. */
    public function testSuccessfulCallbackClosureSkipsPendingFlushFaultsAndPermitsRecovery(): void
    {
        $expected = [];
        foreach ([0, 1] as $pending) foreach ([0, 0, null, null] as $status) {
            $expected[] = [[$status, true, 0, 0027, ['callback', 'close'], "snapshot\n"],
                [0, true, 0, 0027, ['callback', 'flush', 'close'], "snapshot\n"]];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson(
            $this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([\RuntimeException::class, \Error::class] as $kind) {
    foreach ([true, false, new \RuntimeException('cleanup'), new \Error('cleanup')] as $closed) {
        $failed = snapshotObserve(0, true, true, is_bool($closed) ? $closed : true,
            is_bool($closed) ? null : $closed, new $kind('pending flush'));
        $rows[] = [$failed, snapshotObserve(0, false, true, true)];
    }
}
PHP)));
    }

    /** Intercept host state and pathname work; the callback writes only to a private memory stream. */
    private function fixture(): string
    {
        return $this->snapshotFixtureSource('SnapshotResultFixture', ['caseStart', 'observe', 'releaseThenObserve'],
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function pmssLockFileHandleMatchesPath(...$args) { return true; }
function chmod(...$args) { return true; }
function flock(...$args) { return true; }
function fopen(...$args) { return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate(); }
function fflush($handle) { return observe('flush', $GLOBALS['flushed']); }
function fclose($handle) {
    \rewind($handle);
    $GLOBALS['bytes'] = \stream_get_contents($handle);
    return releaseThenObserve('close', $handle, $GLOBALS['closed']);
}
function snapshotObserve($status, $closeEarly, $flushed, $closed, $failure = null, $pending = null) {
    caseStart([], null);
    $GLOBALS['mask'] = 0027; $GLOBALS['bytes'] = '';
    $GLOBALS['flushed'] = $flushed; $GLOBALS['closed'] = $closed;
    // A pending flush fault must not replace the independently expected cleanup throwable.
    $GLOBALS['faults']['flush'] = $pending;
    if ($failure !== null) $GLOBALS['faults']['close'] = $failure;
    return snapshotCapture($status, $closeEarly, "snapshot\n", $failure);
}
PHP
        );
    }
}
