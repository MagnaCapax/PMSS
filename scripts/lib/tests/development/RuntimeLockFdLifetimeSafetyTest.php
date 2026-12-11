<?php
/** Verify lock descriptor discovery lifetimes with intercepted observations and memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class RuntimeLockFdLifetimeSafetyTest extends TestCase
{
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
            $expected[] = [$type === null ? false : '41', '', false, true, $events];
        }
        $this->assertSame($expected, $this->observe(range(1, count(self::EVENTS)), $types));
    }

    /** Export scripts/lib/runtime/lockDescriptors.php through the unchanged runtime/locks.php facade. */
    private function observe(array $stops, array $types): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('LockFdLifetimeFixture', ['warningsThrow']).<<<'PHP'
function probe($phase, $result) {
    $GLOBALS['events'][] = $phase;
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
warningsThrow();
PHP;
        $script .= \pmssTestingFunctionExports(['pmssStreamHandleIsOpen', 'pmssLockHandleFdList',
            'pmssLockHandleExportChildCloseFds', 'pmssLockChildClosePrefix'], 'LockFdLifetimeFixture');
        $script .= 'require '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .'[$stops, $types] = '.var_export([$stops, $types], true).';'.<<<'PHP'
$rows = [];
foreach ($stops as $stop) foreach ($types as $type) {
    $GLOBALS['stream'] = \pmssTestingMemoryStreamCreate('state');
    $GLOBALS['events'] = []; $GLOBALS['stop'] = $stop;
    $GLOBALS['failure'] = $type === null ? null : new $type('observation failure');
    putenv('PMSS_UPDATE_LOCK_FDS=41');
    try {
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssLockHandleExportChildCloseFds', [$GLOBALS['stream']]);
        $rows[] = [getenv('PMSS_UPDATE_LOCK_FDS'), $caught === null ? pmssLockChildClosePrefix() : '',
            is_resource($GLOBALS['stream']), $caught === $GLOBALS['failure'], $GLOBALS['events']];
    } finally {
        if (is_resource($GLOBALS['stream'])) \fclose($GLOBALS['stream']);
    }
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
