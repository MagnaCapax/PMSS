<?php
/** Verify benchmark consumer lifetime cannot start or publish unrequested fio jobs. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class StorageBenchmarkJobLifetimeSafetyTest extends InputObservationTestCase
{
    public function testUnstartedAndEmptySequencesNeverAcquireOrPublishJobs(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['events'] = [];
$sequence = sequence();
$unstarted = $GLOBALS['events'] === [];
unset($sequence);
// Even explicit consumption of an empty catalog must remain inert.
$empty = iterator_to_array(sequence([]));
echo json_encode([$unstarted && $empty === [] && $GLOBALS['events'] === []]);
PHP));
    }

    public function testSuspendedResultsAreStableAndResumptionRunsEachJobOnce(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
foreach (responses() as $response) {
    $GLOBALS['events'] = [];
    $sequence = sequence();
    foreach (['first', 'second', 'third'] as $index => $name) {
        if ($index !== 0) $sequence->next();
        // Repeated inspection must neither re-run the current probe nor advance to another.
        foreach (range(1, 3) as $inspection) {
            $valid = $sequence->valid() && $sequence->key() === $name
                && $sequence->current() === $response && $valid;
        }
        $valid = $GLOBALS['events'] === expected(array_slice(['first', 'second', 'third'], 0, $index + 1)) && $valid;
    }
    $sequence->next();
    $valid = !$sequence->valid() && $sequence->getReturn() === null
        && $GLOBALS['events'] === expected(['first', 'second', 'third']) && $valid;
}
PHP)));
    }

    public function testEarlyBreakAndDestructionLeaveLaterJobsUnstarted(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
foreach (responses() as $response) foreach (['first', 'second'] as $stop) {
    $GLOBALS['events'] = [];
    $sequence = sequence();
    $seen = [];
    foreach ($sequence as $name => $result) {
        $seen[$name] = $result;
        if ($name === $stop) break;
    }
    unset($sequence);
    $names = $stop === 'first' ? ['first'] : ['first', 'second'];
    $valid = $seen === array_fill_keys($names, $response) && $GLOBALS['events'] === expected($names) && $valid;
}
PHP)));
    }

    public function testConsumerThrowablesKeepIdentityAndStopLaterJobs(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
foreach (responses() as $response) foreach (['first', 'second'] as $stop) {
    foreach ([new \RuntimeException('consumer fault'), new \Error('consumer fault')] as $failure) {
        [$result, $caught, $events] = operationCaptureObserve(static function () use ($stop, $failure) {
            foreach (sequence() as $name => $result) {
                if ($name === $stop) throw $failure;
            }
        });
        $valid = $result === null && $caught === $failure
            && $events === expected($stop === 'first' ? ['first'] : ['first', 'second']) && $valid;
    }
}
PHP)));
    }

    public function testInjectedThrowablesCloseSuspendedSequencesWithoutLaterJobs(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingBooleanChecksSource(<<<'PHP'
foreach (responses() as $response) foreach ([false, true] as $advance) {
    foreach ([new \RuntimeException('suspended fault'), new \Error('suspended fault')] as $failure) {
        $GLOBALS['events'] = [];
        $sequence = sequence();
        $sequence->current();
        if ($advance) $sequence->next();
        // Capture without resetting the trace: retain the already-published prefix.
        try { $sequence->throw($failure); $caught = null; } catch (\Throwable $caught) {}
        $valid = $caught === $failure && !$sequence->valid()
            && $GLOBALS['events'] === expected($advance ? ['first', 'second'] : ['first']) && $valid;
    }
}
PHP)));
    }

    /** Producer faults close the generator; clearing a fault must never restart or republish a job. */
    public function testProducerFaultsCloseSequencesWithoutRestartingCompletedJobs(): void
    {
        $this->assertSame(array_fill(0, 24, [true, true, true, true]),
            $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
$names = ['first', 'second', 'third'];
foreach (responses() as $response) foreach ($names as $index => $stop) {
    foreach (['run', 'append'] as $phase) {
        foreach ([new \RuntimeException('producer fault'), new \Error('producer fault')] as $failure) {
            $GLOBALS['events'] = []; $GLOBALS['faults'] = [$phase.':'.$stop => $failure];
            $sequence = sequence(); $seen = [];
            try {
                foreach ($sequence as $name => $result) $seen[$name] = $result;
                $caught = null;
            } catch (\Throwable $caught) {}
            $prefix = array_slice($names, 0, $index);
            $events = expected($prefix); $events[] = ['run', $stop];
            if ($phase === 'append') $events[] = ['append', $stop];
            $closed = !$sequence->valid() && $sequence->current() === null && $sequence->key() === null;
            // Resume and destroy the failed sequence after removing the injected cause.
            $GLOBALS['faults'] = []; $sequence->next(); unset($sequence);
            $rows[] = [$caught === $failure, $seen === array_fill_keys($prefix, $response),
                $closed, $GLOBALS['events'] === $events];
        }
    }
}
PHP)));
    }

    /** Exercise scripts/lib/storageBenchmark/jobs.php with intercepted execution and JSONL publication. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('BenchmarkJobLifetimeFixture', 'scripts/lib/storageBenchmark/jobs.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';'.<<<'PHP'
function storageBenchmarkAppendJsonLine($path, $entry) { observe(['append', $entry['test']], null, 'append:'.$entry['test']); }
function responses() { return [['ok' => true, 'result' => []], ['ok' => false, 'error' => 'fixture failure']]; }
function sequence($names = ['first', 'second', 'third']) {
    return storageBenchmarkFioJobsRun('/fixture/log', '/fixture/data', 4096, 3,
        array_map(static function ($name) { return ['name' => $name, 'rw' => 'read']; }, $names),
        [], [], 'unknown', static function ($path, $size, $runtime, $job) {
            return observe(['run', $job['name']], $GLOBALS['response'], 'run:'.$job['name']);
        });
}
function expected($names) {
    $events = [];
    foreach ($names as $name) array_push($events, ['run', $name], ['append', $name]);
    return $events;
}
PHP
            , ['observe', 'operationCaptureObserve', 'warningsThrow']);
    }
}
