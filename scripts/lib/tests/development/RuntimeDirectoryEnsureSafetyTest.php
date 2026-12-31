<?php
/** Verify directory assurance observations and ordering without host filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class RuntimeDirectoryEnsureSafetyTest extends CaseRowsTestCase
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

    /** Terminal probe/creation observations must bypass pending creation and race-recovery faults. */
    public function testTerminalObservationsBypassPendingCreationAndRecoveryFaults(): void
    {
        $probe = ['probe', '/fixture/directory'];
        $mkdir = ['mkdir', '/fixture/directory', 0755, true];
        $expected = [];
        foreach (array_merge(array_fill(0, 17, false), [true]) as $success) {
            foreach ([[$probe], [$probe, $mkdir]] as $events) {
                array_push($expected, ...array_fill(0, 3, [$success, $events]));
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (array_merge(invalidValues(), [true]) as $value) {
    foreach (['probe1', 'mkdir'] as $stage)
    foreach ([null, new \RuntimeException('pending directory fault'), new \Error('pending directory fault')] as $pending) {
        $GLOBALS['faults'] = array_fill_keys($stage === 'probe1' ? ['mkdir', 'probe2'] : ['probe2'], $pending);
        $rows[] = $stage === 'probe1' ? ensureObserve([$value, true], true) : ensureObserve([false, true], $value);
    }
}
PHP)));
    }

    /** Rejected observations must leave conversion hooks and caller-owned resources untouched at every stage. */
    public function testContainerObservationsCannotAuthorizeCreationOrCertifyExistence(): void
    {
        $probe = ['probe', '/fixture/directory'];
        $mkdir = ['mkdir', '/fixture/directory', 0755, true];
        $this->assertSame([[array_merge(...array_fill(0, 9, [
            [false, [$probe]], [false, [$probe, $mkdir]], [false, [$probe, $mkdir, $probe]],
        ])), true, 0], true, false, 0, 0, 0],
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
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), $inputs, <<<'PHP'
    [$presence, $created, $mode] = $case;
    $rows[] = ensureObserve($presence, $created, ' relative directory/ ', $mode);
PHP));
    }

    /** Reject unusable paths before either intercepted filesystem operation. */
    public function testEmptyAndNulPathsDoNotProbeOrCreate(): void
    {
        $this->assertSame(array_fill(0, 15, [false, []]), $this->pmssRunCaseRowsFixture($this->fixture(),
            ['', "\0", "\0/fixture", "/fixture\0", "/fix\0ture"], <<<'PHP'
    foreach (\pmssTestingFaults('pending directory probe', true) as $pending) {
        $GLOBALS['faults'] = array_fill_keys(['probe1', 'mkdir', 'probe2'], $pending);
        $rows[] = ensureObserve([true], true, $case);
    }
PHP));
    }

    /** Exceptions and errors keep their identity even with later creation/recovery faults armed. */
    public function testProbeAndCreationFaultsPropagateUnchanged(): void
    {
        $probe = ['probe', '/fixture/directory'];
        $mkdir = ['mkdir', '/fixture/directory', 0755, true];
        $this->assertSame(array_merge(array_fill(0, 6, [null, true, [$probe]]),
            array_fill(0, 6, [null, true, [$probe, $mkdir]]), array_fill(0, 6, [null, true, [$probe, $mkdir, $probe]])),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['probe1', 'mkdir', 'probe2'] as $index => $phase) {
    foreach (\pmssTestingFaultPairs('first directory fault', 'pending directory fault') as [$failure, $pending]) {
        $GLOBALS['faults'] = [$phase => $failure] + array_fill_keys(array_slice(['probe1', 'mkdir', 'probe2'], $index + 1), $pending);
        [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\ensureObserve', [[false, true], false]);
        $rows[] = [$result, $caught === $failure, $GLOBALS['events']];
    }
}
PHP)));
    }

    /** Load scripts/lib/runtime/filesystem.php beside fully intercepted directory I/O. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeDirectoryEnsureFixture', 'scripts/lib/runtime/filesystem.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/processFailureFixture.php'), true).';'.<<<'PHP'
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
            , ['observe', 'operationObserve']);
    }
}
