<?php
/** Verify fio output acquisition types and unchanged decoding with intercepted storage probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkFioCaptureSafetyTest extends TestCase
{
    public function testNonTextReadsCannotReachNormalizationOrDecoding(): void
    {
        $script = $this->fixture().<<<'PHP'
$containers = \pmssTestingTextContainerValues($valid, $stream, 'conversion fault');
$values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers));
$rows = [];
try {
    foreach ([0, 1, 124] as $rc) {
        foreach ($values as $payload) $rows[] = fioObserve($payload, $rc);
    }
    $stillOpen = is_resource($stream);
} finally {
    \fclose($stream);
}
echo json_encode([$rows, $stillOpen, is_resource($containers['closed']),
    $containers['stringable']->calls, $containers['exception']->calls, $containers['error']->calls]);
PHP;
        $this->assertSame([array_fill(0, 54, $this->expected('fio failed')), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testTextReadsKeepFailuresOriginalBytesAndMetrics(): void
    {
        $payloads = ['', " \t\r\n", "\0", '{', 'null', '[]', '{}',
            '{"jobs":[{"read":{"iops":2}}]}', " \t{\"jobs\":[{\"read\":{\"iops\":2}}]}\r\n"];
        $script = $this->fixture().'$payloads = '.var_export($payloads, true).';'.<<<'PHP'
$rows = [];
foreach ($payloads as $payload) $rows[] = fioObserve($payload);
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($payloads as $index => $payload) {
            $expected[] = $this->expected($index < 3 ? 'fio failed' : ($index < 7 ? 'invalid fio JSON' : null),
                $index < 3 ? ['trim'] : ['trim', ['decode', $payload]]);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testNonzeroOrNonnativeZeroStatusesStillSkipTextParsing(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([1, 124, 137, false, true, null, 0.0, '0'] as $rc) $rows[] = fioObserve($valid, $rc);
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 8, $this->expected('fio failed')), $this->pmssRunInlinePhpJson($script));
    }

    /** Pin result, command bytes and cleanup order independently of capture validation. */
    private function expected(?string $error, array $parsing = []): array
    {
        $result = $error !== null ? ['ok' => false, 'error' => $error] : ['ok' => true, 'result' => [
            'read_bw_MBps' => 0, 'write_bw_MBps' => 0, 'read_iops' => 2, 'write_iops' => 0,
            'read_p95_ms' => 0, 'write_p95_ms' => 0, 'raw' => ['jobs' => [['read' => ['iops' => 2]]]]]];
        $command = "fio --output-format=json --output '/fixture/fio.json' --name='fixture'"
            ." --filename='/fixture/data' --size=4096 --time_based=1 --runtime=1 --rw='read'"
            .' --ioengine=libaio --iodepth=1 --numjobs=1 --direct=1 --group_reporting=1';
        return [$result, array_merge([['allocate', 'fio-'], ['execute', $command, true],
            ['read', '/fixture/fio.json'], ['unlink', '/fixture/fio.json']], $parsing)];
    }

    /** Intercept scripts/lib/storageBenchmark/fio.php acquisition and parsing; no files or commands run. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkFioCaptureFixture', ['observe']).'require_once '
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
    $GLOBALS['events'] = [];
    $job = ['name' => 'fixture', 'rw' => 'read', 'iodepth' => 1, 'numjobs' => 1, 'direct' => 1];
    return [fioRun('/fixture/data', 4096, 1, $job), $GLOBALS['events']];
}
\set_error_handler(static function ($level, $message) { throw new \ErrorException($message, 0, $level); });
$valid = '{"jobs":[{"read":{"iops":2}}]}';
PHP;
        return $script.'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark/fio.php', 'BenchmarkFioCaptureFixture');
    }
}
