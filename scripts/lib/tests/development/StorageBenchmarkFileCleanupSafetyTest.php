<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

/** File-backed benchmark faults release reservations without running disk probes. */
class StorageBenchmarkFileCleanupSafetyTest extends CaseRowsTestCase
{
    public function testFailuresCleanBeforePropagationAndShutdownRetainsItsRetry(): void
    {
        // Entropy failure precedes reservation; signal setup follows shutdown registration.
        $stages = ['free', 'random', 'reserve', 'register', 'signals', 'lookup', 'preallocate', 'catalog', 'base', 'jobs', 'after-yield', null];
        $expected = [];
        foreach ($stages as $stage) foreach (['owned', 'replacement', 'unlink-false'] as $kind) {
            $trace = array_slice($stages, 0, -1);
            if ($stage !== null) $trace = array_slice($trace, 0, array_search($stage, $trace, true) + 1);
            $reserved = !in_array($stage, ['free', 'random', 'reserve'], true);
            if ($reserved) {
                $trace[] = 'cleanup';
                if ($kind !== 'replacement') $trace[] = 'unlink';
            }
            $expectedBefore = [$reserved && $kind !== 'owned', $trace];
            if ($reserved && $stage !== 'register') {
                $trace[] = 'cleanup';
                if ($kind === 'unlink-false') $trace[] = 'unlink';
            }
            array_push($expected, ...array_fill(0, 2, [$stage === null ? [['ready', 1, 2, 3, 4, 5, 6]] : null, true, $expectedBefore,
                $reserved && ($kind === 'replacement' || ($kind === 'unlink-false' && $stage === 'register')), $trace,
            ]));
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(),
            $stages, <<<'PHP'
    $stage = $case;
    foreach (['owned', 'replacement', 'unlink-false'] as $kind) {
        foreach (caseKinds($stage === null ? [] : [$stage => 'benchmark fault']) as $type) {
            $GLOBALS['replacement'] = $kind === 'replacement'; $GLOBALS['unlinkFails'] = $kind === 'unlink-false';
            $GLOBALS['present'] = false; $GLOBALS['shutdown'] = null;
            [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\storageBenchmarkRunFileTests',
                ['/fixture', '/fixture/events.jsonl', 'stamp', 'label', 'id', '/dev/fixture', 'ext4', 500, 30]);
            $beforeShutdown = [$GLOBALS['present'], $GLOBALS['events']];
            // A failed immediate unlink must remain retryable by the original callback.
            $GLOBALS['unlinkFails'] = false;
            if ($GLOBALS['shutdown'] !== null) ($GLOBALS['shutdown'])();
            $rows[] = [$result, $caught === ($GLOBALS['faults'][$stage] ?? null),
                $beforeShutdown, $GLOBALS['present'], $GLOBALS['events']];
        }
    }
PHP));
    }

    /** A cleanup throwable takes finally precedence; the captured shutdown callback can still retry. */
    public function testCleanupThrowablesRetainPrecedenceAndShutdownRetry(): void
    {
        $this->assertSame(array_fill(0, 16, [true, true, true, true]),
            $this->pmssRunCaseRowsFixture($this->fixture(), ['cleanup', 'unlink'], <<<'PHP'
$phase = $case;
foreach ([null, 'signals', 'preallocate', 'after-yield'] as $stage) {
    foreach (caseKinds([$phase => 'cleanup fault']) as $type) {
        $cleanupFault = $GLOBALS['faults'][$phase];
        if ($stage !== null) $GLOBALS['faults'][$stage] = new \RuntimeException('original fault');
        $GLOBALS['replacement'] = $GLOBALS['unlinkFails'] = $GLOBALS['present'] = false;
        $GLOBALS['shutdown'] = null;
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\storageBenchmarkRunFileTests',
            ['/fixture', '/fixture/events.jsonl', 'stamp', 'label', 'id', '/dev/fixture', 'ext4', 500, 30]);
        $before = $GLOBALS['present'];
        $lastEvent = end($GLOBALS['events']);
        // Clear injected failures only after the caller has caught the cleanup fault.
        $GLOBALS['faults'] = []; $GLOBALS['events'] = [];
        ($GLOBALS['shutdown'])();
        $rows[] = [$result === null && $caught === $cleanupFault, $before,
            $lastEvent === $phase, !$GLOBALS['present'] && $GLOBALS['events'] === ['cleanup', 'unlink']];
    }
}
PHP));
    }

    /** A retained shutdown callback must reacquire ownership after each failed immediate removal. */
    public function testShutdownRetriesRecheckOwnershipAfterFailedRemoval(): void
    {
        $this->assertSame(array_fill(0, 36, [true, true, true, true]),
            $this->pmssRunCaseRowsFixture($this->fixture(), [null, 'signals', 'preallocate', 'after-yield'], <<<'PHP'
$stage = $case;
foreach ([null, new \RuntimeException('cleanup fault'), new \Error('cleanup fault')] as $cleanupFault) {
    foreach (['owned', 'replacement', 'missing'] as $state) {
        $primary = $stage === null ? null : new \RuntimeException('benchmark fault');
        $GLOBALS['faults'] = ['unlink' => $cleanupFault];
        if ($stage !== null) $GLOBALS['faults'][$stage] = $primary;
        $GLOBALS['replacement'] = $GLOBALS['present'] = false;
        $GLOBALS['unlinkFails'] = true; $GLOBALS['shutdown'] = null;
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\storageBenchmarkRunFileTests',
            ['/fixture', '/fixture/events.jsonl', 'stamp', 'label', 'id', '/dev/fixture', 'ext4', 500, 30]);
        $reserved = $GLOBALS['present'];
        // Change the observed inode only after immediate cleanup; exercise the same callback twice.
        $GLOBALS['faults'] = $GLOBALS['events'] = []; $GLOBALS['unlinkFails'] = false;
        $GLOBALS['replacement'] = $state === 'replacement'; $GLOBALS['present'] = $state !== 'missing';
        ($GLOBALS['shutdown'])(); ($GLOBALS['shutdown'])();
        $rows[] = [$result === ($stage === null && $cleanupFault === null ? [['ready', 1, 2, 3, 4, 5, 6]] : null),
            $caught === ($cleanupFault ?? $primary), $reserved,
            $GLOBALS['present'] === ($state === 'replacement')
                && $GLOBALS['events'] === ($state === 'owned' ? ['cleanup', 'unlink', 'cleanup'] : ['cleanup', 'cleanup'])];
    }
}
PHP));
    }

    /** Intercept scripts/lib/storageBenchmark/file.php allocation, signals, jobs and removal in memory. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('BenchmarkFileCleanupFixture', 'scripts/lib/runtime/filesystem.php', <<<'PHP'
function storageBenchmarkRequireCommandField($command, $label, $digits) { return observe('free', 1000); }
function random_bytes($length) { return observe('random', str_repeat('a', $length)); }
function fopen($path, $mode) {
    observe('reserve');
    $GLOBALS['present'] = true;
    return \pmssTestingMemoryStreamCreate();
}
function fstat($handle) { return ['dev' => 7, 'ino' => 19]; }
function clearstatcache($clear, $path) { observe('cleanup'); }
function lstat($path) {
    return $GLOBALS['present'] ? ['dev' => 7, 'ino' => $GLOBALS['replacement'] ? 20 : 19] : false;
}
function unlink($path) {
    if (!observe('unlink', !$GLOBALS['unlinkFails'])) return false;
    $GLOBALS['present'] = false;
    return true;
}
// Capture shutdown callbacks so the child cannot delete a real path at process exit.
function register_shutdown_function($callback) { observe('register'); $GLOBALS['shutdown'] = $callback; }
// Exercise signal setup even without pcntl, without installing native handlers in the child.
function function_exists($name) { return in_array($name, ['pcntl_signal', 'pcntl_async_signals'], true) || \function_exists($name); }
function pcntl_async_signals($async) { return observe('signals', false); }
function pcntl_signal($signal, $handler) { return true; }
function pmssCommandPath($name) { return observe('lookup', '/fixture/fallocate'); }
function runCommand($command) { return observe('preallocate', 0); }
function storageBenchmarkFileJobs($runtime) { return observe('catalog', []); }
function storageBenchmarkEntryBase($stamp, $label, $id) { return observe('base', []); }
function storageBenchmarkFioJobsRun(...$arguments) {
    observe('jobs');
    yield 'failed' => ['ok' => false];
    yield 'ready' => ['ok' => true, 'result' => array_combine(
        ['read_bw_MBps', 'write_bw_MBps', 'read_iops', 'write_iops', 'read_p95_ms', 'write_p95_ms'],
        [1, 2, 3, 4, 5, 6])];
    observe('after-yield');
}
PHP
            , ['caseKinds', 'observe'], ['../storageBenchmark/file.php']);
    }
}
