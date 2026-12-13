<?php
/** Verify fio job-result refusal and publication ordering without commands or filesystem writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkJobResultSafetyTest extends TestCase
{
    public function testMalformedResultsStopBeforePublicationYieldOrTheNextJob(): void
    {
        $this->assertSame([true, true, true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$stream = fopen('php://memory', 'w+');
$object = new class extends \ArrayObject {
    public $conversions = 0;
    public function offsetExists($key): bool { throw new \Error('unexpected offset probe'); }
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
$valid = true;
foreach ($cases as $response) {
    // Both an initial refusal and a refusal after one completed job must stop the sequence.
    foreach ([[], [['ok' => false, 'error' => 'earlier failure']]] as $prior) {
        $GLOBALS['responses'] = array_merge($prior, [$response]);
        [[, $caught], $events] = operationObserve('pmssTestingOperationCapture', [__NAMESPACE__.'\consume']);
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
echo json_encode([$valid && $object->conversions === 0, $open, $position === 0]);
PHP));
    }

    public function testValidResultsKeepExactPayloadsDefaultsAndPublicationBeforeYield(): void
    {
        $this->assertSame([true, true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$cases = [['ok' => true, 'result' => []],
    ['ok' => true, 'result' => ['read_bw_MBps' => 12.5], 'extension' => 'kept'],
    ['ok' => false], ['ok' => false, 'error' => null], ['ok' => false, 'error' => ''],
    ['ok' => false, 'error' => 'fixture failure', 'extension' => ['kept']]];
$valid = true;
foreach (['unknown', 'fio failed'] as $fallback) foreach ($cases as $response) {
    $GLOBALS['responses'] = [$response, $response];
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture', [__NAMESPACE__.'\consume', [$fallback]]);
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
    [[, $caught], $events] = operationObserve('pmssTestingOperationCapture', [__NAMESPACE__.'\consume']);
    $identity = $identity && $caught === $failure && $events === [['run', 'first']];
}
echo json_encode([$valid, $identity]);
PHP));
    }

    /** Load scripts/lib/storageBenchmark/jobs.php beside in-memory runner and log observations. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('BenchmarkJobResultFixture', ['observe', 'operationObserve', 'warningsThrow'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';'.<<<'PHP'
function storageBenchmarkAppendJsonLine($path, $entry) { observe(['append', $path, $entry]); }
function consume($fallback = 'unknown'): void {
    $runner = static function ($path, $size, $runtime, $job) {
        observe(['run', $job['name']]);
        $response = array_shift($GLOBALS['responses']);
        if ($response instanceof \Throwable) throw $response;
        return $response;
    };
    foreach (storageBenchmarkFioJobsRun('/fixture/log', '/fixture/data', 4096, 3,
        [['name' => 'first', 'rw' => 'read'], ['name' => 'second', 'rw' => 'read']],
        ['run_id' => 'fixture'], ['rw' => null], $fallback, $runner) as $name => $result) {
        observe(['yield', $name, $result]);
    }
}
warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark/jobs.php', 'BenchmarkJobResultFixture');
    }
}
