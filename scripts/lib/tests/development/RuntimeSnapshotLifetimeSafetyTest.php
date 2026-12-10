<?php
/** Verify snapshot setup stream lifetimes without host filesystem or process-state changes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeSnapshotLifetimeSafetyTest extends TestCase
{
    /** A successful setup result cannot transfer a stream that the same operation retired. */
    public function testRetiredSetupStreamsStopBeforeTheNextStage(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([false, true] as $unlocked) foreach (['open', 'match', 'mode', 'lock'] as $phase) {
    if ($unlocked && $phase === 'lock') continue;
    $rows[] = snapshotObserve($phase, $unlocked);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([false, true] as $unlocked) foreach (['open', 'match', 'mode', 'lock'] as $index => $phase) {
            if ($unlocked && $phase === 'lock') continue;
            $expected[] = [1, true, 0, 0027, array_slice(['open', 'match', 'mode', 'lock'], 0, $index + 1), ''];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Cleanup must neither re-close the handle nor replace the original exception or error. */
    public function testRetirementPreservesSetupThrowablesAndUmaskRestoration(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['open', 'match', 'mode', 'lock'] as $phase) foreach ([\RuntimeException::class, \Error::class] as $kind) {
    $rows[] = snapshotObserve($phase, false, new $kind('setup fault'));
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (['open', 'match', 'mode', 'lock'] as $index => $phase) {
            $row = [null, true, 0, 0027, array_slice(['open', 'match', 'mode', 'lock'], 0, $index + 1), ''];
            array_push($expected, $row, $row);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Refuse invalid acquisition results before metadata, mode changes or locking. */
    public function testMalformedOpensDoNotReachMetadataOrConsumeOtherResources(): void
    {
        $script = $this->fixture().<<<'PHP'
$context = \stream_context_create();
$closed = \pmssTestingMemoryStreamCreate(); \fclose($closed);
$rows = [];
// Reuse the unrelated context so any accidental consumption is observable after every case.
foreach ([false, null, true, 0, 1.0, 'invalid', [], new \stdClass(), $context, $closed] as $opened) {
    $rows[] = snapshotObserve(null, false, null, $opened);
}
echo json_encode([$rows, is_resource($context), get_resource_type($context)]);
PHP;
        $this->assertSame([array_fill(0, 10, [1, true, 0, 0027, ['open'], '']), true, 'stream-context'],
            $this->pmssRunInlinePhpJson($script));
    }

    /** Ordinary setup retains exact binary bytes and both callback completion policies. */
    public function testLiveStreamsKeepStatusBytesLockFallbackAndCallbackOwnership(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([false, true] as $unlocked) foreach ([0, 7] as $status) foreach ([false, true] as $closeEarly) {
    $rows[] = snapshotObserve(null, $unlocked, null, 'stream', $status, $closeEarly);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([false, true] as $unlocked) foreach ([0, 7] as $status) foreach ([false, true] as $closeEarly) {
            $events = ['open', 'match', 'mode'];
            if (!$unlocked) $events[] = 'lock';
            $events[] = 'callback';
            if ($status === 0 && !$closeEarly) $events[] = 'flush';
            $events[] = 'close';
            $expected[] = [$status, true, 0, 0027, $events, "snapshot\0bytes\n"];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept every path and umask operation; only independent memory streams reach native I/O. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('SnapshotLifetimeFixture', ['caseStart', 'observe'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'.<<<'PHP'
function posix_geteuid() { return 0; }
function function_exists($name) { return $name === 'flock' ? !$GLOBALS['unlocked'] : \function_exists($name); }
function umask($mask) { $previous = $GLOBALS['mask']; $GLOBALS['mask'] = $mask; return $previous; }
function pmssResolvePathFromEnv(...$args) { return '/fixture/snapshot.log'; }
function pmssPathSegmentsAreSafe(...$args) { return true; }
function pmssLockFilePathIsSafe(...$args) { return true; }
function pmssDirEnsureExists(...$args) { return true; }
function stage($phase, $result = true) {
    // Retire before returning or throwing, just as a stream wrapper may do during setup.
    if ($GLOBALS['retire'] === $phase) \fclose($GLOBALS['stream']);
    return observe($phase, $result);
}
function fopen(...$args) { return stage('open', $GLOBALS['stream']); }
function pmssLockFileHandleMatchesPath(...$args) { return stage('match'); }
function chmod(...$args) { return stage('mode'); }
// Native probes expose accidental stale-descriptor use despite the intercepted lock and flush.
function flock($handle, $mode) { \ftell($handle); return stage('lock'); }
function fflush($handle) { \ftell($handle); return stage('flush'); }
function fclose($handle) {
    \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle); \fclose($handle);
    return stage('close');
}
function snapshotObserve($retire = null, $unlocked = false, $failure = null, $opened = 'stream', $status = 0, $closeEarly = false) {
    caseStart([], null);
    $GLOBALS['mask'] = 0027; $GLOBALS['bytes'] = ''; $GLOBALS['retire'] = $retire; $GLOBALS['unlocked'] = $unlocked;
    if ($failure !== null) $GLOBALS['faults'][$retire] = $failure;
    $GLOBALS['stream'] = $opened === 'stream' ? \pmssTestingMemoryStreamCreate() : $opened;
    // Non-stream resources stay caller-owned and must not enter the fixture's stream cleanup registry.
    if (\pmssStreamHandleIsOpen($GLOBALS['stream'])) $GLOBALS['handles'][] = $GLOBALS['stream'];
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRunSnapshotLogTask', $GLOBALS['handles'],
        ['snapshot-test.php', 'PMSS_TEST_SNAPSHOT_UNUSED', '/fixture/snapshot.log', static function ($handle) use ($status, $closeEarly) {
            observe('callback'); \fwrite($handle, "snapshot\0bytes\n");
            // A callback that closes its stream retains responsibility for completion.
            if ($closeEarly) fclose($handle);
            return $status;
        }]);
    return [$result, $caught === $failure, $live, $GLOBALS['mask'], $GLOBALS['events'], $GLOBALS['bytes']];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/snapshot.php', 'SnapshotLifetimeFixture');
    }
}
