<?php
/** Verify fio output acquisition types and unchanged decoding with intercepted storage probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/StorageBenchmarkFioTestCase.php';

class StorageBenchmarkFioCaptureSafetyTest extends StorageBenchmarkFioTestCase
{
    public function testNonTextReadsCannotReachNormalizationOrDecoding(): void
    {
        $this->assertSame([array_fill(0, 54, $this->expected('fio failed')), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($this->fixture().'echo json_encode('
            .TextContainerTestCase::pmssTextContainerRowsCaptureSource('$valid', <<<'PHP'
    foreach ([0, 1, 124] as $rc) foreach (array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], $containers) as $payload) {
        $rows[] = fioObserve($payload, $rc);
    }
PHP).');'));
    }

    public function testTextReadsKeepFailuresOriginalBytesAndMetrics(): void
    {
        $payloads = ['', " \t\r\n", "\0", '{', 'null', '[]', '{}',
            '{"jobs":[{"read":{"iops":2}}]}', " \t{\"jobs\":[{\"read\":{\"iops\":2}}]}\r\n"];
        $expected = [];
        foreach ($payloads as $index => $payload) {
            $expected[] = $this->expected($index < 3 ? 'fio failed' : ($index < 7 ? 'invalid fio JSON' : null),
                $index < 3 ? ['trim'] : ['trim', ['decode', $payload]]);
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), $payloads, <<<'PHP'
    $rows[] = fioObserve($case);
PHP));
    }

    public function testNonzeroOrNonnativeZeroStatusesStillSkipTextParsing(): void
    {
        $this->assertSame(array_fill(0, 8, $this->expected('fio failed')), $this->pmssRunCaseRowsFixture($this->fixture(),
            [1, 124, 137, false, true, null, 0.0, '0'], <<<'PHP'
    $rows[] = fioObserve($valid, $case);
PHP));
    }

    public function testParsingThrowablesPropagateAfterCleanupWithoutRetry(): void
    {
        $valid = '{"jobs":[{"read":{"iops":2}}]}';
        $cases = $expected = [];
        foreach (['trim' => ['', " \t\r\n", '{', $valid], 'decode' => ['{', 'null', '[]', $valid]] as $stage => $payloads) {
            foreach ($payloads as $payload) {
                $cases[] = [$stage, $payload];
                // Both throwable families must escape unchanged after exactly one output removal.
                array_push($expected, ...array_fill(0, $stage === 'trim' ? 6 : 2, [null, true,
                    $this->expected('invalid fio JSON', $stage === 'trim' ? ['trim'] : ['trim', ['decode', $payload]])[1]]));
            }
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), $cases, <<<'PHP'
    [$stage, $payload] = $case;
    foreach (\pmssTestingFaultPairs('parsing fault', $stage === 'trim' ? 'pending decode' : null) as [$failure, $pending]) {
        $GLOBALS['faults'] = [$stage => $failure];
        if ($stage === 'trim') $GLOBALS['faults']['decode'] = $pending;
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\fioObserve', [$payload]);
        $rows[] = [$result, $caught === $failure, $events];
    }
PHP));
    }

    public function testCleanupThrowablesPreventPendingParsingFaults(): void
    {
        $this->assertSame(array_fill(0, 6, [null, true, $this->expected('fio failed')[1]]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
// Arm later parsing faults too: cleanup must remain the first and only observed failure.
foreach (\pmssTestingFaultPairs('cleanup fault', 'pending parsing fault') as [$failure, $pending]) {
    $GLOBALS['faults'] = ['unlink' => $failure, 'trim' => $pending, 'decode' => $pending];
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\fioObserve', [$valid]);
    $rows[] = [$result, $caught === $GLOBALS['faults']['unlink'], $events];
}
PHP)));
    }

    public function testIncompleteCleanupPreventsPendingParsingFaults(): void
    {
        $this->assertSame(array_fill(0, 54, $this->expected('fio failed')),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, null, 0, 1, '1', 'true', [], [true], new \stdClass()] as $removed) {
    foreach ([$valid, '{', false] as $payload) {
        // Failed or unknown removal evidence must win even when later parsers would throw.
        foreach (caseKinds(['trim' => 'normalization fault', 'decode' => 'decoding fault']) as $kind) {
            $rows[] = fioObserve($payload);
        }
    }
}
PHP)));
    }

    public function testFailedStatusesPreventPendingParsingFaultsAfterCleanup(): void
    {
        $this->assertSame(array_fill(0, 16, $this->expected('fio failed')),
            $this->pmssRunCaseRowsFixture($this->fixture(), [1, 124, 137, false, true, null, 0.0, '0'], <<<'PHP'
    // Successful cleanup alone cannot authorize parsing without a native zero process status.
    foreach (caseKinds(['trim' => 'normalization fault', 'decode' => 'decoding fault']) as $kind) {
        $rows[] = fioObserve($valid, $case);
    }
PHP));
    }

    public function testNonTextReadsPreventPendingNormalizationAndDecodingFaults(): void
    {
        $this->assertSame(array_fill(0, 22, $this->expected('fio failed')),
            $this->pmssRunCaseRowsFixture($this->fixture(), [null, false, true, 0, 1, -1, 1.5, INF, NAN, [], ['jobs' => []]], <<<'PHP'
// Even successful execution and cleanup cannot authorize parsers to consume a non-text observation.
    foreach (caseKinds(['trim' => 'normalization fault', 'decode' => 'decoding fault']) as $kind) {
        $rows[] = fioObserve($case);
    }
PHP));
    }

    /** Pin result, command bytes and cleanup order independently of capture validation. */
    private function expected(?string $error, array $parsing = []): array
    {
        $events = array_merge([['allocate', 'fio-'], ['execute',
            sprintf(self::FIO_COMMAND, "'fixture'", 4096, 1, "'read'", 1, 1, 1), true],
            ['read', '/fixture/fio.json'], ['unlink', '/fixture/fio.json']], $parsing);
        return $error !== null ? [['ok' => false, 'error' => $error], $events] : $this->pmssFioSuccess($events);
    }

    /** Intercept scripts/lib/storageBenchmark/fio.php acquisition and parsing; no files or commands run. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('BenchmarkFioCaptureFixture', 'scripts/lib/storageBenchmark/fio.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';require_once '
            .var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssCreatePrivateTempFile($prefix) { return observe(['allocate', $prefix], '/fixture/fio.json', 'allocate'); }
function runCommand($command, $verbose) { return observe(['execute', $command, $verbose], $GLOBALS['rc'], 'execute'); }
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['payload'], 'read'); }
function unlink($path) {
    return observe(['unlink', $path], array_key_exists('removed', $GLOBALS) ? $GLOBALS['removed'] : true, 'unlink');
}
function trim($value) { observe('trim'); return \trim($value); }
function pmssJsonDecodeAssoc($payload) { observe(['decode', $payload], null, 'decode'); return \pmssJsonDecodeAssoc($payload); }
function fioObserve($payload, $rc = 0) {
    $GLOBALS['payload'] = $payload;
    $GLOBALS['rc'] = $rc;
    return operationObserve(__NAMESPACE__.'\\fioRun', ['/fixture/data', 4096, 1,
        ['name' => 'fixture', 'rw' => 'read', 'iodepth' => 1, 'numjobs' => 1, 'direct' => 1]]);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
$valid = '{"jobs":[{"read":{"iops":2}}]}';
PHP
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';',
            ['observe', 'operationObserve', 'operationFaultRows', 'operationCaptureObserve', 'caseKinds']);
    }
}
