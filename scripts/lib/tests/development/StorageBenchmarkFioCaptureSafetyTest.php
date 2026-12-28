<?php
/** Verify fio output acquisition types and unchanged decoding with intercepted storage probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/StorageBenchmarkFioTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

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
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource($payloads, <<<'PHP'
    $rows[] = fioObserve($case);
PHP)));
    }

    public function testNonzeroOrNonnativeZeroStatusesStillSkipTextParsing(): void
    {
        $this->assertSame(array_fill(0, 8, $this->expected('fio failed')), $this->pmssRunInlinePhpJson($this->fixture()
            .\pmssTestingCaseRowsSource([1, 124, 137, false, true, null, 0.0, '0'], <<<'PHP'
    $rows[] = fioObserve($valid, $case);
PHP)));
    }

    public function testParsingThrowablesPropagateAfterCleanupWithoutRetry(): void
    {
        $valid = '{"jobs":[{"read":{"iops":2}}]}';
        $cases = $expected = [];
        foreach (['trim' => ['', " \t\r\n", '{', $valid], 'decode' => ['{', 'null', '[]', $valid]] as $stage => $payloads) {
            foreach ($payloads as $payload) {
                $cases[] = [$stage, $payload];
                $parsing = $stage === 'trim' ? ['trim'] : ['trim', ['decode', $payload]];
                // Both throwable families must escape unchanged after exactly one output removal.
                array_push($expected, ...array_fill(0, 2, [null, true, $this->expected('invalid fio JSON', $parsing)[1]]));
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$stage, $payload] = $case;
    array_push($rows, ...operationFaultRows([$stage => 'parsing fault'], __NAMESPACE__.'\\fioObserve', [$payload]));
PHP)));
    }

    public function testCleanupThrowablesPreventPendingParsingFaults(): void
    {
        $this->assertSame(array_fill(0, 2, [null, true, $this->expected('fio failed')[1]]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
// Arm later parsing faults too: cleanup must remain the first and only observed failure.
foreach (caseKinds(['unlink' => 'cleanup fault', 'trim' => 'normalization fault', 'decode' => 'decoding fault']) as $kind) {
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\fioObserve', [$valid]);
    $rows[] = [$result, $caught === $GLOBALS['faults']['unlink'], $events];
}
echo json_encode($rows);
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
        return $this->pmssObservationLibraryFixture('BenchmarkFioCaptureFixture', 'scripts/lib/storageBenchmark/fio.php', 'require_once '
            .var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssCreatePrivateTempFile($prefix) { return observe(['allocate', $prefix], '/fixture/fio.json', 'allocate'); }
function runCommand($command, $verbose) { return observe(['execute', $command, $verbose], $GLOBALS['rc'], 'execute'); }
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['payload'], 'read'); }
function unlink($path) { return observe(['unlink', $path], true, 'unlink'); }
function trim($value) { observe('trim'); return \trim($value); }
function pmssJsonDecodeAssoc($payload) { observe(['decode', $payload], null, 'decode'); return \pmssJsonDecodeAssoc($payload); }
function fioObserve($payload, $rc = 0) {
    $GLOBALS['payload'] = $payload;
    $GLOBALS['rc'] = $rc;
    $job = ['name' => 'fixture', 'rw' => 'read', 'iodepth' => 1, 'numjobs' => 1, 'direct' => 1];
    return operationObserve(__NAMESPACE__.'\\fioRun', ['/fixture/data', 4096, 1, $job]);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
$valid = '{"jobs":[{"read":{"iops":2}}]}';
PHP
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';',
            ['observe', 'operationObserve', 'operationFaultRows', 'operationCaptureObserve', 'caseKinds']);
    }
}
