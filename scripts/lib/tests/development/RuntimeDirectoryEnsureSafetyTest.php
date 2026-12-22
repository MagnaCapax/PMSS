<?php
/** Verify directory assurance observations and ordering without host filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class RuntimeDirectoryEnsureSafetyTest extends TextContainerTestCase
{
    /** Corrupt presence observations must not authorize directory creation. */
    public function testMalformedInitialProbesFailBeforeCreation(): void
    {
        $this->assertSame(array_fill(0, 17, [false, [['probe', '/fixture/directory']]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (invalidValues() as $value) $rows[] = ensureObserve([$value, true], true);
PHP)));
    }

    /** Neither truthiness nor a later probe may repair a malformed creation result. */
    public function testMalformedCreationResultsFailWithoutRetry(): void
    {
        $this->assertSame(array_fill(0, 17, [false,
            [['probe', '/fixture/directory'], ['mkdir', '/fixture/directory', 0755, true]]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (invalidValues() as $value) $rows[] = ensureObserve([false, true], $value);
PHP)));
    }

    /** Failed creation requires a native true from the race-recovery probe. */
    public function testMalformedFinalProbesCannotCertifyExistence(): void
    {
        $this->assertSame(array_fill(0, 17, [false, [['probe', '/fixture/directory'],
            ['mkdir', '/fixture/directory', 0755, true], ['probe', '/fixture/directory']]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (invalidValues() as $value) $rows[] = ensureObserve([false, $value], false);
PHP)));
    }

    /** Rejected observations must leave conversion hooks and caller-owned resources untouched at every stage. */
    public function testContainerObservationsCannotAuthorizeCreationOrCertifyExistence(): void
    {
        $probe = ['probe', '/fixture/directory'];
        $mkdir = ['mkdir', '/fixture/directory', 0755, true];
        $expected = [];
        foreach (range(1, 9) as $index) {
            array_push($expected, [false, [$probe]], [false, [$probe, $mkdir]],
                [false, [$probe, $mkdir, $probe]]);
        }
        $this->assertSame([[$expected, true, 0], true, false, 0, 0, 0],
            $this->pmssRunTextContainerRowsFixture($this->fixture(), '1', <<<'PHP'
    // Nonempty bytes expose accidental consumption before the shared fixture closes its stream.
    \fwrite($stream, 'directory evidence'); \rewind($stream);
    foreach ($containers as $value) {
        $rows[] = ensureObserve([$value, true], true);
        $rows[] = ensureObserve([false, true], $value);
        $rows[] = ensureObserve([false, $value], false);
    }
PHP
                , [], 'Unexpected directory observation conversion', '[$rows, is_resource($stream), \\ftell($stream)]'));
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
            $this->fixture().\pmssTestingCaseRowsSource($inputs, <<<'PHP'
    [$presence, $created, $mode] = $case;
    $rows[] = ensureObserve($presence, $created, ' relative directory/ ', $mode);
PHP)));
    }

    /** Reject unusable paths before either intercepted filesystem operation. */
    public function testEmptyAndNulPathsDoNotProbeOrCreate(): void
    {
        $this->assertSame(array_fill(0, 5, [false, []]), $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['', "\0", "\0/fixture", "/fixture\0", "/fix\0ture"] as $path) {
    $rows[] = ensureObserve([true], true, $path);
}
PHP)));
    }

    /** Exceptions and errors keep their identity and stop later operations. */
    public function testProbeAndCreationFaultsPropagateUnchanged(): void
    {
        $this->assertSame([[null, true, 1], [null, true, 1], [null, true, 2],
            [null, true, 2], [null, true, 3], [null, true, 3]], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (operationFaultRows(array_combine(['probe1', 'mkdir', 'probe2'], ['probe1', 'mkdir', 'probe2']),
    __NAMESPACE__.'\\ensureObserve', [[false, true], false]) as [$result, $identity, $events]) {
    $rows[] = [$result, $identity, count($events)];
}
PHP)));
    }

    /** Load scripts/lib/runtime/filesystem.php beside fully intercepted directory I/O. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeDirectoryEnsureFixture', 'scripts/lib/runtime/filesystem.php', <<<'PHP'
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
        new \stdClass(), \pmssTestingStringableValue('', new \RuntimeException('Unexpected conversion'))];
}
PHP
            , ['observe', 'operationObserve', 'operationFaultRows']);
    }
}
