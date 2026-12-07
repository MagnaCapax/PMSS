<?php
/** Verify workload bounds before allocation in scripts/lib/storageBenchmark/file.php with intercepted operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/storageBenchmark/file.php';

class StorageBenchmarkFileBoundsSafetyTest extends TestCase
{
    public function testMalformedTargetsStopBeforeProbingOrReservation(): void
    {
        $targets = ['', '-', '--', '--help', '--output=fixture', '-fixture/',
            "\0", "\0/fixture", "/fixture\0", "/fix\0ture", "fixture\rpath", "fixture\npath"];
        $script = $this->fixture().'$targets = '.var_export($targets, true).';'.<<<'PHP'
$rows = [];
foreach ($targets as $target) $rows[] = fileObserve(500, 30, $target);
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($targets as $target) $expected[] = [null, "Error: unsafe target directory: {$target}\n", []];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testValidTargetsKeepFreeSpaceCommandBytes(): void
    {
        $targets = ['/fixture', '/fixture/', '/', 'relative mount', './-fixture',
            'fixture/-nested', '/-fixture', "fixture'path", ' spaced fixture '];
        $script = $this->fixture().'$targets = '.var_export($targets, true).';'.<<<'PHP'
// Stop at the first intercepted probe so later work cannot hide altered command bytes.
$GLOBALS['faults'] = ['free' => new \RuntimeException('fixture free stop')];
$rows = [];
foreach ($targets as $target) $rows[] = fileObserve(500, 30, $target);
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($targets as $target) {
            $expected[] = [null, 'fixture free stop', [['free',
                'df -PB1 '.escapeshellarg($target)." | awk 'NR==2 {print $4}'", 'free space', true]]];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testNonpositiveWorkStopsBeforeProbingOrReservation(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([0, -1, -3, -PHP_INT_MAX, PHP_INT_MIN] as $invalid) {
    foreach ([1, 0, PHP_INT_MAX] as $runtime) $rows[] = fileObserve($invalid, $runtime);
    foreach ([1, 500, PHP_INT_MAX] as $size) $rows[] = fileObserve($size, $invalid);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (range(1, 5) as $unused) {
            array_push($expected, ...array_fill(0, 3, [null, "Insufficient free space.\n", []]),
                ...array_fill(0, 3, [null, "Error: --runtime must be a positive integer.\n", []]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testPositiveWorkRetainsCapCommandOrderSummaryAndCleanup(): void
    {
        $cases = [[1, 1, 1], [500, 30, 500], [800, 1, 800], [801, 30, 800],
            [PHP_INT_MAX, PHP_INT_MAX, 800]];
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$size, $runtime, $capped]) {
    foreach ([false, true] as $available) {
        $GLOBALS['available'] = $available;
        $rows[] = fileObserve($size, $runtime);
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [$size, $runtime, $capped]) {
            foreach ([false, true] as $available) {
                $events = [
                    ['free', "df -PB1 '/fixture' | awk 'NR==2 {print $4}'", 'free space', true],
                    ['reserve', '/fixture/pmss-fio-61616161.dat'], 'register', 'signals', ['lookup', 'fallocate'],
                ];
                if ($available) $events[] = ['preallocate', "fallocate -l {$capped} '/fixture/pmss-fio-61616161.dat'"];
                $events[] = ['catalog', $runtime];
                $events[] = ['base', 'stamp', 'label', 'id'];
                $events[] = ['jobs', '/fixture/events.jsonl', '/fixture/pmss-fio-61616161.dat', $capped, $runtime];
                $events[] = ['cleanup', '/fixture/pmss-fio-61616161.dat', ['dev' => 7, 'ino' => 19]];
                $expected[] = [[['fixture-job', 1, 2, 3, 4, 5, 6]], null, $events];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Substitute every host operation; no files, shutdown hooks, signals or commands are used. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkFileBoundsFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function storageBenchmarkFail($message) { throw new \RuntimeException($message); }
function storageBenchmarkRequireCommandField($command, $label, $positive) {
    return observe(['free', $command, $label, $positive], '1000', 'free');
}
function random_bytes($length) { return str_repeat('a', $length); }
function storageBenchmarkFileReserve($path) { return observe(['reserve', $path], ['dev' => 7, 'ino' => 19], 'reserve'); }
function register_shutdown_function($callback) { observe('register'); }
function storageBenchmarkSignalExitInstall() { observe('signals'); }
function pmssCommandPath($name) { return observe(['lookup', $name], $GLOBALS['available'] ? '/fixture/fallocate' : '', 'lookup'); }
function runCommand($command) { return observe(['preallocate', $command], 0, 'preallocate'); }
function storageBenchmarkFileJobs($runtime) { return observe(['catalog', $runtime], [], 'catalog'); }
function storageBenchmarkEntryBase($stamp, $label, $id) { return observe(['base', $stamp, $label, $id], [], 'base'); }
function storageBenchmarkFioJobsRun($log, $path, $size, $runtime, $jobs, $base, $params) {
    observe(['jobs', $log, $path, $size, $runtime], null, 'jobs');
    yield 'fixture-job' => ['ok' => true, 'result' => array_combine(
        ['read_bw_MBps', 'write_bw_MBps', 'read_iops', 'write_iops', 'read_p95_ms', 'write_p95_ms'],
        [1, 2, 3, 4, 5, 6])];
}
function storageBenchmarkFileCleanup($path, $identity) { return observe(['cleanup', $path, $identity], true, 'cleanup'); }
function fileObserve($size, $runtime, $target = '/fixture') {
    [$captured, $events] = operationObserve('pmssTestingOperationMessageCapture',
        [__NAMESPACE__.'\\storageBenchmarkRunFileTests',
            [$target, '/fixture/events.jsonl', 'stamp', 'label', 'id', '/dev/fixture', 'ext4', $size, $runtime]]);
    return array_merge($captured, [$events]);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.\pmssTestingFunctionExports(['storageBenchmarkRunFileTests'], 'BenchmarkFileBoundsFixture');
    }
}
