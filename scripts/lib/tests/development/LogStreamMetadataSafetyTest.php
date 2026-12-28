<?php
/** Verify native log stream identities before console mirroring can be suppressed. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class LogStreamMetadataSafetyTest extends InputObservationTestCase
{
    /** Captured traces retain values, faults, reference outputs and caller-owned streams. */
    public function testCapturedObserverResetsTraceWithoutClosingCallerResources(): void
    {
        $this->assertSame(array_fill(0, 10, [true, true, true, true, ['call']]), $this->pmssRunInlinePhpJson(
            \PMSS\Testing\ProcessFixture\source('CapturedObserverFixture', ['observe', 'operationCaptureObserve']).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate('untouched');
foreach ([null, false, 0, '', [], ['nested' => [null]], new \stdClass(), $stream, new \RuntimeException('fixture'), new \Error('fixture')] as $value) {
    $GLOBALS['events'] = ['stale']; $argument = null;
    [$result, $caught, $events] = operationCaptureObserve(static function (&$argument, $value) {
        $argument = $value; observe('call'); if ($value instanceof \Throwable) throw $value; return $value;
    }, [&$argument, $value]);
    $rows[] = [$result === ($value instanceof \Throwable ? null : $value), $caught === ($value instanceof \Throwable ? $value : null),
        $argument === $value, is_resource($stream) && ftell($stream) === 0, $events];
}
\fclose($stream);
PHP)));
    }

    /** Pin scripts/lib/testing/processFixtureCapture.php result, trace and throwable contracts. */
    public function testOperationObserverResetsTraceAndPreservesResultsAndFaults(): void
    {
        $this->assertSame(array_merge(array_fill(0, 6, [true, true, ['first', 'last']]),
            array_fill(0, 2, [true, true, ['first']])), $this->pmssRunInlinePhpJson(
            \PMSS\Testing\ProcessFixture\source('OperationObserverFixture', ['observe', 'operationObserve']).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, false, 0, '', [], ['nested' => [null]], new \RuntimeException('fixture'), new \Error('fixture')] as $value) {
    $GLOBALS['events'] = ['stale'];
    [$result, $caught] = pmssTestingOperationCapture('PMSS\\Testing\\ProcessFixture\\operationObserve', [static function ($value) {
        observe('first');
        if ($value instanceof \Throwable) throw $value;
        return observe('last', $value);
    }, [$value]]);
    $rows[] = $value instanceof \Throwable ? [$result === null, $caught === $value, $GLOBALS['events']]
        : [$result === [$value, ['first', 'last']], $caught === null, $GLOBALS['events']];
}
PHP)));
    }

    /** Pin processFixtureCapture.php phase/type/argument order, references, identity and negative outcomes. */
    public function testPhaseFaultRowsPreserveIdentityAndDoNotCertifyUnrelatedOutcomes(): void
    {
        $this->assertSame([[], [[null, true, ['first']], [null, true, ['first']],
            [null, true, ['first', 'last']], [null, true, ['first', 'last']]], 8,
            [['first', 'RuntimeException', 'first fault', 'single'], ['first', 'Error', 'first fault', 'single'],
                ['last', 'RuntimeException', 'last fault', 'single'], ['last', 'Error', 'last fault', 'single'],
                ['first', 'RuntimeException', 'first fault', 'one'], ['first', 'RuntimeException', 'first fault', 'two'],
                ['first', 'Error', 'first fault', 'one'], ['first', 'Error', 'first fault', 'two']],
            [[false, false, []], [false, false, []]], [[null, false, []], [null, false, []]],
            array_fill(0, 4, [null, true, ['first']]), []],
            $this->pmssRunInlinePhpJson(\PMSS\Testing\ProcessFixture\source('PhaseFaultRowsFixture',
                ['observe', 'operationFaultRows', 'operationFaultArgumentRows']).<<<'PHP'
$count = 0; $seen = [];
$operation = static function (&$count, $label = 'single') use (&$seen) {
    ++$count;
    $phase = key($GLOBALS['faults']); $fault = current($GLOBALS['faults']);
    $seen[] = [$phase, get_class($fault), $fault->getMessage(), $label];
    observe('first');
    return observe('last', 'completed');
};
$empty = operationFaultRows([], $operation, [&$count]);
$rows = operationFaultRows(['first' => 'first fault', 'last' => 'last fault'], $operation, [&$count]);
$ignored = operationFaultRows(['unused' => 'ignored'], static function () { return false; });
$unexpected = operationFaultRows(['unused' => 'ignored'], static function () { throw new \RuntimeException('other'); });
$matrix = operationFaultArgumentRows(['first' => 'first fault'], $operation, [[&$count, 'one'], [&$count, 'two']]);
$emptySets = operationFaultArgumentRows(['unused' => 'ignored'], $operation, []);
echo json_encode([$empty, $rows, $count, $seen, $ignored, $unexpected, $matrix, $emptySets]);
PHP));
    }

    public function testMalformedFieldsCannotSuppressEitherConsoleStream(): void
    {
        $this->assertSame(array_fill(0, 240, [false, ['stream', '/fixture/log']]),
            $this->pmssRunInlinePhpJson($this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$handle = \fopen('php://memory', 'w+');
$object = \pmssTestingStringableValue('', new \RuntimeException('unexpected metadata conversion'));
try {
    // Matching corrupt observations are the critical case: strict equality alone accepts them.
    foreach (['STDOUT', 'STDERR'] as $stream) {
        foreach (\pmssTestingFieldMutations($valid, ['dev', 'ino'],
            [null, '', '0', '1', '2', '-1', (string) PHP_INT_MAX, false, true,
                0.0, 1.0, 2.0, -1.0, INF, -INF, NAN, [], [1], $object, $handle]) as [, $invalid]) {
            foreach ([[$invalid, $valid], [$valid, $invalid], [$invalid, $invalid]] as $pair) {
                [$GLOBALS['open'], $GLOBALS['file']] = $pair;
                $rows[] = operationObserve(__NAMESPACE__.'\\pmssLogStreamIsFile', [$stream, '/fixture/log']);
            }
        }
    }
} finally {
    \fclose($handle);
}
PHP)));
    }

    public function testNativeIntegerIdentitiesRetainMatchingAndZeroInodePolicy(): void
    {
        $expected = array_merge(array_fill(0, 5, [true, ['stream', '/fixture/log']]),
            array_fill(0, 3, [false, ['stream', '/fixture/log']]));
        $this->assertSame(array_merge($expected, $expected), $this->pmssRunInlinePhpJson($this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['STDOUT', 'STDERR'] as $stream) {
    foreach ([[$valid, $valid], [['dev' => 0, 'ino' => 2], ['dev' => 0, 'ino' => 2]],
        [['dev' => -1, 'ino' => -2], ['dev' => -1, 'ino' => -2]],
        [['dev' => PHP_INT_MIN, 'ino' => PHP_INT_MAX], ['dev' => PHP_INT_MIN, 'ino' => PHP_INT_MAX]],
        [['dev' => PHP_INT_MAX, 'ino' => PHP_INT_MIN], ['dev' => PHP_INT_MAX, 'ino' => PHP_INT_MIN]],
        [$valid, ['dev' => 3, 'ino' => 2]], [$valid, ['dev' => 1, 'ino' => 3]],
        [['dev' => 1, 'ino' => 0], ['dev' => 1, 'ino' => 0]]] as $pair) {
        [$GLOBALS['open'], $GLOBALS['file']] = $pair;
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssLogStreamIsFile', [$stream, '/fixture/log']);
    }
}
PHP)));
    }

    /** Intercept scripts/lib/log/append.php metadata without probing or modifying real files. */
    private function fixtureScript(): string
    {
        return $this->pmssObservationLibraryFixture('LogStreamMetadataFixture', 'scripts/lib/log.php', <<<'PHP'
function fstat($handle) { return observe('stream', $GLOBALS['open']); }
function stat($path) { return observe($path, $GLOBALS['file']); }
PHP
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';',
            ['observe', 'operationObserve'], ['log/append.php']).<<<'PHP'
\PMSS\Testing\ProcessFixture\warningsThrow();
$valid = ['dev' => 1, 'ino' => 2];
PHP;
    }
}
