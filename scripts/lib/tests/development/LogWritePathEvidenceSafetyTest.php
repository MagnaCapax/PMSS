<?php
/** Verify log target evidence and refusal order without host probes or writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

final class LogWritePathEvidenceSafetyTest extends InputObservationTestCase
{
    use TextContainerEvidenceTestTrait;
    public function testMatcherFailureCannotAuthorizePathProbes(): void
    {
        $this->assertSame(array_merge(...array_fill(0, 3 * 13, [[false, ['match']],
            [true, ['match', 'segments', 'target', 'directory', 'link']]])),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
// Only integer zero proves absence of forbidden bytes, even for an otherwise valid path.
foreach ([false, null, true, 1, 2, -1, '0', '1', 0.0, 1.0, [], [0], new \stdClass()] as $matchResult)
foreach (\pmssTestingFaults('pending probe fault', true) as $pending) {
    $results['match'] = $matchResult;
    $faults = array_fill_keys(['segments', 'target', 'directory', 'link'], $pending);
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log']);
    $faults = []; $results = $validResults;
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log']);
}
PHP));
    }

    public function testDirectoryAndLinkEvidenceRequireNativeBooleans(): void
    {
        $directory = ['match', 'segments', 'target', 'directory'];
        $success = [true, array_merge($directory, ['link'])];
        $this->assertSame(array_merge(array_merge(...array_fill(0, 3 * 11, [[false, $directory], $success])),
            array_merge(...array_fill(0, 11, [[false, $success[1]], $success]))),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (['directory', 'link'] as $phase) {
    // Truthy directory values and falsey link values cannot replace native evidence.
    foreach ([null, 0, 1, '', '0', '1', 0.0, 1.0, [], [1], new \stdClass()] as $value)
    foreach ($phase === 'directory' ? \pmssTestingFaults('pending link fault', true) : [null] as $pending) {
        $faults = ['link' => $pending];
        $results['directory'] = true; $results['link'] = false;
        $results[$phase] = $value;
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log']);
        $faults = []; $results = $validResults;
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log']);
    }
}
PHP));
    }

    public function testNativeRefusalsKeepTheirProbeOrder(): void
    {
        $expected = $events = [];
        foreach (['match', 'segments', 'target', 'directory', 'link'] as $phase) {
            $events[] = $phase;
            array_push($expected, ...array_merge(...array_fill(0, 3, [[false, $events],
                [true, ['match', 'segments', 'target', 'directory', 'link']]])));
        }
        $this->assertSame($expected,
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$phases = ['match', 'segments', 'target', 'directory', 'link'];
foreach ($phases as $index => $phase)
foreach (\pmssTestingFaults('pending probe fault', true) as $pending) {
    // Refusal must win even when every later boundary would throw.
    $faults = array_fill_keys(array_slice($phases, $index + 1), $pending);
    $results = ['match' => 0, 'segments' => true, 'target' => true, 'directory' => true, 'link' => false];
    $results[$phase] = $phase === 'match' ? 1 : ($phase === 'link');
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log']);
    $faults = []; $results = $validResults;
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log']);
}
PHP));
    }

    public function testNativeMatchingRetainsRawByteChecksAndTrimmedPaths(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
$results['match'] = 'native';
// Raw CR/LF/NUL rejection precedes trim; tabs and spaces retain legacy normalization.
foreach (['', '  ', "\t", "/fixture/a\n", "/fixture/a\r", "\0/fixture/a", "/fixture/a\0"] as $path)
foreach (\pmssTestingFaults('pending probe fault', true) as $pending) {
    $faults = array_fill_keys(['segments', 'target', 'directory', 'link'], $pending);
    if (operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', [$path]) !== [false, ['match']]) $rows[] = 'refusal';
    $faults = [];
    if (operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log']) !==
        [true, ['match', 'segments', 'target', 'directory', 'link']]) $rows[] = 'recovery';
}
$faults = [];
foreach ([['/fixture/events.log', '/fixture/events.log', '/fixture'],
    [" \t/fixture/events.log\t ", '/fixture/events.log', '/fixture'],
    ['events.log', 'events.log', '.'], ['./events.log', './events.log', '.'],
    ['/events.log', '/events.log', '/']] as [$path, $trimmed, $parent]) {
    $paths = [];
    if (operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', [$path]) !== [true, ['match', 'segments', 'target', 'directory', 'link']]
        || $paths !== [$trimmed, $trimmed, $parent, $parent] || $matched !== $path) $rows[] = $path;
}
PHP);
    }

    public function testObservationThrowablesRetainIdentity(): void
    {
        $expected = $events = [];
        foreach (['match', 'segments', 'target', 'directory', 'link'] as $phase) {
            $events[] = $phase;
            array_push($expected, ...array_fill(0, 6, [null, true, $events,
                [true, ['match', 'segments', 'target', 'directory', 'link']]]));
        }
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (\pmssTestingPhaseFaults(['match', 'segments', 'target', 'directory', 'link'],
    'path observation fault', 'pending probe fault') as [$phase, $failure, $faults]) {
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log']);
    $failed = [$result, $caught === $failure, $events];
    $faults = []; $results = $validResults;
    // Keep the first fault's evidence while independently observing the next call.
    $rows[] = array_merge($failed, [operationObserve(__NAMESPACE__.'\\pmssLogWritePathIsSafe', ['/fixture/events.log'])]);
}
PHP));
    }

    /** Intercept scripts/lib/log/append.php checks; the real path guard owns their ordering. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('LogWritePathEvidenceFixture', 'scripts/lib/log/append.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.
            \pmssTestingMatcherResultSource('$GLOBALS[\'results\'][\'match\'] !== \'native\'', '$GLOBALS[\'results\'][\'match\']',
                '$GLOBALS[\'matched\'] = $subject; observe(\'match\');').<<<'PHP'
$validResults = $results = ['match' => 0, 'segments' => true, 'target' => true, 'directory' => true, 'link' => false];
$paths = $faults = [];
function pmssPathSegmentsAreSafe($path, $absolute) { $GLOBALS['paths'][] = $path; return observe('segments', $GLOBALS['results']['segments']); }
function pmssLockFilePathIsSafe($path) { $GLOBALS['paths'][] = $path; return observe('target', $GLOBALS['results']['target']); }
function is_dir($path) { $GLOBALS['paths'][] = $path; return observe('directory', $GLOBALS['results']['directory']); }
function is_link($path) { $GLOBALS['paths'][] = $path; return observe('link', $GLOBALS['results']['link']); }
PHP
            , ['observe', 'operationObserve', 'operationCaptureObserve', 'warningsThrow']);
    }
}
