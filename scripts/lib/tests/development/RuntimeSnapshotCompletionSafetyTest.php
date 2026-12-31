<?php
/** Verify setup and completion in scripts/lib/runtime/snapshot.php using memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/RuntimeSnapshotFixture.php';
require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class RuntimeSnapshotCompletionSafetyTest extends CaseRowsTestCase
{
    use RuntimeSnapshotFixture;

    /** Failed or malformed mode/lock results must close without collecting or flushing. */
    public function testInvalidLockResultsSkipCollectionAndRestoreUmask(): void
    {
        $this->assertRejectedStatuses(['mode', 'lock'], ['open', 'close'], '');
    }

    /** Rejected setup skips armed collection/flush faults; cleanup and the next call retain their contracts. */
    public function testRejectedSetupSkipsPendingFaultsAndPermitsRecovery(): void
    {
        $expected = [];
        foreach (['mode', 'lock'] as $phase) foreach ([false, null, 0, 1, '1', []] as $invalid) {
            foreach ([0, 1] as $pending) foreach ([1, 1, null, null] as $status) {
                $expected[] = [$this->row($status, ['open', 'close'], ''),
                    $this->row(0, ['open', 'callback', 'flush', 'close'])];
            }
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), ['mode', 'lock'], <<<'PHP'
foreach ([false, null, 0, 1, '1', []] as $invalid) foreach ([\RuntimeException::class, \Error::class] as $kind) {
    foreach ([true, false, new \RuntimeException('cleanup'), new \Error('cleanup')] as $closed) {
        $cleanup = is_bool($closed) ? null : $closed;
        $failed = snapshotObserve(0, false, [$case => $invalid, 'close' => is_bool($closed) ? $closed : true],
            ['callback' => new $kind('pending collection'), 'flush' => new $kind('pending flush'), 'close' => $cleanup],
            ['close' => $cleanup]);
        $rows[] = [$failed, snapshotObserve()];
    }
}
PHP));
    }

    /** Neither failed nor malformed completion observations can certify success. */
    public function testInvalidFlushAndCloseResultsReturnFailure(): void
    {
        $this->assertRejectedStatuses(['flush', 'close'], ['open', 'callback', 'flush', 'close']);
    }

    /** Run the same malformed-status catalog at each boundary, retaining its expected trace and bytes. */
    private function assertRejectedStatuses(array $phases, array $events, string $bytes = "snapshot\n"): void
    {
        $this->assertSame(array_fill(0, count($phases) * 15, $this->row(1, $events, $bytes)),
            $this->pmssRunCaseRowsFixture($this->fixture(), $phases, <<<'PHP'
    foreach ([false, null, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '1', 'true', [], [true], new \stdClass()] as $status) {
        $rows[] = snapshotObserve(0, false, [$case => $status]);
    }
PHP));
    }

    /** Preserve successful bytes and the legacy fallback when locking is unavailable. */
    public function testSuccessfulCompletionKeepsBytesWithAndWithoutLocking(): void
    {
        $this->assertSame(array_fill(0, 2, $this->row(0, ['open', 'callback', 'flush', 'close'])),
            $this->pmssRunCaseRowsFixture($this->fixture(), [false, true], <<<'PHP'
    $unlocked = $case;
    $rows[] = snapshotObserve();
PHP));
    }

    /** Existing failures retain their code even when cleanup also reports failure. */
    public function testNonzeroCallbackStatusesRetainPrecedence(): void
    {
        $expected = [];
        foreach ([-1, 1, 7, 255] as $status) $expected[] = $this->row($status, ['open', 'callback', 'close']);
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), [-1, 1, 7, 255], <<<'PHP'
    $rows[] = snapshotObserve($case, false, ['flush' => false, 'close' => false]);
PHP));
    }

    /** A callback may close its own stream; do not flush or close that handle again. */
    public function testCallbackOwnedClosureRetainsStatus(): void
    {
        $this->assertSame([$this->row(0, ['open', 'callback', 'close']), $this->row(7, ['open', 'callback', 'close'])],
            $this->pmssRunCaseRowsFixture($this->fixture(), [0, 7], <<<'PHP'
    $rows[] = snapshotObserve($case, true);
PHP));
    }

    /** Close still runs after throws; its own throwable keeps normal finally precedence. */
    public function testThrowablesRetainIdentityCleanupAndUmaskRestoration(): void
    {
        $expected = [];
        $cases = ['callback', 'flush', 'close', 'callback+close', 'flush+close'];
        foreach ($cases as $case) {
            $callbackFailed = strpos($case, 'callback') === 0;
            $row = $this->row(null, $callbackFailed ? ['open', 'callback', 'close'] : ['open', 'callback', 'flush', 'close'],
                $callbackFailed ? '' : "snapshot\n");
            array_push($expected, $row, $row);
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), $cases, <<<'PHP'
foreach (caseKinds(explode('+', $case)) as $type) {
    $rows[] = snapshotObserve(0, false, [], $GLOBALS['faults']);
}
PHP));
    }

    /** Keep status, exact throwable identity, leaks, umask, ordering and bytes in each observation. */
    private function row($status, array $events, string $bytes = "snapshot\n"): array
    {
        return [$status, true, 0, 0027, $events, $bytes];
    }

    /** Stub pathname work and process state; only private memory streams reach native I/O. */
    private function fixture(): string
    {
        return $this->snapshotFixtureSource('RuntimeSnapshotCompletionFixture', ['caseStart', 'caseKinds', 'observe', 'releaseThenObserve'], <<<'PHP'
function function_exists($name) { return $name === 'flock' ? !($GLOBALS['unlocked'] ?? false) : \function_exists($name); }
function pmssLockFileHandleMatchesPath(...$args) { return true; }
function chmod(...$args) { return array_key_exists('mode', $GLOBALS['statuses']) ? $GLOBALS['statuses']['mode'] : true; }
function flock(...$args) { return array_key_exists('lock', $GLOBALS['statuses']) ? $GLOBALS['statuses']['lock'] : true; }
function fopen(...$args) { return observe('open', $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate()); }
function fflush($handle) { return observe('flush', array_key_exists('flush', $GLOBALS['statuses']) ? $GLOBALS['statuses']['flush'] : true); }
function fclose($handle) {
    \rewind($handle);
    $GLOBALS['bytes'] = \stream_get_contents($handle);
    return releaseThenObserve('close', $handle, array_key_exists('close', $GLOBALS['statuses']) ? $GLOBALS['statuses']['close'] : true);
}
function snapshotObserve($status = 0, $closeEarly = false, $statuses = [], $faults = [], $expectedFaults = null) {
    caseStart([], null);
    $GLOBALS['mask'] = 0027; $GLOBALS['bytes'] = '';
    $GLOBALS['statuses'] = $statuses; $GLOBALS['faults'] = $faults;
    // Armed faults at skipped stages are independent of the expected cleanup throwable.
    $expectedFaults = $expectedFaults ?? $faults;
    return snapshotCapture($status, $closeEarly, "snapshot\n", $expectedFaults['close'] ?? $expectedFaults['flush'] ?? $expectedFaults['callback'] ?? null);
}
PHP
        );
    }
}
