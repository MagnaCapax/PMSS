<?php
/** Verify snapshot flush stream lifetimes in scripts/lib/runtime/snapshot.php using memory-only boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/RuntimeSnapshotFixture.php';

final class RuntimeSnapshotFlushLifetimeSafetyTest extends TestCase
{
    use RuntimeSnapshotFixture;

    /** A retired flush stream fails even when the flush reports native success. */
    public function testRetiredFlushStreamsCannotCertifyCompletion(): void
    {
        $this->assertSame(array_fill(0, 6, [1, true, 0, 0027, ['callback', 'flush'], "snapshot\0bytes\n"]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([true, false, null, 0, 1, '1'] as $flushed) $rows[] = snapshotObserve(true, $flushed);
echo json_encode($rows);
PHP));
    }

    /** Retirement cannot hide a flush throwable or trigger a second close. */
    public function testRetirementFaultsPreserveIdentityAndUmask(): void
    {
        $this->assertSame(array_fill(0, 2, [null, true, 0, 0027, ['callback', 'flush'], "snapshot\0bytes\n"]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([\RuntimeException::class, \Error::class] as $kind) {
    $rows[] = snapshotObserve(true, true, 0, false, new $kind('flush fault'));
}
echo json_encode($rows);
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
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([0, 7, -1, 255] as $status) foreach ([false, true] as $closeEarly) foreach ([false, true] as $flushed) {
    $rows[] = snapshotObserve(false, $flushed, $status, $closeEarly);
}
echo json_encode($rows);
PHP));
    }

    /** Stub paths and process state; native memory-stream probes expose accidental stale-handle use. */
    private function fixture(): string
    {
        return $this->snapshotFixtureSource('SnapshotFlushLifetimeFixture', ['caseStart', 'observe']).<<<'PHP'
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
function snapshotObserve($retire, $flushed, $status = 0, $closeEarly = false, $failure = null) {
    caseStart([], null);
    $GLOBALS['mask'] = 0027; $GLOBALS['bytes'] = '';
    $GLOBALS['retire'] = $retire; $GLOBALS['flushed'] = $flushed;
    if ($failure !== null) $GLOBALS['faults']['flush'] = $failure;
    return snapshotCapture($status, $closeEarly, "snapshot\0bytes\n", $failure);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/snapshot.php', 'SnapshotFlushLifetimeFixture');
    }
}
