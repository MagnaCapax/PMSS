<?php
/** Verify snapshot setup stream lifetimes without host filesystem or process-state changes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/RuntimeSnapshotFixture.php';

class RuntimeSnapshotLifetimeSafetyTest extends InputObservationTestCase
{
    use RuntimeSnapshotFixture;

    /** A successful setup result cannot transfer a stream that the same operation retired. */
    public function testRetiredSetupStreamsStopBeforeTheNextStage(): void
    {
        $expected = [];
        foreach ([false, true] as $unlocked) foreach (['open', 'match', 'mode', 'lock'] as $index => $phase) {
            if ($unlocked && $phase === 'lock') continue;
            $expected[] = [1, true, 0, 0027, array_slice(['open', 'match', 'mode', 'lock'], 0, $index + 1), ''];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
foreach ([false, true] as $unlocked) foreach (['open', 'match', 'mode', 'lock'] as $phase) {
    if ($unlocked && $phase === 'lock') continue;
    $rows[] = snapshotObserve($phase, $unlocked);
}
PHP)
        ));
    }

    /** Cleanup must neither re-close the handle nor replace the original exception or error. */
    public function testRetirementPreservesSetupThrowablesAndUmaskRestoration(): void
    {
        $expected = [];
        foreach (['open', 'match', 'mode', 'lock'] as $index => $phase) {
            $row = [null, true, 0, 0027, array_slice(['open', 'match', 'mode', 'lock'], 0, $index + 1), ''];
            array_push($expected, $row, $row);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
foreach (['open', 'match', 'mode', 'lock'] as $phase) foreach ([\RuntimeException::class, \Error::class] as $kind) {
    $rows[] = snapshotObserve($phase, false, new $kind('setup fault'));
}
PHP)
        ));
    }

    /** Retired setup skips every armed later boundary; the original fault and next-call state survive. */
    public function testRetiredSetupSkipsPendingFaultsAndPermitsRecovery(): void
    {
        $expected = [];
        foreach ([false, true] as $unlocked) foreach (['open', 'match', 'mode', 'lock'] as $index => $phase) {
            if ($unlocked && $phase === 'lock') continue;
            $events = $unlocked ? ['open', 'match', 'mode'] : ['open', 'match', 'mode', 'lock'];
            foreach ([1, null, null] as $status) foreach ([0, 1] as $pending) {
                $expected[] = [[$status, true, 0, 0027, array_slice($events, 0, $index + 1), ''],
                    [0, true, 0, 0027, array_merge($events, ['callback', 'flush', 'close']), "snapshot\0bytes\n"]];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
foreach ([false, true] as $unlocked) foreach (['open', 'match', 'mode', 'lock'] as $index => $phase) {
    if ($unlocked && $phase === 'lock') continue;
    foreach ([null, new \RuntimeException('setup fault'), new \Error('setup fault')] as $failure) {
        foreach ([\RuntimeException::class, \Error::class] as $kind) {
            $pending = array_fill_keys(array_slice(['open', 'match', 'mode', 'lock', 'callback', 'flush', 'close'], $index + 1),
                new $kind('pending stage'));
            $failed = snapshotObserve($phase, $unlocked, $failure, 'stream', 0, false, $pending);
            $rows[] = [$failed, snapshotObserve(null, $unlocked)];
        }
    }
}
PHP
        )));
    }

    /** Refuse invalid acquisition results before metadata, mode changes or locking. */
    public function testMalformedOpensDoNotReachMetadataOrConsumeOtherResources(): void
    {
        $this->assertSame([array_fill(0, 10, [1, true, 0, 0027, ['open'], '']), true, 'stream-context'],
            $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
// Reuse the unrelated context so any accidental consumption is observable after every case.
foreach ([false, null, true, 0, 1.0, 'invalid', [], new \stdClass(), $context, $closed] as $opened) {
    $rows[] = snapshotObserve(null, false, null, $opened);
}
PHP, '[$rows, is_resource($context), get_resource_type($context)]', '$context = \\stream_context_create();
$closed = \\pmssTestingMemoryStreamCreate(); \\fclose($closed);
$rows = [];')
        ));
    }

    /** Ordinary setup retains exact binary bytes and both callback completion policies. */
    public function testLiveStreamsKeepStatusBytesLockFallbackAndCallbackOwnership(): void
    {
        $expected = [];
        foreach ([false, true] as $unlocked) foreach ([0, 7] as $status) foreach ([false, true] as $closeEarly) {
            $events = ['open', 'match', 'mode'];
            if (!$unlocked) $events[] = 'lock';
            $events[] = 'callback';
            if ($status === 0 && !$closeEarly) $events[] = 'flush';
            $events[] = 'close';
            $expected[] = [$status, true, 0, 0027, $events, "snapshot\0bytes\n"];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
foreach ([false, true] as $unlocked) foreach ([0, 7] as $status) foreach ([false, true] as $closeEarly) {
    $rows[] = snapshotObserve(null, $unlocked, null, 'stream', $status, $closeEarly);
}
PHP)
        ));
    }

    /** Intercept every path and umask operation; only independent memory streams reach native I/O. */
    private function fixture(): string
    {
        return $this->snapshotFixtureSource('SnapshotLifetimeFixture', ['caseStart', 'observe'], <<<'PHP'
function function_exists($name) { return $name === 'flock' ? !$GLOBALS['unlocked'] : \function_exists($name); }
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
function snapshotObserve($retire = null, $unlocked = false, $failure = null, $opened = 'stream', $status = 0, $closeEarly = false, $pending = []) {
    caseStart([], null);
    $GLOBALS['mask'] = 0027; $GLOBALS['bytes'] = ''; $GLOBALS['retire'] = $retire; $GLOBALS['unlocked'] = $unlocked;
    $GLOBALS['faults'] = $pending;
    if ($failure !== null) $GLOBALS['faults'][$retire] = $failure;
    $GLOBALS['stream'] = $opened === 'stream' ? \pmssTestingMemoryStreamCreate() : $opened;
    // Non-stream resources stay caller-owned and must not enter the fixture's stream cleanup registry.
    if (\pmssStreamHandleIsOpen($GLOBALS['stream'])) $GLOBALS['handles'][] = $GLOBALS['stream'];
    return snapshotCapture($status, $closeEarly, "snapshot\0bytes\n", $failure);
}
PHP
        );
    }
}
