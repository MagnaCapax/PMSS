<?php
/** Verify directory assurance observations and ordering without host filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeDirectoryEnsureSafetyTest extends TestCase
{
    /** Corrupt presence observations must not authorize directory creation. */
    public function testMalformedInitialProbesFailBeforeCreation(): void
    {
        $this->assertSame(array_fill(0, 17, [false, [['probe', '/fixture/directory']]]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (invalidValues() as $value) $rows[] = ensureObserve([$value, true], true);
echo json_encode($rows);
PHP));
    }

    /** Neither truthiness nor a later probe may repair a malformed creation result. */
    public function testMalformedCreationResultsFailWithoutRetry(): void
    {
        $this->assertSame(array_fill(0, 17, [false,
            [['probe', '/fixture/directory'], ['mkdir', '/fixture/directory', 0755, true]]]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (invalidValues() as $value) $rows[] = ensureObserve([false, true], $value);
echo json_encode($rows);
PHP));
    }

    /** Failed creation requires a native true from the race-recovery probe. */
    public function testMalformedFinalProbesCannotCertifyExistence(): void
    {
        $this->assertSame(array_fill(0, 17, [false, [['probe', '/fixture/directory'],
            ['mkdir', '/fixture/directory', 0755, true], ['probe', '/fixture/directory']]]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (invalidValues() as $value) $rows[] = ensureObserve([false, $value], false);
echo json_encode($rows);
PHP));
    }

    /** Preserve existing-directory, creation, race and failure results with caller-selected modes. */
    public function testNativeBooleansRetainShortCircuitOrderPathsAndModes(): void
    {
        $inputs = $expected = [];
        foreach ([0700, 0750, 0755, 0777] as $mode) {
            $probe = ['probe', ' relative directory/ '];
            $mkdir = ['mkdir', ' relative directory/ ', $mode, true];
            array_push($inputs, [[true, false], false, $mode], [[false, false], true, $mode],
                [[false, true], false, $mode], [[false, false], false, $mode]);
            array_push($expected, [true, [$probe]], [true, [$probe, $mkdir]],
                [true, [$probe, $mkdir, $probe]], [false, [$probe, $mkdir, $probe]]);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson(
            $this->fixture().'$inputs = '.var_export($inputs, true).';'.<<<'PHP'
$rows = [];
foreach ($inputs as [$presence, $created, $mode]) {
    $rows[] = ensureObserve($presence, $created, ' relative directory/ ', $mode);
}
echo json_encode($rows);
PHP));
    }

    /** Reject unusable paths before either intercepted filesystem operation. */
    public function testEmptyAndNulPathsDoNotProbeOrCreate(): void
    {
        $this->assertSame(array_fill(0, 5, [false, []]), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['', "\0", "\0/fixture", "/fixture\0", "/fix\0ture"] as $path) {
    $rows[] = ensureObserve([true], true, $path);
}
echo json_encode($rows);
PHP));
    }

    /** Exceptions and errors keep their identity and stop later operations. */
    public function testProbeAndCreationFaultsPropagateUnchanged(): void
    {
        $this->assertSame([[null, true, 1], [null, true, 1], [null, true, 2],
            [null, true, 2], [null, true, 3], [null, true, 3]], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['probe1', 'mkdir', 'probe2'] as $phase) foreach ([\RuntimeException::class, \Error::class] as $kind) {
    $failure = new $kind($phase);
    $GLOBALS['faults'] = [$phase => $failure];
    [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\ensureObserve', [[false, true], false]);
    $rows[] = [$result, $caught === $failure, count($GLOBALS['events'])];
}
echo json_encode($rows);
PHP));
    }

    /** Load scripts/lib/runtime/filesystem.php beside fully intercepted directory I/O. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('RuntimeDirectoryEnsureFixture', ['observe', 'operationObserve']).<<<'PHP'
function is_dir($path) {
    $phase = 'probe'.++$GLOBALS['probes'];
    return observe(['probe', $path], array_shift($GLOBALS['presence']), $phase);
}
function mkdir($path, $mode, $recursive) { return observe(['mkdir', $path, $mode, $recursive], $GLOBALS['created'], 'mkdir'); }
function ensureObserve(array $presence, $created, $path = '/fixture/directory', $mode = 0755) {
    $GLOBALS['presence'] = $presence; $GLOBALS['created'] = $created; $GLOBALS['probes'] = 0;
    return operationObserve(__NAMESPACE__.'\\pmssDirEnsureExists', [$path, $mode]);
}
function invalidValues() {
    return [null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'false', [], [true],
        new \stdClass(), new class { public function __toString() { throw new \RuntimeException('Unexpected conversion'); } }];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystem.php',
            'RuntimeDirectoryEnsureFixture');
    }
}
