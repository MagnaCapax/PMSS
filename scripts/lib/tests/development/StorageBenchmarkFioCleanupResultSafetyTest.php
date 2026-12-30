<?php
/** Verify fio cleanup completion and throwable precedence without file or process acquisition. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/StorageBenchmarkFioTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';

class StorageBenchmarkFioCleanupResultSafetyTest extends StorageBenchmarkFioTestCase
{
    public function testAllocationFailureStopsBeforeQuotingExecutionAndCleanup(): void
    {
        $this->assertSame([
            [['ok' => false, 'error' => 'unable to allocate fio JSON temp file'], null, ['allocate']],
            [null, true, ['allocate']], [null, true, ['allocate']],
        ], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$GLOBALS['allocated'] = null;
$GLOBALS['quoteCount'] = 0;
$rows = [fioObserve(true, 0, $valid)];
foreach (caseKinds(['allocate' => 'allocation fault']) as $type) {
    $rows[] = fioObserve(true, 0, $valid, $GLOBALS['faults']['allocate']);
}
PHP)));
    }

    public function testEveryQuotingFaultReleasesOutputWithFinallyPrecedence(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
// Name, target, mode, both optional block sizes, then output are quoted after acquisition.
$values = ['fixture', '/fixture/data', 'read', '4k', '4k/100', '/fixture/fio.json'];
foreach (range(1, 6) as $position) foreach (caseKinds(['quote:'.$position => 'quoting fault']) as $type) {
    $original = $GLOBALS['faults']['quote:'.$position];
    foreach ([null, new \RuntimeException('pending work'), new \Error('pending work')] as $pending)
    foreach ([false, true, null, 0, 1, -1, 0.0, 1.0, '1', 'true', [], [true], new \stdClass(),
        new \RuntimeException('cleanup fault'), new \Error('cleanup fault')] as $removed) {
        $GLOBALS['quoteCount'] = 0;
        // Quoting failure releases output before either pending execution or read can run.
        $GLOBALS['faults'] = ['quote:'.$position => $original, 'execute' => $pending, 'read' => $pending];
        $cleanupThrows = $removed instanceof \Throwable;
        if ($cleanupThrows) $GLOBALS['faults']['unlink'] = $removed;
        $expected = ['allocate'];
        foreach (array_slice($values, 0, $position) as $value) $expected[] = ['quote', $value];
        $expected[] = 'unlink';
        $validCases = fioObserve($cleanupThrows ? false : $removed, 0, $valid,
            $cleanupThrows ? $removed : $original, ['bs' => '4k', 'bssplit' => '4k/100'])
            === [null, true, $expected] && $validCases;
    }
}
PHP, 'validCases')));
    }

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
        $expected = [];
        foreach ([$this->pmssFioSuccess([])[0], ['ok' => false, 'error' => 'fio failed'],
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
            $expected = array_merge($expected, array_fill(0, $stage === 'execute' ? 72 : 24, [null, true,
                $stage === 'execute' ? ['allocate', 'execute', 'unlink'] : ['allocate', 'execute', 'read', 'unlink']]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['execute', 'read'] as $stage) {
    foreach (\pmssTestingFaultPairs('original', $stage === 'execute' ? 'pending read fault' : null) as [$failure, $pending]) {
        // Unknown cleanup evidence must not hide an earlier throwable; execution wins over a pending read fault.
        $GLOBALS['faults'] = [$stage => $failure];
        if ($stage === 'execute') $GLOBALS['faults']['read'] = $pending;
        foreach ([false, true, null, 0, 1, 0.0, 1.0, '1', 'true', [], [true], new \stdClass()] as $removed) {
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
            $expected = array_merge($expected, array_fill(0, $stage === null ? 2 : 4, [null, true,
                $stage === 'execute' ? ['allocate', 'execute', 'unlink'] : ['allocate', 'execute', 'read', 'unlink']]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, 'execute', 'read'] as $stage) {
    // Cross both original throwable families with both cleanup families, including mixed pairs.
    foreach ($stage === null ? [null] : [\RuntimeException::class, \Error::class] as $originalKind) {
        foreach (caseKinds(['unlink' => 'cleanup']) as $type) {
            if ($stage !== null) $GLOBALS['faults'][$stage] = new $originalKind('original');
            $rows[] = fioObserve(false, 0, $valid, $GLOBALS['faults']['unlink']);
        }
    }
}
PHP)));
    }

    /** Intercept scripts/lib/storageBenchmark/fio.php lifetime operations; native unlink never runs. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('BenchmarkFioCleanupResultFixture', 'scripts/lib/storageBenchmark.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function pmssCreatePrivateTempFile($prefix) { return observe('allocate', $GLOBALS['allocated'], 'allocate'); }
function escapeshellarg($value) {
    // Ordinary cleanup cases keep their original trace; fault cases observe every quoting boundary.
    if (isset($GLOBALS['quoteCount'])) observe(['quote', $value], null, 'quote:'.++$GLOBALS['quoteCount']);
    return \escapeshellarg($value);
}
function runCommand($command, $verbose) { return observe('execute', $GLOBALS['rc'], 'execute'); }
function file_get_contents($path) { return observe('read', $GLOBALS['payload'], 'read'); }
function unlink($path) { return observe('unlink', $GLOBALS['removed'], 'unlink'); }
function fioObserve($removed, $rc, $payload, $expectedFault = null, array $options = []) {
    $GLOBALS['removed'] = $removed; $GLOBALS['rc'] = $rc; $GLOBALS['payload'] = $payload;
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\fioRun', ['/fixture/data', 4096, 1,
        $options + ['name' => 'fixture', 'rw' => 'read', 'iodepth' => 1, 'numjobs' => 1, 'direct' => 1]]);
    return [$result, $caught === null ? null : $caught === $expectedFault, $events];
}
$valid = '{"jobs":[{"read":{"iops":2}}]}';
$GLOBALS['allocated'] = '/fixture/fio.json';
PHP
        , ['observe', 'operationCaptureObserve', 'caseKinds'], ['storageBenchmark/fio.php']);
    }
}
