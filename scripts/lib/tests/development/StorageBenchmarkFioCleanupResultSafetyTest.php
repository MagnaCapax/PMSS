<?php
/** Verify fio cleanup completion and throwable precedence without file or process acquisition. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkFioCleanupResultSafetyTest extends TestCase
{
    public function testFailedOrMalformedRemovalResultsCannotPublishMeasurements(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([false, null, 0, 1, '1', 'true', [], [true], new \stdClass()] as $removed) {
    foreach ([0, 1, 124] as $rc) {
        foreach ([$valid, '{', false] as $payload) {
            $rows[] = fioObserve($removed, $rc, $payload);
        }
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 81, [
            ['ok' => false, 'error' => 'fio failed'], null, ['allocate', 'execute', 'read', 'unlink'],
        ]), $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeRemovalSuccessKeepsMetricsAndEarlierFailureShapes(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode([fioObserve(true, 0, $valid), fioObserve(true, 1, $valid),
    fioObserve(true, 0, false), fioObserve(true, 0, '{')]);
PHP;
        $success = ['ok' => true, 'result' => ['read_bw_MBps' => 0, 'write_bw_MBps' => 0,
            'read_iops' => 2, 'write_iops' => 0, 'read_p95_ms' => 0, 'write_p95_ms' => 0,
            'raw' => ['jobs' => [['read' => ['iops' => 2]]]]]];
        $expected = [];
        foreach ([$success, ['ok' => false, 'error' => 'fio failed'],
            ['ok' => false, 'error' => 'fio failed'], ['ok' => false, 'error' => 'invalid fio JSON']] as $result) {
            $expected[] = [$result, null, ['allocate', 'execute', 'read', 'unlink']];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testFalseRemovalCannotSuppressExecutionOrReadThrowables(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['execute', 'read'] as $stage) {
    foreach ([new \RuntimeException('original'), new \Error('original')] as $fault) {
        $GLOBALS['faults'] = [$stage => $fault];
        foreach ([false, true] as $removed) {
            $rows[] = fioObserve($removed, 0, $valid, $fault);
        }
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (['execute', 'read'] as $stage) {
            $events = $stage === 'execute' ? ['allocate', 'execute', 'unlink']
                : ['allocate', 'execute', 'read', 'unlink'];
            $expected = array_merge($expected, array_fill(0, 4, [null, true, $events]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testRemovalThrowablesKeepFinallyPrecedence(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([null, 'execute', 'read'] as $stage) {
    foreach ([new \RuntimeException('cleanup'), new \Error('cleanup')] as $cleanup) {
        $GLOBALS['faults'] = ['unlink' => $cleanup];
        if ($stage !== null) $GLOBALS['faults'][$stage] = new \RuntimeException('original');
        $rows[] = fioObserve(false, 0, $valid, $cleanup);
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([null, 'execute', 'read'] as $stage) {
            $events = $stage === 'execute' ? ['allocate', 'execute', 'unlink']
                : ['allocate', 'execute', 'read', 'unlink'];
            $expected = array_merge($expected, array_fill(0, 2, [null, true, $events]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/storageBenchmark/fio.php lifetime operations; native unlink never runs. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkFioCleanupResultFixture', ['observe', 'operationObserve']).<<<'PHP'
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
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkFioCleanupResultFixture', ['storageBenchmark/fio.php']);
    }
}
