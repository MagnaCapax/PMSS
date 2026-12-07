<?php
/** Characterize RAID observation faults and idle-evidence publication without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../storageBenchmark.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkMdSyncFaultSafetyTest extends TestCase
{
    /** A fault must retain its identity and stop discovery before any later observation. */
    public function testScanFaultsStopAtTheFailingObservation(): void
    {
        $phases = ['glob', 'readable:md0', 'read:md0', 'readable:md1', 'read:md1', 'readable:md2', 'read:md2'];
        $expected = [];
        foreach ($phases as $index => $phase) {
            foreach ([0, 1] as $_) $expected[] = [null, true, array_slice($this->scanEvents(), 0, $index + 1)];
        }
        $this->assertSame($expected, $this->observe($phases, false));
    }

    /** Healthy earlier probes cannot publish an idle record when a later acquisition throws. */
    public function testPreflightFaultsCannotPublishPartialIdleEvidence(): void
    {
        $phases = ['latency', 'util', 'root', 'glob', 'readable:md0', 'read:md0',
            'readable:md1', 'read:md1', 'readable:md2', 'read:md2'];
        $events = array_merge($this->preflightEvents(), $this->scanEvents());
        $expected = [];
        foreach ($phases as $index => $phase) {
            foreach ([0, 1] as $_) $expected[] = [null, true, array_slice($events, 0, $index + 1)];
        }
        $this->assertSame($expected, $this->observe($phases, true));
    }

    /** Native idle/busy results still publish one complete record with the existing schema. */
    public function testCompletedPreflightRetainsIdleAndAllBusyActivityRecords(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['idle', 'resync', 'recover', 'check', 'repair', 'reshape'] as $action) {
    caseStart([], null);
    $GLOBALS['action'] = $action;
    $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkIdlePreflight',
        ['/fixture/evidence.jsonl', ['run_id' => 'fixture'], '/fixture/target', 100, 85]);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (['idle', 'resync', 'recover', 'check', 'repair', 'reshape'] as $action) {
            $idle = $action === 'idle';
            $entry = ['run_id' => 'fixture', 'test' => 'preflight-idle', 'ok' => $idle,
                'ioping_avg_ms' => 2.5, 'iostat_util_pct' => 12.5];
            if (!$idle) $entry['md_sync'] = 'md2 '.$action;
            $expected[] = [$idle, array_merge($this->preflightEvents(), $this->scanEvents(),
                [['append', '/fixture/evidence.jsonl', $entry]])];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Capture both throwable families using the existing fixture primitives. */
    private function observe(array $phases, bool $preflight): array
    {
        $script = $this->fixture().'$phases = '.var_export($phases, true).';$preflight = '
            .var_export($preflight, true).';'.<<<'PHP'
$rows = [];
foreach ($phases as $phase) {
    foreach ([\RuntimeException::class, \Error::class] as $kind) {
        caseStart([$phase => 'observation fault'], $kind);
        $GLOBALS['action'] = 'resync';
        $function = $preflight ? 'storageBenchmarkIdlePreflight' : 'storageBenchmarkMdSyncBusy';
        $arguments = $preflight ? ['/fixture/evidence.jsonl', ['run_id' => 'fixture'], '/fixture/target', 100, 85]
            : ['/fixture/sys/block///'];
        [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
            [__NAMESPACE__.'\\'.$function, $arguments]);
        $rows[] = [$result, $caught === $GLOBALS['faults'][$phase], $events];
    }
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    /** Pin ordered I/O independently of the discovery loop, including inactive earlier arrays. */
    private function scanEvents(): array
    {
        $events = [['glob', '/fixture/sys/block/md*/md/sync_action']];
        foreach (['md0', 'md1', 'md2'] as $device) {
            $path = '/fixture/sys/block/'.$device.'/md/sync_action';
            $events[] = ['readable', $path];
            $events[] = ['read', $path];
        }
        return $events;
    }

    private function preflightEvents(): array
    {
        return [['latency', '/fixture/target'], ['util', '/var/run/pmss/iostat'],
            ['root', 'PMSS_STORAGE_BENCHMARK_SYS_BLOCK_ROOT', '/sys/block']];
    }

    /** Export scripts/lib/storageBenchmark.php scan/caller functions beside intercepted boundaries. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('BenchmarkMdSyncFaultFixture',
            ['caseStart', 'observe', 'operationObserve']).<<<'PHP'
function glob($pattern) {
    return observe(['glob', $pattern], ['/fixture/sys/block/md0/md/sync_action',
        '/fixture/sys/block/md1/md/sync_action', '/fixture/sys/block/md2/md/sync_action'], 'glob');
}
function is_readable($path) { return observe(['readable', $path], true, 'readable:'.basename(dirname($path, 2))); }
function file_get_contents($path) {
    $device = basename(dirname($path, 2));
    return observe(['read', $path], $device === 'md2' ? $GLOBALS['action']."\n" : "idle\n", 'read:'.$device);
}
function pmssIopingAverageMs($path) { return observe(['latency', $path], 2.5, 'latency'); }
function storageBenchmarkIostatUtilPctRead($path) { return observe(['util', $path], 12.5, 'util'); }
function pmssEnvTrimmed($name, $default) { return observe(['root', $name, $default], '/fixture/sys/block', 'root'); }
function storageBenchmarkAppendJsonLine($path, $entry) { observe(['append', $path, $entry], null, 'append'); }
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .\pmssTestingFunctionExports(['pmssFilesystemPathHasNulByte', 'storageBenchmarkMdSyncBusy', 'storageBenchmarkIdlePreflight'],
                'BenchmarkMdSyncFaultFixture');
    }
}
