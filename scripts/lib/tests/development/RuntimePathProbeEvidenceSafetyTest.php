<?php
/** Verify regular-file and lock-target path evidence without host filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class RuntimePathProbeEvidenceSafetyTest extends InputObservationTestCase
{
    /** A corrupt file-type result must bypass even a faulting later symlink probe. */
    public function testMalformedRegularFileProbesRefuseBeforeSymlinkInspection(): void
    {
        $this->assertSame(array_fill(0, 57, [false, [['file', '/fixture/target']]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (invalidValues() as $value) foreach (\pmssTestingFaults('pending symlink fault', true) as $pending) {
    $GLOBALS['faults'] = ['link' => $pending];
    $rows[] = pathObserve('read', ['file' => $value]);
}
PHP)));
    }

    /** Neither predicate may treat an unknown symlink result as non-link evidence. */
    public function testMalformedSymlinkProbesRefuseBothPredicates(): void
    {
        $this->assertSame(array_merge(...array_fill(0, 57, [
            [false, [['file', '/fixture/target'], ['link', '/fixture/target']]],
            [false, [['link', '/fixture/target']]]])),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (invalidValues() as $value) foreach (\pmssTestingFaults('pending lock probe', true) as $pending) {
    foreach (['read', 'lock'] as $kind) {
        $GLOBALS['faults'] = $kind === 'lock' ? array_fill_keys(['exists', 'file'], $pending) : [];
        $rows[] = pathObserve($kind, ['link' => $value]);
    }
}
PHP)));
    }

    /** Unknown occupancy and malformed existing-file types cannot authorize a write target. */
    public function testMalformedLockOccupancyAndFileTypesRefuse(): void
    {
        $this->assertSame(array_merge(...array_fill(0, 57, [
            [false, [['link', '/fixture/target'], ['exists', '/fixture/target']]],
            [false, [['link', '/fixture/target'], ['exists', '/fixture/target'], ['file', '/fixture/target']]]])),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (invalidValues() as $value) foreach (\pmssTestingFaults('pending file probe', true) as $pending) {
    $GLOBALS['faults'] = ['file' => $pending];
    $rows[] = pathObserve('lock', ['exists' => $value]);
    $GLOBALS['faults'] = [];
    $rows[] = pathObserve('lock', ['exists' => true, 'file' => $value]);
}
PHP)));
    }

    /** Native truth tables retain exact path bytes and each predicate's original probe order. */
    public function testNativeBooleansPreserveResultsAndShortCircuitOrder(): void
    {
        $expected = []; $path = ' relative target/ ';
        foreach ([false, true] as $file) foreach ([false, true] as $link) foreach ([false, true] as $exists) {
            $events = [['file', $path]];
            if ($file) $events[] = ['link', $path];
            $expected[] = [$file && !$link, $events];
            $events = [['link', $path]];
            if (!$link) $events[] = ['exists', $path];
            if (!$link && $exists) $events[] = ['file', $path];
            $expected[] = [!$link && (!$exists || $file), $events];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, true] as $file) foreach ([false, true] as $link) foreach ([false, true] as $exists) {
    foreach (['read', 'lock'] as $kind) $rows[] = pathObserve($kind, compact('file', 'link', 'exists'), ' relative target/ ');
}
PHP)));
    }

    /** Invalid raw paths must not reach any probe, even with favorable observations. */
    public function testEmptyAndNulPathsRefuseWithoutFilesystemAccess(): void
    {
        $this->assertSame(array_fill(0, 30, [false, []]), $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['', "\0", "\0/fixture", "/fixture\0", "/fix\0ture"] as $path) {
    foreach (['read', 'lock'] as $kind) foreach (\pmssTestingFaults('pending path fault', true) as $pending) {
        $GLOBALS['faults'] = array_fill_keys(['file', 'link', 'exists'], $pending);
        $rows[] = pathObserve($kind, [], $path);
    }
}
PHP)));
    }

    /** Probe exceptions and errors retain exact identity and event prefixes despite pending faults. */
    public function testProbeFaultsPreserveIdentityAndStopLaterProbes(): void
    {
        $expected = [];
        foreach ([['file', 'link'], ['link', 'exists', 'file']] as $phases) {
            foreach ($phases as $index => $phase) {
                $events = array_map(static function ($name) { return [$name, '/fixture/target']; }, array_slice($phases, 0, $index + 1));
                array_push($expected, ...array_fill(0, 6, [null, true, $events]));
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['read' => ['file', 'link'], 'lock' => ['link', 'exists', 'file']] as $kind => $phases) {
    foreach ($phases as $index => $phase) {
        foreach (\pmssTestingFaultPairs('first path fault', 'pending path fault') as [$failure, $pending]) {
            $GLOBALS['faults'] = [$phase => $failure] + array_fill_keys(array_slice($phases, $index + 1), $pending);
            [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pathObserve', [$kind]);
            $rows[] = [$result, $caught === $failure, $GLOBALS['events']];
        }
    }
}
PHP)));
    }

    /** Load scripts/lib/runtime/filesystem.php beside intercepted read-only probes. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimePathProbeEvidenceFixture', 'scripts/lib/runtime/filesystem.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/processFailureFixture.php'), true).';'.<<<'PHP'
function is_file($path) { return observe(['file', $path], $GLOBALS['probes']['file'], 'file'); }
function is_link($path) { return observe(['link', $path], $GLOBALS['probes']['link'], 'link'); }
function file_exists($path) { return observe(['exists', $path], $GLOBALS['probes']['exists'], 'exists'); }
function pathObserve($kind, array $probes = [], $path = '/fixture/target') {
    $GLOBALS['probes'] = array_replace(['file' => true, 'link' => false, 'exists' => true], $probes);
    return operationObserve(__NAMESPACE__.'\\'.($kind === 'read' ? 'pmssRegularFilePathIsReadable' : 'pmssLockFilePathIsSafe'), [$path]);
}
function invalidValues() {
    return [null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'false', [], [true],
        new \stdClass(), \stream_context_create(), \pmssTestingStringableValue('0'),
        \pmssTestingStringableValue('0', new \RuntimeException('Unexpected conversion'))];
}
PHP
            , ['observe', 'operationObserve']);
    }
}
