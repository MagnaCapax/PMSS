<?php
/** Verify callback result evidence in scripts/lib/runtime/snapshot.php with memory-only boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeSnapshotResultSafetyTest extends TestCase
{
    /** Malformed statuses cannot become success, invoke conversion hooks or consume caller-owned streams. */
    public function testMalformedStatusesRetainFailureAndCleanup(): void
    {
        $script = $this->fixture().<<<'PHP'
$capture = \pmssTestingTextContainerCapture('0', static function ($containers, $stream) {
    $values = array_merge([null, false, true, 0.0, -0.0, 1.5, INF, -INF, NAN, '', '0', '7', 'failure', "\0"],
        array_values($containers));
    $failures = []; $count = 0;
    foreach ($values as $status) foreach ([false, true] as $closeEarly) foreach ([false, true] as $closed) {
        $row = snapshotObserve($status, $closeEarly, true, $closed);
        if ($row !== [1, true, 0, 0027, ['callback', 'close'], "snapshot\n"]) $failures[] = $count;
        ++$count;
    }
    return [$count, $failures, ftell($stream)];
});
echo json_encode($capture);
PHP;
        $this->assertSame([[92, [], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    /** Native integer codes preserve bytes, callback-owned closure and completion-failure precedence. */
    public function testIntegerStatusesKeepExistingCompletionContracts(): void
    {
        $script = $this->fixture().<<<'PHP'
$failures = []; $count = 0;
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
echo json_encode([$count, $failures]);
PHP;
        $this->assertSame([56, []], $this->pmssRunInlinePhpJson($script));
    }

    /** Cleanup throwables still propagate unchanged after an invalid callback result. */
    public function testMalformedStatusDoesNotSuppressCloseFaults(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([\RuntimeException::class, \Error::class] as $type) {
    $failure = new $type('close fault');
    $rows[] = snapshotObserve(null, false, true, true, $failure);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 2, [null, true, 0, 0027, ['callback', 'close'], "snapshot\n"]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept host state and pathname work; the callback writes only to a private memory stream. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('SnapshotResultFixture', ['caseStart', 'observe', 'releaseThenObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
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
function fflush($handle) { return observe('flush', $GLOBALS['flushed']); }
function fclose($handle) {
    \rewind($handle);
    $GLOBALS['bytes'] = \stream_get_contents($handle);
    return releaseThenObserve('close', $handle, $GLOBALS['closed']);
}
function snapshotObserve($status, $closeEarly, $flushed, $closed, $failure = null) {
    caseStart([], null);
    $GLOBALS['mask'] = 0027; $GLOBALS['bytes'] = '';
    $GLOBALS['flushed'] = $flushed; $GLOBALS['closed'] = $closed;
    if ($failure !== null) $GLOBALS['faults']['close'] = $failure;
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRunSnapshotLogTask', $GLOBALS['handles'],
        ['snapshot-test.php', 'PMSS_TEST_SNAPSHOT_UNUSED', '/fixture/snapshot.log', static function ($handle) use ($status, $closeEarly) {
            observe('callback');
            \fwrite($handle, "snapshot\n");
            if ($closeEarly) fclose($handle);
            return $status;
        }]);
    return [$result, $caught === $failure, $live, $GLOBALS['mask'], $GLOBALS['events'], $GLOBALS['bytes']];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/snapshot.php', 'SnapshotResultFixture');
    }
}
