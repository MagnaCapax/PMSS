<?php
/** Verify benchmark idle-evidence publication failures without host probes or log writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';
require_once __DIR__.'/../../storageBenchmark.php';

class StorageBenchmarkIdlePublicationSafetyTest extends FunctionObservationTestCase
{
    /** Inputs, verdicts and optional evidence are specified independently of the preflight implementation. */
    private const CASES = [
        [null, null, null, false, ['warn' => 'ioping returned no value']],
        [0, null, null, true, []],
        [99.5, 84.5, null, true, ['iostat_util_pct' => 84.5]],
        [100, 85, null, true, ['iostat_util_pct' => 85]],
        [100.5, null, null, false, ['warn' => 'ioping above threshold']],
        [100, 85.5, null, false, ['iostat_util_pct' => 85.5, 'warn_util' => 'iostat util high']],
        [null, 85, null, false, ['warn' => 'ioping returned no value', 'iostat_util_pct' => 85]],
        [100, 85, 'md2 resync', false, ['iostat_util_pct' => 85, 'md_sync' => 'md2 resync']],
        [null, null, 'md2 recover', false, ['warn' => 'ioping returned no value', 'md_sync' => 'md2 recover']],
        [100.5, 85, 'md2 check', false, ['warn' => 'ioping above threshold',
            'iostat_util_pct' => 85, 'md_sync' => 'md2 check']],
        [100, 85.5, 'md2 repair', false, ['iostat_util_pct' => 85.5,
            'warn_util' => 'iostat util high', 'md_sync' => 'md2 repair']],
        [null, 85.5, 'md2 reshape', false, ['warn' => 'ioping returned no value',
            'iostat_util_pct' => 85.5, 'warn_util' => 'iostat util high', 'md_sync' => 'md2 reshape']],
    ];
    private const APPEND_ERROR = "Error: failed to append JSON log entry: /fixture/evidence.jsonl\n";

    /** Equal thresholds remain idle; missing latency and independent busy signals retain all their evidence. */
    public function testCompletedPublicationKeepsCombinedEvidenceAndThresholdBoundaries(): void
    {
        $expected = [];
        foreach (self::CASES as $case) $expected[] = [$case[3], $this->events($case)];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture()
            .\pmssTestingCaseRowsSource(self::CASES, <<<'PHP'
    [$latency, $util, $busy] = $case;
    $rows[] = operationObserve(__NAMESPACE__.'\\preflight');
PHP)));
    }

    /** A refused append must enter the fatal diagnostic path instead of returning either verdict. */
    public function testRejectedPublicationCannotReturnAnIdleOrBusyVerdict(): void
    {
        $expected = [];
        foreach (self::CASES as $case) {
            $expected[] = [null, true, array_merge($this->events($case), [['fail', self::APPEND_ERROR]])];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().'$publish = false;'
            .\pmssTestingCaseRowsSource(self::CASES, <<<'PHP'
    [$latency, $util, $busy] = $case;
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\preflight');
    $rows[] = [$result, $caught === $refusal, $events];
PHP)));
    }

    /** Exceptions and errors from the writer propagate unchanged, without replacing them with a diagnostic. */
    public function testPublicationThrowablesKeepTheirIdentityForEveryVerdict(): void
    {
        $expected = [];
        foreach (self::CASES as $case) {
            array_push($expected, ...array_fill(0, 2, [null, true, $this->events($case)]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture()
            .\pmssTestingCaseRowsSource(self::CASES, <<<'PHP'
    [$latency, $util, $busy] = $case;
    array_push($rows, ...operationFaultRows(['append' => 'publication fault'], __NAMESPACE__.'\\preflight'));
PHP)));
    }

    /** Lock probe arguments and the complete published row before any failure is reported. */
    private function events(array $case): array
    {
        $entry = ['run_id' => 'fixture', 'test' => 'preflight-idle', 'ok' => $case[3],
            'ioping_avg_ms' => $case[0]] + $case[4];
        return [['latency', '/fixture/target'], ['util', '/var/run/pmss/iostat'],
            ['root', 'PMSS_STORAGE_BENCHMARK_SYS_BLOCK_ROOT', '/sys/block'], ['scan', '/fixture/sys/block'],
            ['append', '/fixture/evidence.jsonl', $entry]];
    }

    /** Export scripts/lib/storageBenchmark.php's preflight and real publication wrapper beside intercepted I/O. */
    private function fixture(): string
    {
        return $this->pmssObservationFunctionsFixture('BenchmarkIdlePublicationFixture',
            ['storageBenchmarkIdlePreflight', 'storageBenchmarkAppendJsonLine'], <<<'PHP'
function pmssIopingAverageMs($path) { return observe(['latency', $path], $GLOBALS['latency'], 'latency'); }
function storageBenchmarkIostatUtilPctRead($path) { return observe(['util', $path], $GLOBALS['util'], 'util'); }
function pmssEnvTrimmed($name, $default) { return observe(['root', $name, $default], '/fixture/sys/block', 'root'); }
function storageBenchmarkMdSyncBusy($root) { return observe(['scan', $root], $GLOBALS['busy'], 'scan'); }
function pmssJsonLineAppend($path, $entry) { return observe(['append', $path, $entry], $GLOBALS['publish'], 'append'); }
function storageBenchmarkFail($message) {
    observe(['fail', $message], null, 'fail');
    throw $GLOBALS['refusal'];
}
function preflight() {
    return storageBenchmarkIdlePreflight('/fixture/evidence.jsonl', ['run_id' => 'fixture'], '/fixture/target', 100, 85);
}
$publish = true; $faults = [];
$refusal = new \RuntimeException('publication refused');
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP, ['observe', 'operationObserve', 'operationCaptureObserve', 'operationFaultRows']);
    }
}
