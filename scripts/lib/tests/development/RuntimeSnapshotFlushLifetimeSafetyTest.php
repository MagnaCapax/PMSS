<?php
/** Verify snapshot flush stream lifetimes in scripts/lib/runtime/snapshot.php using memory-only boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class RuntimeSnapshotFlushLifetimeSafetyTest extends TestCase
{
    /** A retired flush stream fails even when the flush reports native success. */
    public function testRetiredFlushStreamsCannotCertifyCompletion(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([true, false, null, 0, 1, '1'] as $flushed) $rows[] = snapshotObserve(true, $flushed);
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 6, [1, true, 0, 0027, ['callback', 'flush'], "snapshot\0bytes\n"]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Retirement cannot hide a flush throwable or trigger a second close. */
    public function testRetirementFaultsPreserveIdentityAndUmask(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([\RuntimeException::class, \Error::class] as $kind) {
    $rows[] = snapshotObserve(true, true, 0, false, new $kind('flush fault'));
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 2, [null, true, 0, 0027, ['callback', 'flush'], "snapshot\0bytes\n"]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Live completion and callback-owned closure retain bytes and integer status precedence. */
    public function testOrdinaryCompletionAndCallbackClosureRetainTheirContracts(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([0, 7, -1, 255] as $status) foreach ([false, true] as $closeEarly) foreach ([false, true] as $flushed) {
    $rows[] = snapshotObserve(false, $flushed, $status, $closeEarly);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([0, 7, -1, 255] as $status) foreach ([false, true] as $closeEarly) foreach ([false, true] as $flushed) {
            $flush = $status === 0 && !$closeEarly;
            $expected[] = [$flush && !$flushed ? 1 : $status, true, 0, 0027,
                $flush ? ['callback', 'flush', 'close'] : ['callback', 'close'], "snapshot\0bytes\n"];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Stub paths and process state; native memory-stream probes expose accidental stale-handle use. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('SnapshotFlushLifetimeFixture', ['caseStart', 'observe'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'.<<<'PHP'
function posix_geteuid() { return 0; }
function umask($mask) { $previous = $GLOBALS['mask']; $GLOBALS['mask'] = $mask; return $previous; }
function pmssResolvePathFromEnv(...$args) { return '/fixture/snapshot.log'; }
function pmssPathSegmentsAreSafe(...$args) { return true; }
function pmssLockFilePathIsSafe(...$args) { return true; }
function pmssDirEnsureExists(...$args) { return true; }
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
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRunSnapshotLogTask', $GLOBALS['handles'],
        ['snapshot-test.php', 'PMSS_TEST_SNAPSHOT_UNUSED', '/fixture/snapshot.log', static function ($handle) use ($status, $closeEarly) {
            observe('callback'); \fwrite($handle, "snapshot\0bytes\n");
            if ($closeEarly) fclose($handle);
            return $status;
        }]);
    return [$result, $caught === $failure, $live, $GLOBALS['mask'], $GLOBALS['events'], $GLOBALS['bytes']];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/snapshot.php', 'SnapshotFlushLifetimeFixture');
    }
}
