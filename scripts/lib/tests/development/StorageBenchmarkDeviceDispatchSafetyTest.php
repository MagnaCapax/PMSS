<?php
/** Verify member-device benchmark fault boundaries with intercepted probes and publication. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../storageBenchmark.php';

class StorageBenchmarkDeviceDispatchSafetyTest extends FunctionObservationTestCase
{
    use TextContainerEvidenceTestTrait;
    private const NODE = ['device' => '/dev/fixture0', 'model' => 'fixture', 'serial' => null, 'rota' => 1, 'size' => 8388608];
    private const PHASES = ['base', 'inventory', 'check', 'size', 'dd', 'ioping', 'append', 'print:1',
        'catalog', 'jobs', 'job:dev-randread-4k', 'print:2', 'job:dev-randread-1M', 'print:3', 'peer'];
    private const HEADING = "\n== Per-device read-only benchmarks ==\n";

    public function testCompletedDeviceKeepsPublicationOutputAndPeerMeasurements(): void
    {
        $this->assertSame([[[['run_id' => 'fixture-run'] + self::NODE
            + ['test' => 'device-ioping', 'ok' => true, 'metrics' => ['ioping_avg_ms' => 1.25]]], ["/dev/fixture0\tioping_avg_ms=1.25\n",
            "/dev/fixture0\tdev-randread-4k\tread_MB/s=2.00\tread_IOPS=3.0\tread_p95_ms=4.00\n",
            "/dev/fixture0\tdev-randread-1M\tread_MB/s=2.00\tread_IOPS=3.0\tread_p95_ms=4.00\n"], self::HEADING],
            $this->trace()], $this->pmssRunObservationRowsFixture($this->fixture(), '',
                "operationObserve(__NAMESPACE__.'\\\\dispatch')", ''));
    }

    public function testEveryProbePublicationAndPresentationFaultStopsTheController(): void
    {
        $expected = [];
        foreach (self::PHASES as $index => $phase) {
            // Includes faults while resuming the job generator after its first displayed result.
            array_push($expected, ...array_fill(0, 2, [null, true, array_slice($this->trace(), 0, $index + 1)]));
        }
        foreach ([null, \RuntimeException::class, \Error::class] as $pending)
            $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), '',
                'operationFaultRows('.var_export(array_fill_keys(self::PHASES, 'device fault'), true)
                .', __NAMESPACE__."\\\\dispatch", '.var_export([$pending], true).')', ''));
    }

    public function testSkippedDevicesPublishBeforeReportingAndContinueTheInventory(): void
    {
        $expected = [];
        foreach ([false, true] as $readable) {
            $error = $readable ? 'unable to determine block device size' : 'not a readable block device';
            $entries = $lines = [];
            $events = ['base', 'inventory'];
            foreach ([0, 1] as $index) {
                $node = array_replace(self::NODE, ['device' => '/dev/fixture'.$index]);
                $entries[] = ['run_id' => 'fixture-run'] + $node + ['test' => 'device-preflight', 'ok' => false, 'error' => $error];
                $lines[] = $node['device']."\tskipped: ".$error."\n";
                $events = array_merge($events, ['check'], $readable ? ['size'] : [], ['append', 'print:'.($index + 1)]);
            }
            $events[] = ['peer', []];
            $expected[] = [[$entries, $lines, self::HEADING], $events];
        }
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$GLOBALS['nodes'][] = array_replace($GLOBALS['nodes'][0], ['path' => '/dev/fixture1']);
foreach ([false, true] as $readable) {
    $GLOBALS['size'] = null;
    $rows[] = operationObserve(__NAMESPACE__.'\\dispatch');
}
PHP));
    }

    public function testSkipPublicationFaultsCannotReportOrReachAnotherDevice(): void
    {
        $expected = [];
        foreach ([false, true] as $readable) foreach (['append', 'print:1'] as $phase) {
            $events = array_merge(['base', 'inventory', 'check'], $readable ? ['size'] : [], ['append'],
                $phase === 'print:1' ? ['print:1'] : []);
            array_push($expected, ...array_fill(0, 2, [null, true, $events]));
        }
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$GLOBALS['nodes'][] = array_replace($GLOBALS['nodes'][0], ['path' => '/dev/fixture1']);
foreach ([false, true] as $readable) {
    $GLOBALS['size'] = null;
    array_push($rows, ...operationFaultRows(['append' => 'publication fault', 'print:1' => 'display fault'], __NAMESPACE__.'\\dispatch'));
}
PHP));
    }

    public function testUnavailableLatencyAndFailedJobsKeepOnlyObservedPeerMetrics(): void
    {
        $this->assertSame([[[['run_id' => 'fixture-run'] + self::NODE
            + ['test' => 'device-ioping', 'ok' => false, 'metrics' => ['ioping_avg_ms' => 0]]], [], self::HEADING], ['base', 'inventory', 'check', 'size', 'dd',
            'ioping', 'append', 'catalog', 'jobs', 'job:dev-randread-4k', 'job:dev-randread-1M',
            ['peer', ['/dev/fixture0' => ['dd_mb' => 20, 'iop_ms' => null]]]]],
            $this->pmssRunObservationRowsFixture($this->fixture(), '$GLOBALS[\'latency\'] = null; $GLOBALS[\'jobOk\'] = false;',
                "operationObserve(__NAMESPACE__.'\\\\dispatch')", ''));
    }

    public function testEmptyInventoryCannotStartAnyDeviceProbe(): void
    {
        $this->assertSame([[[], [], self::HEADING], ['base', 'inventory', ['peer', []]]],
            $this->pmssRunObservationRowsFixture($this->fixture(), '$GLOBALS[\'nodes\'] = [];',
                "operationObserve(__NAMESPACE__.'\\\\dispatch')", ''));
    }

    /** Fix the complete permitted trace independently of the controller under test. */
    private function trace(): array
    {
        return array_merge(array_slice(self::PHASES, 0, -1),
            [['peer', ['/dev/fixture0' => ['fio4k_mb' => 2, 'dd_mb' => 20, 'iop_ms' => 1.25]]]]);
    }

    /** Execute scripts/lib/storageBenchmark/device.php without devices, processes or host writes. */
    private function fixture(): string
    {
        return $this->pmssObservationFunctionsFixture('BenchmarkDeviceDispatchFixture',
            ['storageBenchmarkRunDeviceTests', 'storageBenchmarkDevicePreflightSkip'],
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function storageBenchmarkEntryBase($ts, $label, $id) { return observe('base', ['run_id' => $id]); }
function pmssStorageHealthDiskInventoryRead() { return observe('inventory', $GLOBALS['nodes']); }
function storageBenchmarkDeviceIsReadableBlock($path) { return observe('check', $GLOBALS['readable']); }
function storageBenchmarkDeviceSizeBytesRead($path) { return observe('size', $GLOBALS['size']); }
function storageBenchmarkDdTestRun(...$args) { return observe('dd', ['mbps' => 20]); }
function pmssIopingAverageMs($path) { return observe('ioping', $GLOBALS['latency']); }
function storageBenchmarkAppendJsonLine($path, $entry) { observe('append'); $GLOBALS['entries'][] = $entry; }
function printf($format, ...$args) { observe('print:'.++$GLOBALS['prints']); $GLOBALS['lines'][] = \sprintf($format, ...$args); }
function storageBenchmarkDeviceJobs() { return observe('catalog', []); }
function storageBenchmarkFioJobsRun(...$args) {
    observe('jobs');
    foreach (['dev-randread-4k', 'dev-randread-1M'] as $name) {
        observe('job:'.$name);
        yield $name => ['ok' => $GLOBALS['jobOk'], 'result' => ['read_bw_MBps' => 2, 'read_iops' => 3, 'read_p95_ms' => 4]];
    }
}
function storageBenchmarkPrintPeerWarnings($peer) { observe(['peer', $peer], null, 'peer'); }
function dispatch($pending = null) {
    // Keep the original phase authoritative even when every subsequent boundary is armed.
    if ($pending !== null) $GLOBALS['faults'] += \pmssTestingPhasePendingFaults($GLOBALS['phases'], key($GLOBALS['faults']), new $pending('pending fault'));
    $GLOBALS['entries'] = $GLOBALS['lines'] = []; $GLOBALS['prints'] = 0;
    ob_start();
    try { storageBenchmarkRunDeviceTests('/fixture/log', 'fixture-ts', 'fixture-label', 'fixture-run', 4194304, 3); }
    finally { $output = ob_get_clean(); }
    return [$GLOBALS['entries'], $GLOBALS['lines'], $output];
}
$GLOBALS['readable'] = $GLOBALS['jobOk'] = true;
$GLOBALS['size'] = 8388608; $GLOBALS['latency'] = 1.25;
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .'$GLOBALS["phases"] = '.var_export(self::PHASES, true).';'
            .'$GLOBALS["nodes"] = '.var_export([['path' => '/dev/fixture0'] + array_diff_key(self::NODE, ['device' => true])], true).';',
            ['observe', 'operationObserve', 'operationFaultRows']);
    }
}
