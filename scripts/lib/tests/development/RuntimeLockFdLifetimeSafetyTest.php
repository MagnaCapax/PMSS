<?php
/** Verify lock descriptor discovery lifetimes with intercepted observations and memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';

final class RuntimeLockFdLifetimeSafetyTest extends InputObservationTestCase
{
    use TextContainerEvidenceTestTrait;
    /** Retired streams invalidate even earlier matches, without another probe or a stale export. */
    public function testRetirementAtEveryObservationClearsTheExport(): void
    {
        $this->assertLifetimes([null]);
    }

    /** Callback throwables retain their identity after retirement; later observations never run. */
    public function testRetirementFaultsPropagateUnchanged(): void
    {
        $this->assertLifetimes([\RuntimeException::class, \Error::class]);
    }

    /** Live streams retain descriptor ordering, deduplication, prefix bytes and caller ownership. */
    public function testLiveStreamsPreserveDescriptorProjection(): void
    {
        $this->assertSame([['3,9', 'exec 3>&- 9>&-; ', true, true, self::EVENTS]],
            $this->observe([0], [null]));
    }

    private const EVENTS = ['directory', 'handle', 'scan', '9', '4', '3', '03', '9'];

    private function assertLifetimes(array $types): void
    {
        $expected = [];
        foreach (range(1, count(self::EVENTS)) as $stop) foreach ($types as $type) {
            $events = array_slice(self::EVENTS, 0, $stop);
            $events[] = 'close';
            // A thrown observation never reaches publication; ordinary refusal clears the old export.
            array_push($expected, ...array_fill(0, 3, [
                [$type === null ? false : '41', '', false, true, $events],
                ['3,9', 'exec 3>&- 9>&-; ', true, true, self::EVENTS],
            ]));
        }
        $this->assertSame($expected, $this->observe(range(1, count(self::EVENTS)), $types, true));
    }

    /** Load scripts/lib/runtime/lockDescriptors.php beside intercepted lifetime observations. */
    private function observe(array $stops, array $types, bool $recovery = false): array
    {
        return $this->pmssRunObservationRowsFixture($this->pmssObservationFixture('LockFdLifetimeFixture', 'scripts/lib/runtime/lockDescriptors.php', <<<'PHP'
function probe($phase, $result) {
    $GLOBALS['events'][] = $phase;
    fault(count($GLOBALS['events']));
    if (count($GLOBALS['events']) === $GLOBALS['stop']) {
        \pmssTestingMemoryStreamClose($GLOBALS['stream'], $GLOBALS['events'], $GLOBALS['failure'], true, 'close');
    }
    return $result;
}
function is_dir($path) { return probe('directory', true); }
function fstat($handle) {
    // Native stream inspection makes any stale-handle use observable, even under error suppression.
    \stream_get_meta_data($handle);
    return probe('handle', ['dev' => 7, 'ino' => 19]);
}
function pmssDirectoryEntriesRead($path) { return probe('scan', ['1', 'name', '9', '4', '3', '03', '9']); }
function stat($path) {
    \stream_get_meta_data($GLOBALS['stream']);
    $entry = basename($path);
    return probe($entry, ['dev' => 7, 'ino' => $entry === '4' ? 20 : 19]);
}
PHP
            , ['warningsThrow', 'fault'], ['filesystemStream.php'])
            .'require '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'
            .'[$stops, $types, $recovery, $probeCount] = '.var_export([$stops, $types, $recovery, count(self::EVENTS)], true).';', <<<'PHP'
foreach ($stops as $initialStop) foreach ($types as $type)
foreach ($recovery ? \pmssTestingFaults('pending descriptor fault', true) : [null] as $pending) {
    $observations = [];
    putenv('PMSS_UPDATE_LOCK_FDS=41');
    foreach ($recovery ? [[$initialStop, $type], [0, null]] : [[$initialStop, $type]] as [$stop, $kind]) {
        $GLOBALS['stream'] = \pmssTestingMemoryStreamCreate('state');
        \fseek($GLOBALS['stream'], 2);
        $GLOBALS['events'] = [];
        $GLOBALS['failure'] = $kind === null ? null : new $kind('observation failure');
        // Positional keys distinguish repeated fd names; retirement adds one close event.
        $GLOBALS['faults'] = $stop === 0 ? [] : array_fill_keys(range($stop + 1, $probeCount + 1), $pending);
        try {
            [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssLockHandleExportChildCloseFds', [$GLOBALS['stream']]);
            $observations[] = [getenv('PMSS_UPDATE_LOCK_FDS'), $caught === null ? pmssLockChildClosePrefix() : '',
                is_resource($GLOBALS['stream']) && \ftell($GLOBALS['stream']) === 2,
                $caught === $GLOBALS['failure'], $GLOBALS['events']];
        } finally {
            \pmssTestingStreamLeaksClose([$GLOBALS['stream']]);
        }
    }
    $rows[] = $recovery ? $observations : $observations[0];
}
PHP);
    }
}
