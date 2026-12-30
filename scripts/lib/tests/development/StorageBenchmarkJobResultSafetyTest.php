<?php
/** Verify fio job-result refusal and publication ordering without commands or filesystem writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class StorageBenchmarkJobResultSafetyTest extends InputObservationTestCase
{
    public function testMalformedResultsStopBeforePublicationYieldOrTheNextJob(): void
    {
        $this->assertSame([true, true, true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
$stream = fopen('php://memory', 'w+');
$object = new class(new \Error('unexpected offset probe')) extends \PmssTestingOffsetTrap {
    public $conversions = 0;
    public function __toString(): string { ++$this->conversions; return 'result'; }
};
$bad = [null, false, true, 0, 1, 0.5, '', 'result', [], $object, $stream];
$cases = $bad;
foreach ($bad as $value) {
    if (!is_bool($value)) $cases[] = ['ok' => $value, 'result' => []];
    if (!is_array($value)) $cases[] = ['ok' => true, 'result' => $value];
    if ($value !== null && !is_string($value)) $cases[] = ['ok' => false, 'error' => $value];
}
$cases[] = ['ok' => true];
// Every displayed fio measurement must reject corrupt values before a success entry is persisted.
foreach (['read_bw_MBps', 'write_bw_MBps', 'read_iops', 'write_iops', 'read_p95_ms', 'write_p95_ms'] as $field) {
    foreach ([null, false, true, -1, -0.5, INF, -INF, NAN, '', 'result', '-1', '1e309', "1\0", "\0 1\0\n",
        [], [1], $object, $stream] as $value) {
        $cases[] = ['ok' => true, 'result' => [$field => $value]];
    }
}
foreach ($cases as $response) {
    // Both an initial refusal and a refusal after one completed job must stop the sequence.
    foreach ([[], [['ok' => false, 'error' => 'earlier failure']]] as $prior)
    foreach ([null, new \RuntimeException('pending publication'), new \Error('pending publication')] as $pending) {
        $GLOBALS['responses'] = array_merge($prior, [$response]);
        // Result validation must win even when the publication boundary would throw.
        $GLOBALS['faults'] = $pending === null ? []
            : ['append:'.($prior === [] ? 'first' : 'second') => $pending];
        [, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume');
        $expected = [];
        if ($prior !== []) $expected = [['run', 'first'], ['append', '/fixture/log',
            ['run_id' => 'fixture', 'test' => 'first', 'params' => ['rw' => 'read', 'runtime' => 3],
                'ok' => false, 'error' => 'earlier failure']], ['yield', 'first', $prior[0]]];
        $expected[] = ['run', $prior === [] ? 'first' : 'second'];
        $valid = $valid && $caught instanceof \RuntimeException
            && $caught->getMessage() === 'Invalid fio job result' && $events === $expected;
    }
}
$open = is_resource($stream);
$position = ftell($stream);
fclose($stream);
PHP, '[$valid && $object->conversions === 0, $open, $position === 0]', '$valid = true;')));
    }

    public function testValidResultsKeepExactPayloadsDefaultsAndPublicationBeforeYield(): void
    {
        $this->assertSame([true, true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
$cases = [['ok' => true, 'result' => []],
    ['ok' => true, 'result' => ['read_bw_MBps' => 12.5], 'extension' => 'kept'],
    ['ok' => false], ['ok' => false, 'error' => null], ['ok' => false, 'error' => ''],
    ['ok' => false, 'error' => 'fixture failure', 'extension' => ['kept']]];
// Keep native numeric types, numeric strings, zeroes, partial metrics and opaque extension fields.
foreach (['read_bw_MBps', 'write_bw_MBps', 'read_iops', 'write_iops', 'read_p95_ms', 'write_p95_ms'] as $field) {
    foreach ([0, 0.0, -0.0, 12, 12.5, PHP_INT_MAX, 1.0e100, '0', '12.5', '1e2', " \t12.5\r\n"] as $value) {
        $cases[] = ['ok' => true, 'result' => [$field => $value, 'raw' => ['jobs' => []], 'extension' => ['kept']]];
    }
}
foreach (['unknown', 'fio failed'] as $fallback) foreach ($cases as $response) {
    $GLOBALS['responses'] = [$response, $response];
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume', [$fallback]);
    $expected = [];
    foreach (['first', 'second'] as $name) {
        $entry = ['run_id' => 'fixture', 'test' => $name, 'params' => ['rw' => 'read', 'runtime' => 3],
            'ok' => $response['ok']];
        if ($response['ok']) $entry['metrics'] = $response['result'];
        else $entry['error'] = $response['error'] ?? $fallback;
        array_push($expected, ['run', $name], ['append', '/fixture/log', $entry], ['yield', $name, $response]);
    }
    $valid = $valid && $caught === null && $result === null && $events === $expected;
}
// Exceptions from the runner retain their identity and cannot publish or yield a result.
$identity = true;
foreach ([new \RuntimeException('runner fault'), new \Error('runner fault')] as $failure) {
    $GLOBALS['responses'] = [$failure];
    [, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume');
    $identity = $identity && $caught === $failure && $events === [['run', 'first']];
}
PHP, '[$valid, $identity]', '$valid = true;')));
    }

    public function testPublicationFaultsStopBeforeYieldAndLaterJobs(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
// Completed jobs remain published; runner, publication and consumer faults stop later jobs.
foreach ([['ok' => true, 'result' => ['read_bw_MBps' => 12.5]],
    ['ok' => false, 'error' => 'fixture failure']] as $response) {
    foreach (['first', 'second'] as $failedName) foreach (['run', 'append', 'yield'] as $phase)
    foreach (\pmssTestingFaultPairs('job fault', 'pending fault') as [$failure, $pending]) {
        $GLOBALS['responses'] = [$response, $response];
        // Later boundary faults must not replace the first failure or consume another result.
        $GLOBALS['faults'] = array_fill_keys(array_merge($phase === 'yield' ? [] : ['append:'.$failedName, 'yield:'.$failedName],
            $failedName === 'first' ? ['run:second', 'append:second', 'yield:second'] : []), $pending);
        $GLOBALS['faults'][$phase.':'.$failedName] = $failure;
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume');
        $expected = [];
        foreach (['first', 'second'] as $name) {
            $entry = ['run_id' => 'fixture', 'test' => $name, 'params' => ['rw' => 'read', 'runtime' => 3],
                'ok' => $response['ok']];
            if ($response['ok']) $entry['metrics'] = $response['result'];
            else $entry['error'] = $response['error'];
            $expected[] = ['run', $name];
            if ($name === $failedName && $phase === 'run') break;
            $expected[] = ['append', '/fixture/log', $entry];
            if ($name === $failedName && $phase === 'append') break;
            $expected[] = ['yield', $name, $response];
            if ($name === $failedName) break;
        }
        $valid = $valid && $result === null && $caught === $failure && $events === $expected
            && count($GLOBALS['responses']) === ($failedName === 'first' ? 1 : 0) + ($phase === 'run' ? 1 : 0);
    }
}
PHP)));
    }

    /** Load scripts/lib/storageBenchmark/jobs.php beside in-memory runner and log observations. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('BenchmarkJobResultFixture', 'scripts/lib/storageBenchmark/jobs.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'
            .'require_once '.var_export(__DIR__.'/../../testing/matcherFixture.php', true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';'.<<<'PHP'
function storageBenchmarkAppendJsonLine($path, $entry) { observe(['append', $path, $entry], null, 'append:'.$entry['test']); }
function consume($fallback = 'unknown'): void {
    foreach (storageBenchmarkFioJobsRun('/fixture/log', '/fixture/data', 4096, 3,
        [['name' => 'first', 'rw' => 'read'], ['name' => 'second', 'rw' => 'read']],
        ['run_id' => 'fixture'], ['rw' => null], $fallback, static function ($path, $size, $runtime, $job) {
            observe(['run', $job['name']], null, 'run:'.$job['name']);
            $response = array_shift($GLOBALS['responses']);
            if ($response instanceof \Throwable) throw $response;
            return $response;
        }) as $name => $result) {
        observe(['yield', $name, $result], null, 'yield:'.$name);
    }
}
PHP
            , ['observe', 'operationCaptureObserve']);
    }
}
