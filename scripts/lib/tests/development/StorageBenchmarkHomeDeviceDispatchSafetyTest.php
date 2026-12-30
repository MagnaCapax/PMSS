<?php
/** Verify mounted-device dispatch fault boundaries without commands or filesystem writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class StorageBenchmarkHomeDeviceDispatchSafetyTest extends InputObservationTestCase
{
    private const NAMES = ['home-device-randread-4k', 'home-device-seqread-1M'];
    private const NOTE = "/dev/fixture0\thome-device-randread-4k\tnot measured (fio unavailable)\n";

    /** Every runner, publication, formatting and display fault must stop the remaining read jobs. */
    public function testFioDispatchFaultsRetainOnlyTheCompletedOutputPrefix(): void
    {
        $expected = [];
        foreach (range(1, 10) as $phase) {
            array_push($expected, ...array_fill(0, 6, [null, true,
                array_slice($this->fioTrace(true), 0, $phase),
                $phase <= 5 ? '' : $this->fioLine(self::NAMES[0], true), true]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
foreach (range(1, 10) as $phase) foreach ([new \RuntimeException('dispatch fault'), new \Error('dispatch fault')] as $fault) {
    foreach ([null, new \RuntimeException('pending fault'), new \Error('pending fault')] as $pending) {
        $rows[] = dispatch(true, $phase, $fault, true, 0, $pending);
    }
}
PHP, '$rows, JSON_PRESERVE_ZERO_FRACTION')));
    }

    /** The fallback's unmeasured record and text precede dd; neither permits progress after a fault. */
    public function testFallbackFaultsRetainUnmeasuredEvidenceBeforeStopping(): void
    {
        $expected = [];
        foreach (range(1, 6) as $phase) {
            array_push($expected, ...array_fill(0, 6, [null, true,
                array_slice($this->ddTrace(true), 0, $phase), $phase <= 2 ? '' : self::NOTE, true]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
foreach (range(1, 6) as $phase) foreach ([new \RuntimeException('fallback fault'), new \Error('fallback fault')] as $fault) {
    foreach ([null, new \RuntimeException('pending fault'), new \Error('pending fault')] as $pending) {
        $rows[] = dispatch(false, $phase, $fault, true, 0, $pending);
    }
}
PHP, '$rows, JSON_PRESERVE_ZERO_FRACTION')));
    }

    /** A reported fio failure remains a result: skip formatting and continue with the other read job. */
    public function testFailedFioMeasurementsDoNotEnterTheDdFallback(): void
    {
        $this->assertSame([null, true, $this->fioTrace(false),
            $this->fioLine(self::NAMES[0], false).$this->fioLine(self::NAMES[1], false), true],
            $this->pmssRunInlinePhpJson($this->fixture().'echo json_encode(dispatch(true, 0, null, false), JSON_PRESERVE_ZERO_FRACTION);'));
    }

    /** Missing dd measurements must keep n/a and never reach numeric formatting, regardless of status. */
    public function testUnavailableDdMeasurementsKeepTheUnmeasuredRandomRecord(): void
    {
        $this->assertSame(array_fill(0, 4, [null, true, $this->ddTrace(false),
            self::NOTE."/dev/fixture0\thome-device-seqread-dd\tdd_seqread_MB/s=n/a\n", true]),
            $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
foreach ([0, 1, 124, -1] as $rc) $rows[] = dispatch(false, 0, null, false, $rc);
PHP, '$rows, JSON_PRESERVE_ZERO_FRACTION')));
    }

    /** Control runs lock read-only runner inputs, publication-before-display and complete terminal text. */
    public function testSuccessfulDispatchKeepsReadOnlyJobsAndExactOutput(): void
    {
        $this->assertSame([[null, true, $this->fioTrace(true),
            $this->fioLine(self::NAMES[0], true).$this->fioLine(self::NAMES[1], true), true],
            [null, true, $this->ddTrace(true),
                self::NOTE."/dev/fixture0\thome-device-seqread-dd\tdd_seqread_MB/s=12.50\n", true]],
            $this->pmssRunInlinePhpJson($this->fixture().'echo json_encode([dispatch(true), dispatch(false)], JSON_PRESERVE_ZERO_FRACTION);'));
    }

    /** Expected event prefixes come from the dispatch contract, independently of observed execution. */
    private function fioTrace(bool $ok): array
    {
        $events = [];
        foreach (self::NAMES as $index => $name) {
            array_push($events, ['fio', $name, $index === 0 ? 'randread' : 'read', true], ['append', $name, $ok, null]);
            if ($ok) array_push($events, ['format', 12.5, 2], ['format', 40.0, 1]);
            $events[] = 'display';
        }
        return $events;
    }

    /** The unavailable-fio path must publish random-read absence before starting its sequential read. */
    private function ddTrace(bool $measured): array
    {
        $events = [['append', self::NAMES[0], false, false], 'display', ['dd', '/dev/fixture0', 2, 0],
            ['append', 'home-device-seqread-dd', $measured, null]];
        if ($measured) $events[] = ['format', 12.5, 2];
        $events[] = 'display';
        return $events;
    }

    /** Keep expected text literal rather than rendering it with the function under test. */
    private function fioLine(string $name, bool $ok): string
    {
        return "/dev/fixture0\t{$name}\tread_MB/s=".($ok ? '12.50' : 'n/a')."\tread_IOPS=".($ok ? '40.0' : 'n/a')."\n";
    }

    /** Exercise scripts/lib/storageBenchmark/jobs.php with both real dispatch branches and intercepted boundaries. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('BenchmarkHomeDeviceDispatchFixture', 'scripts/lib/storageBenchmark/jobs.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';'.<<<'PHP'
function storageBenchmarkAppendJsonLine($path, $entry) {
    observeNumbered(['append', $entry['test'], $entry['ok'], $entry['measured'] ?? null]);
}
function number_format($value, $decimals) { observeNumbered(['format', $value, $decimals]); return \number_format($value, $decimals); }
function printf($format, ...$values) { observeNumbered('display'); return \printf($format, ...$values); }
function random_int($minimum, $maximum) { throw new \Error('unexpected offset sampling'); }
function dispatch($fio, $phase = 0, $fault = null, $measured = true, $rc = 0, $pending = null) {
    $GLOBALS['faults'] = $fault === null ? [] : [$phase => $fault];
    // Arm only later boundaries, crossing throwable families without replacing the selected fault.
    if ($pending !== null) $GLOBALS['faults'] += array_fill_keys(array_slice(range(1, $fio ? 10 : 6), $phase), $pending);
    $level = ob_get_level();
    [[$result, $caught, $events], $output] = \pmssTestingStdoutCapture(
        'PMSS\\Testing\\ProcessFixture\\operationCaptureObserve', [static function () use ($fio, $measured, $rc) {
            storageBenchmarkHomeDeviceRunTests('/fixture/log', ['run_id' => 'fixture'],
                ['device' => '/dev/fixture0', 'size' => 2097152, 'ok' => true], 2097152, 19, $fio,
                static function ($path, $size, $runtime, $job) use ($measured) {
                    observeNumbered(['fio', $job['name'], $job['rw'], $job['readonly']]);
                    return $measured ? ['ok' => true, 'result' => ['read_bw_MBps' => 12.5, 'read_iops' => 40.0]] : ['ok' => false];
                }, static function ($path, $count, $skip) use ($measured, $rc) {
                    observeNumbered(['dd', $path, $count, $skip]);
                    return ['rc' => $rc, 'mbps' => $measured ? 12.5 : null, 'secs' => $measured ? 0.5 : null];
                });
        }]);
    return [$result, $caught === $fault, $events, $output, ob_get_level() === $level];
}
PHP
            , ['observeNumbered']);
    }
}
