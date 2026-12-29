<?php
/** Verify workload bounds before allocation in scripts/lib/storageBenchmark/file.php with intercepted operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';
require_once dirname(__DIR__, 2).'/storageBenchmark/file.php';

class StorageBenchmarkFileBoundsSafetyTest extends FunctionObservationTestCase
{
    public function testMalformedTargetsStopBeforeProbingOrReservation(): void
    {
        $targets = ['', '-', '--', '--help', '--output=fixture', '-fixture/',
            "\0", "\0/fixture", "/fixture\0", "/fix\0ture", "fixture\rpath", "fixture\npath"];
        $expected = [];
        foreach ($targets as $target) $expected[] = [null, "Error: unsafe target directory: {$target}\n", []];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource($targets, <<<'PHP'
    $target = $case;
    $rows[] = fileObserve(500, 30, $target);
PHP)));
    }

    public function testValidTargetsKeepFreeSpaceCommandBytes(): void
    {
        $targets = ['/fixture', '/fixture/', '/', 'relative mount', './-fixture',
            'fixture/-nested', '/-fixture', "fixture'path", ' spaced fixture '];
        $expected = [];
        foreach ($targets as $target) {
            $expected[] = [null, 'fixture free stop', [['free',
                'df -PB1 '.escapeshellarg($target)." | awk 'NR==2 {print $4}'", 'free space', true]]];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
// Stop at the first intercepted probe so later work cannot hide altered command bytes.
$GLOBALS['faults'] = ['free' => new \RuntimeException('fixture free stop')];
PHP
            .\pmssTestingCaseRowsSource($targets, <<<'PHP'
    $target = $case;
    $rows[] = fileObserve(500, 30, $target);
PHP)));
    }

    public function testNonpositiveWorkStopsBeforeProbingOrReservation(): void
    {
        $this->assertSame(array_merge(...array_fill(0, 5, array_merge(
            array_fill(0, 3, [null, "Insufficient free space.\n", []]),
            array_fill(0, 3, [null, "Error: --runtime must be a positive integer.\n", []])))),
            $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
foreach ([0, -1, -3, -PHP_INT_MAX, PHP_INT_MIN] as $invalid) {
    foreach ([1, 0, PHP_INT_MAX] as $runtime) $rows[] = fileObserve($invalid, $runtime);
    foreach ([1, 500, PHP_INT_MAX] as $size) $rows[] = fileObserve($size, $invalid);
}
PHP)));
    }

    public function testPositiveWorkRetainsCapCommandOrderSummaryAndCleanup(): void
    {
        $cases = [[1, 1, 1], [500, 30, 500], [800, 1, 800], [801, 30, 800],
            [PHP_INT_MAX, PHP_INT_MAX, 800]];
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
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$size, $runtime, $capped] = $case;
    foreach ([false, true] as $available) {
        $rows[] = fileObserve($size, $runtime);
    }
PHP)));
    }

    /** Returned refusals must stop before jobs; only an acquired reservation requires cleanup. */
    public function testRefusedCapacityReservationAndPreallocationStopBeforeJobs(): void
    {
        $free = ['free', "df -PB1 '/fixture' | awk 'NR==2 {print $4}'", 'free space', true];
        $reserved = [$free, ['reserve', '/fixture/pmss-fio-61616161.dat']];
        $allocated = array_merge($reserved, ['register', 'signals', ['lookup', 'fallocate'],
            ['preallocate', "fallocate -l 500 '/fixture/pmss-fio-61616161.dat'"],
            ['cleanup', '/fixture/pmss-fio-61616161.dat', ['dev' => 7, 'ino' => 19]]]);
        $cases = [['free', '0', "Insufficient free space.\n", [$free]],
            ['free', '1', "Insufficient free space.\n", [$free]],
            ['reservation', null, "Error: failed to reserve benchmark file.\n", $reserved]];
        // Truthy values and coerced zeroes cannot certify successful preallocation.
        foreach ([false, null, true, -1, 1, 124, '0', 0.0, [], [0]] as $status) {
            $cases[] = ['preallocated', $status, "Error: failed to preallocate benchmark file.\n", $allocated];
        }
        $expected = [];
        foreach ($cases as [, , $message, $events]) $expected[] = [null, $message, $events];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$phase, $value] = $case;
    $GLOBALS['free'] = '1000'; $GLOBALS['reservation'] = ['dev' => 7, 'ino' => 19];
    $GLOBALS['preallocated'] = 0; $GLOBALS['available'] = true;
    $GLOBALS[$phase] = $value;
    $rows[] = fileObserve(500, 30);
PHP)));
    }

    /** Substitute every host operation; no files, shutdown hooks, signals or commands are used. */
    private function fixture(): string
    {
        return $this->pmssObservationFunctionsFixture('BenchmarkFileBoundsFixture', ['storageBenchmarkRunFileTests'],
            'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function storageBenchmarkFail($message) { throw new \RuntimeException($message); }
function storageBenchmarkRequireCommandField($command, $label, $positive) {
    return observe(['free', $command, $label, $positive], $GLOBALS['free'], 'free');
}
function random_bytes($length) { return str_repeat('a', $length); }
function storageBenchmarkFileReserve($path) { return observe(['reserve', $path], $GLOBALS['reservation'], 'reserve'); }
function register_shutdown_function($callback) { observe('register'); }
function storageBenchmarkSignalExitInstall() { observe('signals'); }
function pmssCommandPath($name) { return observe(['lookup', $name], $GLOBALS['available'] ? '/fixture/fallocate' : '', 'lookup'); }
function runCommand($command) { return observe(['preallocate', $command], $GLOBALS['preallocated'], 'preallocate'); }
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
$GLOBALS['free'] = '1000';
$GLOBALS['reservation'] = ['dev' => 7, 'ino' => 19];
$GLOBALS['preallocated'] = 0;
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP);
    }
}
