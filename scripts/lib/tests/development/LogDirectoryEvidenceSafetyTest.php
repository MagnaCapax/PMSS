<?php
/** Verify log-directory preparation evidence without probing or creating host paths. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

final class LogDirectoryEvidenceSafetyTest extends InputObservationTestCase
{
    public function testNativeOutcomesRetainCreationAndConcurrentRecovery(): void
    {
        $this->assertSame([[true, null, ['segments', 'initial']],
            [true, null, ['segments', 'initial', 'create']],
            [true, null, ['segments', 'initial', 'create', 'recheck']],
            [false, 'create', ['segments', 'initial', 'create', 'recheck']]], $this->runRows(<<<'PHP'
foreach ([[true, false, false], [false, true, false], [false, false, true], [false, false, false]] as $signals) {
    $results = array_combine(['initial', 'create', 'recheck'], $signals);
    $rows[] = prepareObserve();
}
PHP));
    }

    public function testMalformedEvidenceCannotCertifyPreparation(): void
    {
        $this->assertSame(array_fill(0, 39, [false, 'create', ['segments', 'initial', 'create', 'recheck']]),
            $this->runRows(<<<'PHP'
foreach (['initial', 'create', 'recheck'] as $phase) {
    foreach ([null, 0, 1, -1, 0.0, 1.0, '', '0', '1', 'true', [], [1], new \stdClass()] as $value) {
        $results = ['initial' => false, 'create' => false, 'recheck' => false];
        $results[$phase] = $value;
        $rows[] = prepareObserve();
    }
}
PHP));
    }

    public function testNativeRecoveryAfterUnknownEvidenceStillSucceeds(): void
    {
        $this->assertSame([[true, null, ['segments', 'initial', 'create']],
            [true, null, ['segments', 'initial', 'create', 'recheck']]], $this->runRows(<<<'PHP'
foreach ([[1, true, false], [1, '1', true]] as $signals) {
    $results = array_combine(['initial', 'create', 'recheck'], $signals);
    $rows[] = prepareObserve();
}
PHP));
    }

    public function testPathPolicyAndCreationArgumentsRemainUnchanged(): void
    {
        $this->assertSame([[false, 'unsafe', []], [false, 'unsafe', ['segments']], [true, null, []],
            [true, null, ['segments', 'initial', 'create']],
            [['segments', '/fixture/log', true, true, false, true], ['initial', '/fixture/log'],
                ['create', '/fixture/log', 0700, true]]], $this->runRows(<<<'PHP'
$rows[] = prepareObserve('');
$safe = false;
$rows[] = prepareObserve();
$rows[] = prepareObserve('.');
$safe = true;
$results = ['initial' => false, 'create' => true, 'recheck' => false];
$rows[] = prepareObserve('/fixture/log', 0700, true);
$rows[] = $probes;
PHP));
    }

    public function testProbeThrowablesKeepTheirIdentityAndStopLaterEffects(): void
    {
        $expected = $events = [];
        foreach (['segments', 'initial', 'create', 'recheck'] as $phase) {
            $events[] = $phase;
            foreach ([0, 1] as $kind) $expected[] = [null, true, $events];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(operationFaultRows(array_fill_keys(['segments', 'initial', 'create', 'recheck'],
    'directory observation fault'), __NAMESPACE__.'\\prepareObserve'));
PHP));
    }

    /** Reuse the shared child row assembler; each probe is an in-memory observation. */
    private function runRows(string $scenario): array
    {
        return $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource($scenario));
    }

    /** Intercept scripts/lib/log/append.php filesystem boundaries and retain error output by reference. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('LogDirectoryEvidenceFixture', 'scripts/lib/log/append.php', <<<'PHP'
$safe = true;
$results = ['initial' => false, 'create' => false, 'recheck' => false];
$faults = $probes = [];
function pmssPathSegmentsAreSafe(...$arguments) {
    $GLOBALS['probes'][] = array_merge(['segments'], $arguments);
    return observe('segments', $GLOBALS['safe']);
}
function is_dir($path) {
    $phase = $GLOBALS['directoryReads']++ === 0 ? 'initial' : 'recheck';
    $GLOBALS['probes'][] = [$phase, $path];
    return observe($phase, $GLOBALS['results'][$phase]);
}
function mkdir($path, $mode, $recursive) {
    $GLOBALS['probes'][] = ['create', $path, $mode, $recursive];
    return observe('create', $GLOBALS['results']['create']);
}
function prepareObserve($path = '/fixture/log', $mode = 0755, $allowFile = false) {
    $GLOBALS['directoryReads'] = 0;
    $GLOBALS['probes'] = [];
    $error = 'stale';
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssLogWriteDirectoryPrepare', [$path, $mode, &$error, $allowFile]);
    return [$result, $error, $events];
}
PHP
            , ['observe', 'operationObserve', 'operationFaultRows']);
    }
}
