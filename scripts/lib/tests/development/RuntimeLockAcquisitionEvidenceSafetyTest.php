<?php
/** Verify native lock acquisition evidence and contention cleanup using intercepted memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/streamFixture.php';
require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';

class RuntimeLockAcquisitionEvidenceSafetyTest extends InputObservationTestCase
{
    use TextContainerEvidenceTestTrait;

    /** Unknown lock results must not clear busy, even if they are truthy. */
    public function testMalformedObservationsRetainBusyAndStreamOwnershipPolicy(): void
    {
        $expected = [];
        foreach ([false, true] as $nonBlocking) foreach ([false, true] as $closeOnBusy) {
            $events = ['safe', ['open', '/fixture/lock', 'c+'], 'match',
                ['lock', LOCK_EX | ($nonBlocking ? LOCK_NB : 0)]];
            if ($closeOnBusy) $events[] = 'close';
            array_push($expected, ...array_fill(0, 17,
                [!$closeOnBusy, true, !$closeOnBusy, true, $events]));
        }
        $this->assertSame([$expected, true], $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$context = stream_context_create();
$values = [null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', [], [true],
    new \stdClass(), $context, \pmssTestingStringableValue('1', new \Error('Unexpected conversion'))];
foreach ([false, true] as $nonBlocking) foreach ([false, true] as $closeOnBusy) {
    foreach ($values as $value) $rows[] = acquisitionObserve($value, $nonBlocking, $closeOnBusy);
}
PHP, '[$rows, is_resource($context)]'));
    }

    /** Native booleans retain flags, parent creation, busy reset and caller-selected open modes. */
    public function testNativeBooleansPreserveAcquisitionAndContentionContracts(): void
    {
        $expected = [];
        foreach ([true, false] as $status) foreach ([false, true] as $nonBlocking) {
            foreach ([false, true] as $closeOnBusy) foreach (['c', 'c+', 'a', 'a+', 'r+'] as $mode) {
                $retained = $status || !$closeOnBusy;
                $events = ['safe', ['parent', '/fixture', 0755], ['open', '/fixture/lock', $mode],
                    'match', ['lock', LOCK_EX | ($nonBlocking ? LOCK_NB : 0)]];
                if (!$retained) $events[] = 'close';
                $expected[] = [$retained, !$status, $retained, true, $events];
            }
        }
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach ([true, false] as $status) foreach ([false, true] as $nonBlocking) {
    foreach ([false, true] as $closeOnBusy) foreach (['c', 'c+', 'a', 'a+', 'r+'] as $mode) {
        $rows[] = acquisitionObserve($status, $nonBlocking, $closeOnBusy, true, $mode);
    }
}
PHP));
    }

    /** A lock throwable closes the acquired stream and propagates before marking contention. */
    public function testLockThrowablesPreserveIdentityAndCloseRegardlessOfBusyPolicy(): void
    {
        $expected = [];
        foreach ([false, true] as $nonBlocking) {
            array_push($expected, ...array_fill(0, 4,
                [false, false, false, true, ['safe', ['open', '/fixture/lock', 'c+'], 'match',
                    ['lock', LOCK_EX | ($nonBlocking ? LOCK_NB : 0)], 'close']]));
        }
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach ([false, true] as $nonBlocking) foreach ([false, true] as $closeOnBusy) {
    foreach (\pmssTestingFaults('lock') as $failure) {
        $rows[] = acquisitionObserve(true, $nonBlocking, $closeOnBusy, false, 'c+', $failure);
    }
}
PHP));
    }

    /** Refused path, parent or identity evidence must bypass later faults and leave the next call usable. */
    public function testRefusalsSkipPendingBoundariesAndPermitFreshAcquisition(): void
    {
        $expected = [];
        foreach ([false, true] as $nonBlocking) foreach ([false, true] as $closeOnBusy) {
            $events = ['safe', ['parent', '/fixture', 0755], ['open', '/fixture/lock', 'c+'],
                'match', ['lock', LOCK_EX | ($nonBlocking ? LOCK_NB : 0)]];
            foreach (['safe' => 1, 'parent' => 2, 'match' => 4] as $phase => $length) {
                $refused = array_slice($events, 0, $length);
                if ($phase === 'match') $refused[] = 'close';
                array_push($expected, ...array_fill(0, 2, [[false, false, false, true, $refused],
                    [true, false, true, true, $events]]));
            }
        }
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach ([false, true] as $nonBlocking) foreach ([false, true] as $closeOnBusy) {
    foreach (['safe' => ['parent', 'open', 'match', 'lock'], 'parent' => ['open', 'match', 'lock'], 'match' => ['lock']] as $phase => $later) {
        foreach (\pmssTestingFaults('pending acquisition') as $pending) {
            $failed = acquisitionObserve(true, $nonBlocking, $closeOnBusy, true, 'c+', null,
                [$phase => false], array_fill_keys($later, $pending));
            $rows[] = [$failed, acquisitionObserve(true, $nonBlocking, $closeOnBusy, true)];
        }
    }
}
PHP));
    }

    /** Load scripts/lib/runtime/locks.php acquisition; no disk opens or real locks occur. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeLockAcquisitionFixture', 'scripts/lib/runtime/filesystemStream.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function pmssLockFilePathIsSafe($path) { return observe('safe', $GLOBALS['results']['safe']); }
function pmssDirEnsureExists($path, $mode) { return observe(['parent', $path, $mode], $GLOBALS['results']['parent'], 'parent'); }
function pmssLockFileHandleMatchesPath($handle, $path) { return observe('match', $GLOBALS['results']['match']); }
function flock($handle, $flags) { return observe(['lock', $flags], $GLOBALS['status'], 'lock'); }
function acquisitionObserve($status, $nonBlocking, $closeOnBusy, $parent = false, $mode = 'c+', $failure = null, $results = [], $pending = []) {
    $GLOBALS['status'] = $status;
    $GLOBALS['acquired'] = null;
    $GLOBALS['results'] = array_replace(['safe' => true, 'parent' => true, 'match' => true], $results);
    $GLOBALS['faults'] = ($failure === null ? [] : ['lock' => $failure]) + $pending;
    // Alternate stale values so both success and refusal must publish their own busy state.
    $busy = $status === true && $failure === null;
    try {
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssLockFileAcquire', ['/fixture/lock', $nonBlocking, $mode, $parent, $closeOnBusy, &$busy]);
        return [$result === $GLOBALS['acquired'], $busy, is_resource($GLOBALS['acquired']), $caught === $failure, $events];
    } finally {
        // Observe runtime cleanup before releasing caller-owned streams outside the interception.
        \pmssTestingStreamLeaksClose([$GLOBALS['acquired']]);
    }
}
PHP
            .\pmssTestingMemoryStreamOpenSource('observe(["open", $path, $mode], null, "open");', '$GLOBALS["acquired"]', '"state"')
            .\pmssTestingMemoryStreamCloseSource('null', 'true', '"close"')
            , ['observe', 'operationCaptureObserve'], ['locks.php']);
    }
}
