<?php
/** Verify fio cleanup completion and throwable precedence without file or process acquisition. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/StorageBenchmarkFioTestCase.php';

class StorageBenchmarkFioCleanupResultSafetyTest extends StorageBenchmarkFioTestCase
{
    public function testFailedOrMalformedRemovalResultsCannotPublishMeasurements(): void
    {
        $this->assertSame(array_fill(0, 81, [
            ['ok' => false, 'error' => 'fio failed'], null, ['allocate', 'execute', 'read', 'unlink'],
        ]), $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, null, 0, 1, '1', 'true', [], [true], new \stdClass()] as $removed) {
    foreach ([0, 1, 124] as $rc) {
        foreach ([$valid, '{', false] as $payload) {
            $rows[] = fioObserve($removed, $rc, $payload);
        }
    }
}
PHP)));
    }

    public function testNativeRemovalSuccessKeepsMetricsAndEarlierFailureShapes(): void
    {
        [$success] = $this->pmssFioSuccess([]);
        $expected = [];
        foreach ([$success, ['ok' => false, 'error' => 'fio failed'],
            ['ok' => false, 'error' => 'fio failed'], ['ok' => false, 'error' => 'invalid fio JSON']] as $result) {
            $expected[] = [$result, null, ['allocate', 'execute', 'read', 'unlink']];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode([fioObserve(true, 0, $valid), fioObserve(true, 1, $valid),
    fioObserve(true, 0, false), fioObserve(true, 0, '{')]);
PHP));
    }

    public function testFalseRemovalCannotSuppressExecutionOrReadThrowables(): void
    {
        $expected = [];
        foreach (['execute', 'read'] as $stage) {
            $events = $stage === 'execute' ? ['allocate', 'execute', 'unlink']
                : ['allocate', 'execute', 'read', 'unlink'];
            $expected = array_merge($expected, array_fill(0, 4, [null, true, $events]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['execute', 'read'] as $stage) {
    foreach (caseKinds([$stage => 'original']) as $type) {
        foreach ([false, true] as $removed) {
            $rows[] = fioObserve($removed, 0, $valid, $GLOBALS['faults'][$stage]);
        }
    }
}
PHP)));
    }

    public function testRemovalThrowablesKeepFinallyPrecedence(): void
    {
        $expected = [];
        foreach ([null, 'execute', 'read'] as $stage) {
            $events = $stage === 'execute' ? ['allocate', 'execute', 'unlink']
                : ['allocate', 'execute', 'read', 'unlink'];
            $expected = array_merge($expected, array_fill(0, 2, [null, true, $events]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, 'execute', 'read'] as $stage) {
    foreach (caseKinds(['unlink' => 'cleanup']) as $type) {
        if ($stage !== null) $GLOBALS['faults'][$stage] = new \RuntimeException('original');
        $rows[] = fioObserve(false, 0, $valid, $GLOBALS['faults']['unlink']);
    }
}
PHP)));
    }

    /** Intercept scripts/lib/storageBenchmark/fio.php lifetime operations; native unlink never runs. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('BenchmarkFioCleanupResultFixture', 'scripts/lib/storageBenchmark.php', <<<'PHP'
function pmssCreatePrivateTempFile($prefix) { return observe('allocate', '/fixture/fio.json'); }
function runCommand($command, $verbose) { return observe('execute', $GLOBALS['rc'], 'execute'); }
function file_get_contents($path) { return observe('read', $GLOBALS['payload'], 'read'); }
function unlink($path) { return observe('unlink', $GLOBALS['removed'], 'unlink'); }
function fioObserve($removed, $rc, $payload, $expectedFault = null) {
    $GLOBALS['removed'] = $removed; $GLOBALS['rc'] = $rc; $GLOBALS['payload'] = $payload;
    $job = ['name' => 'fixture', 'rw' => 'read', 'iodepth' => 1, 'numjobs' => 1, 'direct' => 1];
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [__NAMESPACE__.'\\fioRun', ['/fixture/data', 4096, 1, $job]]);
    return [$result, $caught === null ? null : $caught === $expectedFault, $events];
}
$valid = '{"jobs":[{"read":{"iops":2}}]}';
PHP
        , ['observe', 'operationObserve', 'caseKinds'], ['storageBenchmark/fio.php']);
    }
}
