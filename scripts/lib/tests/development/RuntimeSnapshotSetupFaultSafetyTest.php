<?php
/** Verify live snapshot setup faults and refusal cleanup in scripts/lib/runtime/snapshot.php using memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/RuntimeSnapshotFixture.php';
require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

final class RuntimeSnapshotSetupFaultSafetyTest extends CaseRowsTestCase
{
    use RuntimeSnapshotFixture;

    /** Live setup faults skip later work, close exactly once and retain normal finally precedence. */
    public function testLiveSetupFaultsRetainCleanupPrecedenceAndPermitRecovery(): void
    {
        $expected = [];
        foreach (['match', 'mode', 'lock'] as $phase) foreach ([false, true] as $unlocked) {
            if ($unlocked && $phase === 'lock') continue;
            $events = $unlocked ? ['open', 'match', 'mode'] : ['open', 'match', 'mode', 'lock'];
            $failed = array_merge(array_slice($events, 0, array_search($phase, $events, true) + 1), ['close']);
            // Two setup kinds, two pending kinds and four cleanup outcomes share this trace.
            foreach (range(1, 16) as $case) $expected[] = [$this->row(null, $failed, ''),
                $this->row(0, array_merge($events, ['callback', 'flush', 'close']))];
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), ['match', 'mode', 'lock'], <<<'PHP'
foreach ([false, true] as $unlocked) {
    if ($unlocked && $case === 'lock') continue;
    foreach ([\RuntimeException::class, \Error::class] as $kind) {
        foreach ([\RuntimeException::class, \Error::class] as $pendingKind) {
            foreach ([true, false, new \RuntimeException('close fault'), new \Error('close fault')] as $closed) {
                $phases = ['match', 'mode', 'lock', 'callback', 'flush'];
                $faults = array_fill_keys(array_slice($phases, array_search($case, $phases, true) + 1),
                    new $pendingKind('pending stage'));
                $failure = $faults[$case] = new $kind('setup fault');
                $cleanup = $faults['close'] = is_bool($closed) ? null : $closed;
                $failed = snapshotObserve($unlocked, $faults, is_bool($closed) ? $closed : true, true, $cleanup ?? $failure);
                $rows[] = [$failed, snapshotObserve($unlocked)];
            }
        }
    }
}
PHP));
    }

    /** An inode mismatch refuses collection even with later faults armed; cleanup cannot suppress its own fault. */
    public function testMismatchedHandlesSkipPendingFaultsAndPermitRecovery(): void
    {
        $expected = [];
        foreach ([false, true] as $unlocked) foreach ([0, 1] as $pending) foreach ([1, 1, null, null] as $status) {
            $events = $unlocked ? ['open', 'match', 'mode'] : ['open', 'match', 'mode', 'lock'];
            $expected[] = [$this->row($status, ['open', 'match', 'close'], ''),
                $this->row(0, array_merge($events, ['callback', 'flush', 'close']))];
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), [false, true], <<<'PHP'
foreach ([\RuntimeException::class, \Error::class] as $kind) {
    foreach ([true, false, new \RuntimeException('close fault'), new \Error('close fault')] as $closed) {
        $faults = array_fill_keys(['mode', 'lock', 'callback', 'flush'], new $kind('pending stage'));
        $cleanup = $faults['close'] = is_bool($closed) ? null : $closed;
        $failed = snapshotObserve($case, $faults, is_bool($closed) ? $closed : true, false, $cleanup);
        $rows[] = [$failed, snapshotObserve($case)];
    }
}
PHP));
    }

    /** Keep status, exact fault identity, leak count, mask, event order and binary bytes observable. */
    private function row($status, array $events, string $bytes = "snapshot\0bytes\n"): array
    {
        return [$status, true, 0, 0027, $events, $bytes];
    }

    /** Reuse host-state and callback stubs; setup faults leave the acquired memory stream live for cleanup. */
    private function fixture(): string
    {
        return $this->snapshotFixtureSource('SnapshotSetupFaultFixture', ['caseStart', 'observe', 'releaseThenObserve'], <<<'PHP'
function function_exists($name) { return $name === 'flock' ? !$GLOBALS['unlocked'] : \function_exists($name); }
function fopen(...$args) { return observe('open', $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate()); }
function pmssLockFileHandleMatchesPath(...$args) { return observe('match', $GLOBALS['matched']); }
function chmod(...$args) { return observe('mode', true); }
function flock($handle, $mode) { \ftell($handle); return observe('lock', true); }
function fflush($handle) { \ftell($handle); return observe('flush', true); }
function fclose($handle) {
    \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle);
    return releaseThenObserve('close', $handle, $GLOBALS['closed']);
}
function snapshotObserve($unlocked = false, $faults = [], $closed = true, $matched = true, $expected = null) {
    caseStart([], null);
    $GLOBALS['mask'] = 0027; $GLOBALS['bytes'] = ''; $GLOBALS['unlocked'] = $unlocked;
    $GLOBALS['faults'] = $faults; $GLOBALS['closed'] = $closed; $GLOBALS['matched'] = $matched;
    // The expected throwable is independent of armed faults at operations that must never run.
    return snapshotCapture(0, false, "snapshot\0bytes\n", $expected);
}
PHP
        );
    }
}
