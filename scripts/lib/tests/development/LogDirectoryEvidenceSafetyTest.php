<?php
/** Verify log-directory preparation evidence without probing or creating host paths. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

final class LogDirectoryEvidenceSafetyTest extends InputObservationTestCase
{
    public function testNativeOutcomesRetainCreationAndConcurrentRecovery(): void
    {
        foreach ([null, \RuntimeException::class, \Error::class] as $pendingKind)
        $this->assertSame([[true, null, ['segments', 'initial']],
            [true, null, ['segments', 'initial', 'create']],
            [true, null, ['segments', 'initial', 'create', 'recheck']],
            [false, 'create', ['segments', 'initial', 'create', 'recheck']]], $this->runRows('$pendingKind = '.var_export($pendingKind, true).';'.<<<'PHP'
foreach ([[true, false, false], [false, true, false], [false, false, true], [false, false, false]] as $signals) {
    $results = array_combine(['initial', 'create', 'recheck'], $signals);
    // A native success must skip every remaining directory observation.
    $first = array_search(true, $signals, true);
    $pending = $pendingKind === null ? null : new $pendingKind('pending directory fault');
    $faults = $first === false ? [] : array_fill_keys(array_slice(['initial', 'create', 'recheck'], $first + 1), $pending);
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
        foreach ([null, \RuntimeException::class, \Error::class] as $pendingKind)
        $this->assertSame([[false, 'unsafe', []], [false, 'unsafe', ['segments']], [true, null, []],
            [true, null, ['segments', 'initial', 'create']],
            [['segments', '/fixture/log', true, true, false, true], ['initial', '/fixture/log'],
                ['create', '/fixture/log', 0700, true]]], $this->runRows('$pendingKind = '.var_export($pendingKind, true).';'.<<<'PHP'
$pending = $pendingKind === null ? null : new $pendingKind('pending directory fault');
$faults = array_fill_keys(['segments', 'initial', 'create', 'recheck'], $pending);
$rows[] = prepareObserve('');
$safe = false;
unset($faults['segments']);
$rows[] = prepareObserve();
$rows[] = prepareObserve('.');
$safe = true;
$faults = ['recheck' => $pending];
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
            array_push($expected, ...array_fill(0, 6, [null, true, $events, null]));
        }
        $this->assertSame($expected, $this->runRows(<<<'PHP'
$phases = ['segments', 'initial', 'create', 'recheck'];
foreach ($phases as $index => $phase)
foreach ([new \RuntimeException('directory observation fault'), new \Error('directory observation fault')] as $failure)
foreach ([null, new \RuntimeException('pending directory fault'), new \Error('pending directory fault')] as $pending) {
    $faults = [$phase => $failure] + array_fill_keys(array_slice($phases, $index + 1), $pending);
    $directoryReads = 0;
    $error = 'stale';
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssLogWriteDirectoryPrepare', ['/fixture/log', 0755, &$error]);
    $rows[] = [$result, $caught === $failure, $events, $error];
}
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
            , ['observe', 'operationObserve', 'operationCaptureObserve']);
    }
}
