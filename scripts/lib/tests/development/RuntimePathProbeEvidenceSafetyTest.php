<?php
/** Verify regular-file and lock-target path evidence without host filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime/filesystem.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimePathProbeEvidenceSafetyTest extends TestCase
{
    /** A corrupt file-type result must not reach the later symlink probe. */
    public function testMalformedRegularFileProbesRefuseBeforeSymlinkInspection(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (invalidValues() as $value) $rows[] = pathObserve('read', ['file' => $value]);
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 19, [false, [['file', '/fixture/target']]]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Neither predicate may treat an unknown symlink result as non-link evidence. */
    public function testMalformedSymlinkProbesRefuseBothPredicates(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (invalidValues() as $value) foreach (['read', 'lock'] as $kind) {
    $rows[] = pathObserve($kind, ['link' => $value]);
}
echo json_encode($rows);
PHP;
        $expected = [];
        for ($i = 0; $i < 19; ++$i) array_push($expected,
            [false, [['file', '/fixture/target'], ['link', '/fixture/target']]],
            [false, [['link', '/fixture/target']]]);
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Unknown occupancy and malformed existing-file types cannot authorize a write target. */
    public function testMalformedLockOccupancyAndFileTypesRefuse(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (invalidValues() as $value) {
    $rows[] = pathObserve('lock', ['exists' => $value]);
    $rows[] = pathObserve('lock', ['exists' => true, 'file' => $value]);
}
echo json_encode($rows);
PHP;
        $expected = [];
        for ($i = 0; $i < 19; ++$i) array_push($expected,
            [false, [['link', '/fixture/target'], ['exists', '/fixture/target']]],
            [false, [['link', '/fixture/target'], ['exists', '/fixture/target'], ['file', '/fixture/target']]]);
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Native truth tables retain exact path bytes and each predicate's original probe order. */
    public function testNativeBooleansPreserveResultsAndShortCircuitOrder(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([false, true] as $file) foreach ([false, true] as $link) foreach ([false, true] as $exists) {
    foreach (['read', 'lock'] as $kind) $rows[] = pathObserve($kind, compact('file', 'link', 'exists'), ' relative target/ ');
}
echo json_encode($rows);
PHP;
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
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Invalid raw paths must not reach any probe, even with favorable observations. */
    public function testEmptyAndNulPathsRefuseWithoutFilesystemAccess(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['', "\0", "\0/fixture", "/fixture\0", "/fix\0ture"] as $path) {
    foreach (['read', 'lock'] as $kind) $rows[] = pathObserve($kind, [], $path);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 10, [false, []]), $this->pmssRunInlinePhpJson($script));
    }

    /** Probe exceptions and errors propagate unchanged without later filesystem operations. */
    public function testProbeFaultsPreserveIdentityAndStopLaterProbes(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['read' => ['file', 'link'], 'lock' => ['link', 'exists', 'file']] as $kind => $phases) {
    foreach ($phases as $phase) foreach ([\RuntimeException::class, \Error::class] as $type) {
        $failure = new $type($phase); $GLOBALS['faults'] = [$phase => $failure];
        [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pathObserve', [$kind]);
        $rows[] = [$result, $caught === $failure, count($GLOBALS['events'])];
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame([[null, true, 1], [null, true, 1], [null, true, 2], [null, true, 2],
            [null, true, 1], [null, true, 1], [null, true, 2], [null, true, 2],
            [null, true, 3], [null, true, 3]], $this->pmssRunInlinePhpJson($script));
    }

    /** Export scripts/lib/runtime/filesystem.php predicates beside intercepted read-only probes. */
    private function fixture(): string
    {
        $namespace = 'RuntimePathProbeEvidenceFixture';
        $script = \PMSS\Testing\ProcessFixture\source($namespace, ['observe', 'operationObserve'])
            .'require '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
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
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.\pmssTestingFunctionExports(['pmssFilesystemPathHasNulByte',
            'pmssRegularFilePathIsReadable', 'pmssLockFilePathIsSafe'], $namespace);
    }
}
