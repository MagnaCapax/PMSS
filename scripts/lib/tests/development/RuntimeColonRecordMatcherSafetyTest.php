<?php
/** Verify colon-record matcher refusal and lookup order without host file access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

final class RuntimeColonRecordMatcherSafetyTest extends TestCase
{
    public function testMatcherFailureStopsBeforePathProbeOrRecordRead(): void
    {
        // Matching fixture records cannot hide a failed selector check behind a missing-row result.
        $this->assertSame(array_fill(0, 20, [null, ['match']]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['matching'] = false;
$rows = [];
foreach (['fixtur01', 'fixtur02', 'missing', 'name.with.dot', 'name-with-dash'] as $name) {
    foreach ([1, 7] as $minimum) {
        foreach ([false, true] as $skip) $rows[] = lookupObserve($name, $minimum, $skip);
    }
}
echo json_encode($rows);
PHP));
    }

    public function testInvalidSelectorsRetainTheirEarlyRefusalOrder(): void
    {
        // Empty names, colons and invalid minima short-circuit before the forbidden-byte matcher.
        $expected = array_merge(array_fill(0, 4, [null, []]), array_fill(0, 5, [null, ['match']]));
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([['', 2], ['bad:name', 2], ['fixtur01', 0], ['fixtur01', -1],
    ["bad\rname", 2], ["bad\nname", 2], ["\0fixtur01", 2], ["fixtur01\0", 2], ['bad/name', 2]] as [$name, $minimum]) {
    $rows[] = lookupObserve($name, $minimum);
}
echo json_encode($rows);
PHP));
    }

    public function testNativeMatchingPreservesFieldsPrefixAndFirstRecordPrecedence(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
// First matching rows own the result, including a short row before a later complete duplicate.
foreach ([
    [[], 2, null], [['fixtur010:x:9', 'fixtur01:x:1:2', 'fixtur01:y:3:4'], 2, ['fixtur01', 'x', '1', '2']],
    [['fixtur01:x:1:2'], 4, ['fixtur01', 'x', '1', '2']], [['fixtur01:x:1:2'], 5, null],
    [['fixtur01', 'fixtur01:'], 1, ['fixtur01', '']],
    [['fixtur01:x', 'fixtur01:x:1:2'], 4, null],
    [['', 'fixtur01 :x', false, ['fixtur01:x'], 'fixtur01: x :'], 2, ['fixtur01', ' x ', '']],
] as $index => [$records, $minimum, $expected]) {
    $GLOBALS['records'] = $records;
    foreach ([false, true] as $skip) {
        // Acquisition flags are passed through; the shim supplies the selected rows unchanged.
        $events = ['match', 'probe', ['read', '/fixture/records', FILE_IGNORE_NEW_LINES | ($skip ? FILE_SKIP_EMPTY_LINES : 0)]];
        if (lookupObserve('fixtur01', $minimum, $skip) !== [$expected, $events]) $failures[] = [$index, $skip];
    }
}
echo json_encode($failures);
PHP));
    }

    public function testUnreadablePathAndFailedCaptureKeepUnavailableResults(): void
    {
        // Failed path evidence skips acquisition; failed acquisition retains its null fallback.
        $this->assertSame([[null, ['match', 'probe']], [null, ['match', 'probe',
            ['read', '/fixture/records', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES]]]],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['readable'] = false;
$rows = [lookupObserve()];
$GLOBALS['readable'] = true;
$GLOBALS['records'] = false;
$rows[] = lookupObserve();
echo json_encode($rows);
PHP));
    }

    public function testObservationThrowablesKeepTheirIdentityAndStopLaterReads(): void
    {
        // Both throwable families must stop at the same observation without being normalized.
        $read = ['read', '/fixture/records', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES];
        $expected = [];
        foreach ([['match'], ['match', 'probe'], ['match', 'probe', $read]] as $events) {
            foreach ([0, 1] as $kind) $expected[] = [null, true, $events];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['match', 'probe', 'read'] as $phase) {
    foreach (caseKinds([$phase => 'observation fault']) as $type) {
        [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
            [__NAMESPACE__.'\\pmssColonRecordFieldsLookup', ['/fixture/records', 'fixtur01']]);
        $rows[] = [$result, $caught === $GLOBALS['faults'][$phase], $events];
    }
}
echo json_encode($rows);
PHP));
    }

    /** Intercept scripts/lib/runtime/filesystemRead.php matching, path probes and record acquisition. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('RuntimeColonRecordMatcherFixture',
            ['observe', 'operationObserve', 'caseKinds', 'warningsThrow']).<<<'PHP'
$GLOBALS['matching'] = $GLOBALS['readable'] = true;
// Synthetic records keep all observations in memory, including cases with matching account names.
$GLOBALS['records'] = ['fixtur01:x:1:2', 'fixtur02:x:3:4'];
function preg_match($pattern, $subject) {
    observe('match');
    return $GLOBALS['matching'] ? \preg_match($pattern, $subject) : false;
}
function pmssRegularFilePathIsReadable($path) { return observe('probe', $GLOBALS['readable']); }
function file($path, $flags) { return observe(['read', $path, $flags], $GLOBALS['records'], 'read'); }
function lookupObserve($name = 'fixtur01', $minimum = 2, $skip = true) {
    return operationObserve(__NAMESPACE__.'\\pmssColonRecordFieldsLookup', ['/fixture/records', $name, $minimum, $skip]);
}
warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystemRead.php', 'RuntimeColonRecordMatcherFixture');
    }
}
