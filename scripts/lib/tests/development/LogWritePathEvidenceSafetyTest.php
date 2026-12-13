<?php
/** Verify log target evidence and refusal order without host probes or writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class LogWritePathEvidenceSafetyTest extends TestCase
{
    public function testMatcherFailureCannotAuthorizePathProbes(): void
    {
        $this->assertSame(array_fill(0, 13, [false, ['match']]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
// Only integer zero proves absence of forbidden bytes, even for an otherwise valid path.
foreach ([false, null, true, 1, 2, -1, '0', '1', 0.0, 1.0, [], [0], new \stdClass()] as $value) {
    $results['match'] = $value;
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log']);
}
echo json_encode($rows);
PHP));
    }

    public function testDirectoryAndLinkEvidenceRequireNativeBooleans(): void
    {
        $directory = ['match', 'segments', 'target', 'directory'];
        $this->assertSame(array_merge(array_fill(0, 11, [false, $directory]),
            array_fill(0, 11, [false, array_merge($directory, ['link'])])),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['directory', 'link'] as $phase) {
    // Truthy directory values and falsey link values cannot replace native evidence.
    foreach ([null, 0, 1, '', '0', '1', 0.0, 1.0, [], [1], new \stdClass()] as $value) {
        $results['directory'] = true; $results['link'] = false;
        $results[$phase] = $value;
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log']);
    }
}
echo json_encode($rows);
PHP));
    }

    public function testNativeRefusalsKeepTheirProbeOrder(): void
    {
        $this->assertSame([[false, ['match']], [false, ['match', 'segments']],
            [false, ['match', 'segments', 'target']], [false, ['match', 'segments', 'target', 'directory']],
            [false, ['match', 'segments', 'target', 'directory', 'link']]],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['match', 'segments', 'target', 'directory', 'link'] as $phase) {
    $results = ['match' => 0, 'segments' => true, 'target' => true, 'directory' => true, 'link' => false];
    $results[$phase] = $phase === 'match' ? 1 : ($phase === 'link');
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log']);
}
echo json_encode($rows);
PHP));
    }

    public function testNativeMatchingRetainsRawByteChecksAndTrimmedPaths(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
$results['match'] = 'native';
// Raw CR/LF/NUL rejection precedes trim; tabs and spaces retain legacy normalization.
foreach (['', '  ', "\t", "/fixture/a\n", "/fixture/a\r", "\0/fixture/a", "/fixture/a\0"] as $path) {
    if (operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', [$path]) !== [false, ['match']]) $failures[] = 'refusal';
}
foreach ([['/fixture/events.log', '/fixture/events.log', '/fixture'],
    [" \t/fixture/events.log\t ", '/fixture/events.log', '/fixture'],
    ['events.log', 'events.log', '.'], ['./events.log', './events.log', '.'],
    ['/events.log', '/events.log', '/']] as [$path, $trimmed, $parent]) {
    $paths = [];
    $observation = operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', [$path]);
    if ($observation !== [true, ['match', 'segments', 'target', 'directory', 'link']]
        || $paths !== [$trimmed, $trimmed, $parent, $parent] || $matched !== $path) $failures[] = $path;
}
echo json_encode($failures);
PHP));
    }

    public function testObservationThrowablesRetainIdentity(): void
    {
        $expected = $events = [];
        foreach (['match', 'segments', 'target', 'directory', 'link'] as $phase) {
            $events[] = $phase;
            foreach ([0, 1] as $kind) $expected[] = [null, true, $events];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['match', 'segments', 'target', 'directory', 'link'] as $phase) {
    foreach (caseKinds([$phase => 'path observation fault']) as $kind) {
        [[$value, $caught], $events] = operationObserve('pmssTestingOperationCapture',
            [__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log']]);
        $rows[] = [$value, $caught === $faults[$phase], $events];
    }
}
echo json_encode($rows);
PHP));
    }

    /** Intercept scripts/lib/log/append.php checks; the real path guard owns their ordering. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('LogWritePathEvidenceFixture',
            ['observe', 'operationObserve', 'caseKinds', 'warningsThrow']).<<<'PHP'
$results = ['match' => 0, 'segments' => true, 'target' => true, 'directory' => true, 'link' => false];
$paths = $faults = [];
function preg_match($pattern, $path) {
    $GLOBALS['matched'] = $path;
    observe('match');
    return $GLOBALS['results']['match'] === 'native' ? \preg_match($pattern, $path) : $GLOBALS['results']['match'];
}
function pmssPathSegmentsAreSafe($path, $absolute) { $GLOBALS['paths'][] = $path; return observe('segments', $GLOBALS['results']['segments']); }
function pmssLockFilePathIsSafe($path) { $GLOBALS['paths'][] = $path; return observe('target', $GLOBALS['results']['target']); }
function is_dir($path) { $GLOBALS['paths'][] = $path; return observe('directory', $GLOBALS['results']['directory']); }
function is_link($path) { $GLOBALS['paths'][] = $path; return observe('link', $GLOBALS['results']['link']); }
warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/log/append.php', 'LogWritePathEvidenceFixture');
    }
}
