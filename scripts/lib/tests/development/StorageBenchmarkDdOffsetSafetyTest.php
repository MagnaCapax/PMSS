<?php
/** Verify dd offset sampling evidence before reads, publication or display with isolated operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class StorageBenchmarkDdOffsetSafetyTest extends InputObservationTestCase
{
    public function testMalformedSamplesCannotReachReadsPublicationOrDisplay(): void
    {
        $this->assertSame([true, true, true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
$stream = fopen('php://memory', 'w+');
$object = \pmssTestingStringableValue('0');
// Child top-level loop variables already publish inputs to the namespaced shims.
foreach ([null, false, true, 0.0, 4.0, 0.5, INF, -INF, NAN, '', '0', '4', ' 1 ',
    [], [0], new \stdClass(), $object, $stream] as $sample)
foreach ([null, new \RuntimeException('pending read fault'), new \Error('pending read fault')] as $pending) {
    // Untrusted offsets must be rejected before either device reads or publication can throw.
    $GLOBALS['faults'] = ['run' => $pending, 'append' => $pending];
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume');
    $valid = $valid && $result === null && $caught instanceof \RuntimeException
        && $caught->getMessage() === 'Invalid dd read offset'
        && $events === [['random', 0, 4], ['output', '']];
}
$untouched = is_resource($stream) && ftell($stream) === 0;
fclose($stream);
PHP, '[$valid, $untouched, $object->calls === 0]', '$valid = true;')));
    }

    public function testOutOfRangeIntegersCannotReachReadsPublicationOrDisplay(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
foreach ([[6291457, 4], [7340032, 5], [10485761, 8]] as [$size, $maximum]) {
    foreach ([PHP_INT_MIN, -1, $maximum + 1, PHP_INT_MAX] as $sample)
    foreach ([null, new \RuntimeException('pending read fault'), new \Error('pending read fault')] as $pending) {
        $GLOBALS['faults'] = ['run' => $pending, 'append' => $pending];
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume', [$size]);
        $valid = $valid && $result === null && $caught instanceof \RuntimeException
            && $caught->getMessage() === 'Invalid dd read offset'
            && $events === [['random', 0, $maximum], ['output', '']];
    }
}
PHP)));
    }

    public function testLegalEndpointsAndInteriorSamplesKeepReadAndReportValues(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
foreach ([[6291457, 4], [7340032, 5], [10485761, 8]] as [$size, $maximum]) {
    foreach ([0, 1, $maximum] as $sample) {
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume', [$size]);
        $valid = $valid && $caught === null && $result === ['rc' => 0, 'mbps' => 2.5, 'secs' => 0.5]
            && $events === array_merge([['random', 0, $maximum]], expectedCompletion($sample));
    }
}
PHP)));
    }

    public function testSmallDevicesKeepZeroOffsetWithoutSampling(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
// Below and at the four-MiB margin, an unusable sample remains unobserved.
$GLOBALS['sample'] = new \stdClass();
foreach ([2097152, 6291455, 6291456] as $size) {
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume', [$size]);
    $valid = $valid && $caught === null && $result === ['rc' => 0, 'mbps' => 2.5, 'secs' => 0.5]
        && $events === expectedCompletion(0);
}
PHP)));
    }

    public function testSamplingThrowablesRetainIdentityAndStopTheRead(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
foreach ([new \RuntimeException('sampling fault'), new \Error('sampling fault')] as $failure)
foreach ([null, new \RuntimeException('pending read fault'), new \Error('pending read fault')] as $pending) {
    // The original sampling throwable wins; later I/O must remain unobserved.
    $GLOBALS['faults'] = ['random' => $failure, 'run' => $pending, 'append' => $pending];
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\consume');
    $valid = $valid && $result === null && $caught === $failure
        && $events === [['random', 0, 4], ['output', '']];
}
PHP)));
    }

    /** Intercept scripts/lib/storageBenchmark/jobs.php without block-device reads or filesystem writes. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('BenchmarkDdOffsetFixture', 'scripts/lib/storageBenchmark/jobs.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';'.<<<'PHP'
function random_int($minimum, $maximum) { return observe(['random', $minimum, $maximum], $GLOBALS['sample'], 'random'); }
function storageBenchmarkAppendJsonLine($path, $entry) { observe(['append', $path, $entry], null, 'append'); }
function expectedCompletion($skip) {
    return [['run', '/fixture/data', 2, $skip], ['append', '/fixture/log', [
        'run_id' => 'fixture', 'test' => 'fixture-dd',
        'params' => ['bs' => '1M', 'count' => 2, 'skip_blocks' => $skip], 'ok' => true,
        'metrics' => ['seqread_MBps' => 2.5, 'elapsed_s' => 0.5]]], ['output', "/fixture/data\t2.50\n"]];
}
function consume($size = 6291457) {
    ob_start();
    try {
        return storageBenchmarkDdTestRun('/fixture/log', '/fixture/data', ['run_id' => 'fixture'],
            'fixture-dd', $size, 2097152, "%s\t%s\n", static function ($path, $count, $skip) {
                return observe(['run', $path, $count, $skip], ['rc' => 0, 'mbps' => 2.5, 'secs' => 0.5], 'run');
            });
    } finally {
        observe(['output', ob_get_clean()], null, 'output');
    }
}
$GLOBALS['sample'] = 0;
PHP
            , ['observe', 'operationCaptureObserve']);
    }
}
