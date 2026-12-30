<?php
/** Verify dd job-result refusal and publication ordering without commands or filesystem writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class StorageBenchmarkDdJobResultSafetyTest extends InputObservationTestCase
{
    public function testMalformedResultsStopBeforePublicationOrDisplay(): void
    {
        $this->assertSame([true, true, true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
$stream = fopen('php://memory', 'w+');
$object = new class(new \Error('unexpected offset probe')) extends \PmssTestingOffsetTrap {
    public $conversions = 0;
    public function __toString(): string { ++$this->conversions; return 'result'; }
};
$bad = [null, false, true, -1, 0, 1, -0.5, 0.5, INF, -INF, NAN, '', '0', '0.5', 'result', [], $object, $stream];
$cases = $bad;
$base = ['rc' => 0, 'mbps' => 2.5, 'secs' => 0.5];
foreach (array_keys($base) as $field) {
    $missing = $base;
    unset($missing[$field]);
    $cases[] = $missing;
    foreach ($bad as $value) {
        if ($field === 'rc' ? is_int($value)
            : ($value === null || ((is_int($value) || is_float($value)) && is_finite($value) && $value >= 0))) continue;
        $cases[] = array_replace($base, [$field => $value]);
    }
}
foreach ($cases as $response)
foreach ([null, new \RuntimeException('pending publication'), new \Error('pending publication')] as $pending) {
    // Malformed runner evidence cannot reach a faulting publisher.
    $GLOBALS['faults'] = $pending === null ? [] : ['append' => $pending];
    [, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume');
    $valid = $valid && $caught instanceof \RuntimeException
        && $caught->getMessage() === 'Invalid dd job result'
        && $events === [['run', '/fixture/data', 2, 0], ['output', '']];
}
$open = is_resource($stream);
$position = ftell($stream);
fclose($stream);
PHP, '[$valid && $object->conversions === 0, $open, $position === 0]', '$valid = true;')));
    }

    public function testValidResultsKeepPayloadTypesAndPublicationBeforeDisplay(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
// Preserve null measurements, integer/float types, failed statuses and extension fields.
foreach ([[0, 2.5, 0.5], [0, 0, 0], [0, 2, 1], [0, 0.0, 0.0],
    [0, PHP_INT_MAX, PHP_INT_MAX], [0, 1.0e100, 1.0e100], [0, null, null],
    [1, null, null], [124, null, null], [-1, null, null],
    [0, 2.5, null], [0, null, 0.5], [1, 2.5, 0.5]] as [$rc, $mbps, $secs]) {
    $response = ['rc' => $rc, 'mbps' => $mbps, 'secs' => $secs, 'extension' => ['kept']];
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume');
    $entry = ['run_id' => 'fixture', 'test' => 'fixture-dd',
        'params' => ['bs' => '1M', 'count' => 2, 'skip_blocks' => 0], 'ok' => $rc === 0 && $mbps !== null];
    $entry += $mbps !== null ? ['metrics' => ['seqread_MBps' => $mbps, 'elapsed_s' => $secs]]
        : ['error' => 'dd parse failed'];
    $valid = $valid && $caught === null && $result === $response
        && $events === [['run', '/fixture/data', 2, 0], ['append', '/fixture/log', $entry],
            ['output', '/fixture/data'."\t".($mbps === null ? 'n/a' : number_format($mbps, 2))."\n"]];
}
PHP)));
    }

    public function testRunnerAndPublicationThrowablesRetainIdentityWithoutDisplay(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
foreach ([2097152, 6291457] as $size) foreach (['random', 'run', 'append'] as $phase) {
    if ($phase === 'random' && $size === 2097152) continue;
    foreach (\pmssTestingFaultPairs('job fault', $phase === 'append' ? null : 'pending fault') as [$failure, $pending]) {
        $GLOBALS['response'] = ['rc' => 0, 'mbps' => 2.5, 'secs' => 0.5];
        $GLOBALS['skip'] = 0;
        // Competing downstream faults stay pending when sampling or execution already failed.
        $GLOBALS['faults'] = $pending === null ? [] : ['append' => $pending];
        if ($phase === 'random' && $pending !== null) $GLOBALS['faults']['run'] = $pending;
        $GLOBALS['faults'][$phase] = $failure;
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume', [$size]);
        $expected = $size === 2097152 ? [] : [['random', 0, 4]];
        if ($phase !== 'random') $expected[] = ['run', '/fixture/data', 2, 0];
        if ($phase === 'append') $expected[] = ['append', '/fixture/log', ['run_id' => 'fixture', 'test' => 'fixture-dd',
            'params' => ['bs' => '1M', 'count' => 2, 'skip_blocks' => 0], 'ok' => true,
            'metrics' => ['seqread_MBps' => 2.5, 'elapsed_s' => 0.5]]];
        $expected[] = ['output', ''];
        $valid = $valid && $result === null && $caught === $failure && $events === $expected;
    }
}
PHP)));
    }

    public function testOffsetBoundsAndSamplingFaultsPrecedeReadsPublicationAndDisplay(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
// Below and at the four-MiB margin no sampling is needed; above it both endpoints are legal.
foreach ([[2097152, null], [6291456, null], [6291457, 4], [7340032, 5], [10485761, 8]] as [$size, $maximum]) {
    foreach ($maximum === null ? [0] : [0, $maximum] as $skip) {
        foreach ([null, new \RuntimeException('sampling fault'), new \Error('sampling fault')] as $failure) {
            $GLOBALS['response'] = ['rc' => 0, 'mbps' => 2.5, 'secs' => 0.5];
            $GLOBALS['faults'] = $failure === null ? [] : ['random' => $failure];
            [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume', [$size]);
            $expected = $maximum === null ? [] : [['random', 0, $maximum]];
            $blocked = $maximum !== null && $failure !== null;
            if (!$blocked) {
                $expected[] = ['run', '/fixture/data', 2, $skip];
                $expected[] = ['append', '/fixture/log', ['run_id' => 'fixture', 'test' => 'fixture-dd',
                    'params' => ['bs' => '1M', 'count' => 2, 'skip_blocks' => $skip], 'ok' => true,
                    'metrics' => ['seqread_MBps' => 2.5, 'elapsed_s' => 0.5]]];
            }
            $expected[] = ['output', $blocked ? '' : "/fixture/data\t2.50\n"];
            $valid = $valid && $caught === ($blocked ? $failure : null)
                && $result === ($blocked ? null : $GLOBALS['response']) && $events === $expected;
        }
    }
}
PHP)));
    }

    /** Load scripts/lib/storageBenchmark/jobs.php beside in-memory runner and log observations. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('BenchmarkDdJobResultFixture', 'scripts/lib/storageBenchmark/jobs.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'
            .'require_once '.var_export(__DIR__.'/../../testing/matcherFixture.php', true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';'.<<<'PHP'
function storageBenchmarkAppendJsonLine($path, $entry) { observe(['append', $path, $entry], null, 'append'); }
function random_int($minimum, $maximum) {
    return observe(['random', $minimum, $maximum], $GLOBALS['skip'], 'random');
}
function consume($size = 2097152) {
    ob_start();
    try {
        // The default small device needs no sampling; larger cases use the intercepted random source.
        return storageBenchmarkDdTestRun('/fixture/log', '/fixture/data', ['run_id' => 'fixture'],
            'fixture-dd', $size, 2097152, "%s\t%s\n", static function ($path, $count, $skip) {
                return observe(['run', $path, $count, $skip], $GLOBALS['response'], 'run');
            });
    } finally {
        observe(['output', ob_get_clean()], null, 'output');
    }
}
$GLOBALS['faults'] = [];
PHP
            , ['observe', 'operationCaptureObserve', 'warningsThrow']);
    }
}
