<?php
/** Verify snapshot flush stream lifetimes in scripts/lib/runtime/snapshot.php using memory-only boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/RuntimeSnapshotFixture.php';

final class RuntimeSnapshotFlushLifetimeSafetyTest extends InputObservationTestCase
{
    use RuntimeSnapshotFixture, TextContainerEvidenceTestTrait;

    /** A retired flush stream fails even when the flush reports native success. */
    public function testRetiredFlushStreamsCannotCertifyCompletion(): void
    {
        $this->assertSame(array_fill(0, 6, [1, true, 0, 0027, ['callback', 'flush'], "snapshot\0bytes\n"]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach ([true, false, null, 0, 1, '1'] as $flushed) $rows[] = snapshotObserve(true, $flushed);
PHP));
    }

    /** Retirement cannot hide a flush throwable or trigger a second close. */
    public function testRetirementFaultsPreserveIdentityAndUmask(): void
    {
        $this->assertSame(array_fill(0, 2, [null, true, 0, 0027, ['callback', 'flush'], "snapshot\0bytes\n"]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach ([\RuntimeException::class, \Error::class] as $kind) {
    $rows[] = snapshotObserve(true, true, 0, false, new $kind('flush fault'));
}
PHP));
    }

    /** Flush retirement skips armed close faults while preserving the first fault and allowing a fresh task. */
    public function testRetiredFlushSkipsPendingCloseFaultsAndPermitsRecovery(): void
    {
        $expected = [];
        foreach ([true, false, null, 0, 1, '1'] as $flushed) foreach ([1, null, null] as $status) {
            foreach ([0, 1] as $pending) $expected[] = [
                [$status, true, 0, 0027, ['callback', 'flush'], "snapshot\0bytes\n"],
                [0, true, 0, 0027, ['callback', 'flush', 'close'], "snapshot\0bytes\n"]];
        }
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach ([true, false, null, 0, 1, '1'] as $flushed) {
    foreach ([null, new \RuntimeException('flush fault'), new \Error('flush fault')] as $failure) {
        foreach ([\RuntimeException::class, \Error::class] as $kind) {
            $failed = snapshotObserve(true, $flushed, 0, false, $failure, new $kind('pending close'));
            $rows[] = [$failed, snapshotObserve(false, true)];
        }
    }
}
PHP));
    }

    /** A live flush fault still closes; a later close fault takes precedence and cannot prevent umask restoration. */
    public function testLiveFlushFaultsRetainCleanupPrecedenceAndPermitRecovery(): void
    {
        $this->assertSame(array_fill(0, 6, [[null, true, 0, 0027, ['callback', 'flush', 'close'], "snapshot\0bytes\n"],
            [0, true, 0, 0027, ['callback', 'flush', 'close'], "snapshot\0bytes\n"]]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach ([\RuntimeException::class, \Error::class] as $kind) {
    foreach ([null, new \RuntimeException('close fault'), new \Error('close fault')] as $cleanup) {
        $failed = snapshotObserve(false, true, 0, false, new $kind('flush fault'), $cleanup);
        $rows[] = [$failed, snapshotObserve(false, true)];
    }
}
PHP));
    }

    /** Live completion and callback-owned closure retain bytes and integer status precedence. */
    public function testOrdinaryCompletionAndCallbackClosureRetainTheirContracts(): void
    {
        $expected = [];
        foreach ([0, 7, -1, 255] as $status) foreach ([false, true] as $closeEarly) foreach ([false, true] as $flushed) {
            $flush = $status === 0 && !$closeEarly;
            $expected[] = [$flush && !$flushed ? 1 : $status, true, 0, 0027,
                $flush ? ['callback', 'flush', 'close'] : ['callback', 'close'], "snapshot\0bytes\n"];
        }
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach ([0, 7, -1, 255] as $status) foreach ([false, true] as $closeEarly) foreach ([false, true] as $flushed) {
    $rows[] = snapshotObserve(false, $flushed, $status, $closeEarly);
}
PHP));
    }

    /** Stub paths and process state; native memory-stream probes expose accidental stale-handle use. */
    private function fixture(): string
    {
        return $this->snapshotFixtureSource('SnapshotFlushLifetimeFixture', ['caseStart', 'observe'], <<<'PHP'
function pmssLockFileHandleMatchesPath(...$args) { return true; }
function chmod(...$args) { return true; }
function flock(...$args) { return true; }
function fopen(...$args) { return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate(); }
function retire($handle) {
    \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle); \fclose($handle);
}
function fflush($handle) {
    \ftell($handle);
    if ($GLOBALS['retire']) retire($handle);
    return observe('flush', $GLOBALS['flushed']);
}
function fclose($handle) { retire($handle); return observe('close', true); }
function snapshotObserve($retire, $flushed, $status = 0, $closeEarly = false, $failure = null, $pending = null) {
    caseStart([], null);
    $GLOBALS['mask'] = 0027; $GLOBALS['bytes'] = '';
    $GLOBALS['retire'] = $retire; $GLOBALS['flushed'] = $flushed;
    $GLOBALS['faults']['close'] = $pending;
    if ($failure !== null) $GLOBALS['faults']['flush'] = $failure;
    // A retired flush skips close; a still-live stream retains normal finally fault precedence.
    return snapshotCapture($status, $closeEarly, "snapshot\0bytes\n", !$retire && $pending !== null ? $pending : $failure);
}
PHP
        );
    }
}
