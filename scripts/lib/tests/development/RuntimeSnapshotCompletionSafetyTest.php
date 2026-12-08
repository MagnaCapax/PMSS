<?php
/** Verify setup and completion in scripts/lib/runtime/snapshot.php using memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeSnapshotCompletionSafetyTest extends TestCase
{
    /** Failed or malformed mode/lock results must close without collecting or flushing. */
    public function testInvalidLockResultsSkipCollectionAndRestoreUmask(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['mode', 'lock'] as $phase) {
    foreach ([false, null, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '1', 'true', [], [true], new \stdClass()] as $status) {
        $rows[] = snapshotObserve(0, false, [$phase => $status]);
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 30, $this->row(1, ['open', 'close'], '')),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Neither failed nor malformed completion observations can certify success. */
    public function testInvalidFlushAndCloseResultsReturnFailure(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['flush', 'close'] as $phase) {
    foreach ([false, null, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '1', 'true', [], [true], new \stdClass()] as $status) {
        $rows[] = snapshotObserve(0, false, [$phase => $status]);
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 30, $this->row(1, ['open', 'callback', 'flush', 'close'])),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Preserve successful bytes and the legacy fallback when locking is unavailable. */
    public function testSuccessfulCompletionKeepsBytesWithAndWithoutLocking(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([false, true] as $unlocked) {
    $GLOBALS['unlocked'] = $unlocked;
    $rows[] = snapshotObserve();
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 2, $this->row(0, ['open', 'callback', 'flush', 'close'])),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Existing failures retain their code even when cleanup also reports failure. */
    public function testNonzeroCallbackStatusesRetainPrecedence(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([-1, 1, 7, 255] as $status) $rows[] = snapshotObserve($status, false, ['flush' => false, 'close' => false]);
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([-1, 1, 7, 255] as $status) $expected[] = $this->row($status, ['open', 'callback', 'close']);
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** A callback may close its own stream; do not flush or close that handle again. */
    public function testCallbackOwnedClosureRetainsStatus(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode([snapshotObserve(0, true), snapshotObserve(7, true)]);
PHP;
        $this->assertSame([$this->row(0, ['open', 'callback', 'close']), $this->row(7, ['open', 'callback', 'close'])],
            $this->pmssRunInlinePhpJson($script));
    }

    /** Close still runs after throws; its own throwable keeps normal finally precedence. */
    public function testThrowablesRetainIdentityCleanupAndUmaskRestoration(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['callback', 'flush', 'close', 'callback+close', 'flush+close'] as $case) {
    foreach ([\RuntimeException::class, \Error::class] as $type) {
        $faults = [];
        foreach (explode('+', $case) as $phase) $faults[$phase] = new $type($phase);
        $rows[] = snapshotObserve(0, false, [], $faults);
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (['callback', 'flush', 'close', 'callback+close', 'flush+close'] as $case) {
            $callbackFailed = strpos($case, 'callback') === 0;
            $row = $this->row(null, $callbackFailed ? ['open', 'callback', 'close'] : ['open', 'callback', 'flush', 'close'],
                $callbackFailed ? '' : "snapshot\n");
            array_push($expected, $row, $row);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Keep status, exact throwable identity, leaks, umask, ordering and bytes in each observation. */
    private function row($status, array $events, string $bytes = "snapshot\n"): array
    {
        return [$status, true, 0, 0027, $events, $bytes];
    }

    /** Stub pathname work and process state; only private memory streams reach native I/O. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('RuntimeSnapshotCompletionFixture', ['caseStart', 'observe', 'releaseThenObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/runtime.php', true).';'.<<<'PHP'
function posix_geteuid() { return 0; }
function function_exists($name) { return $name === 'flock' ? !($GLOBALS['unlocked'] ?? false) : \function_exists($name); }
function umask($mask) { $old = $GLOBALS['mask']; $GLOBALS['mask'] = $mask; return $old; }
function pmssResolvePathFromEnv(...$args) { return '/fixture/snapshot.log'; }
function pmssPathSegmentsAreSafe(...$args) { return true; }
function pmssLockFilePathIsSafe(...$args) { return true; }
function pmssDirEnsureExists(...$args) { return true; }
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
function snapshotObserve($status = 0, $closeEarly = false, $statuses = [], $faults = []) {
    caseStart([], null);
    $GLOBALS['mask'] = 0027; $GLOBALS['bytes'] = '';
    $GLOBALS['statuses'] = $statuses; $GLOBALS['faults'] = $faults;
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRunSnapshotLogTask', $GLOBALS['handles'],
        ['snapshot-test.php', 'PMSS_TEST_SNAPSHOT_UNUSED', '/fixture/snapshot.log', static function ($handle) use ($status, $closeEarly) {
            observe('callback');
            \fwrite($handle, "snapshot\n");
            if ($closeEarly) fclose($handle);
            return $status;
        }]);
    return [$result, $caught === ($faults['close'] ?? $faults['flush'] ?? $faults['callback'] ?? null),
        $live, $GLOBALS['mask'], $GLOBALS['events'], $GLOBALS['bytes']];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/snapshot.php', 'RuntimeSnapshotCompletionFixture');
    }
}
