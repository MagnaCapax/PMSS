<?php
/** Verify retained benchmark cleanup callbacks stay bound to each run's reserved inode. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/runtime.php';
require_once dirname(__DIR__, 2).'/storageBenchmark/file.php';

class StorageBenchmarkCleanupIsolationSafetyTest extends FunctionObservationTestCase
{
    /** Failed or throwing immediate cleanup leaves independent reservations for either retry order. */
    public function testSuccessiveRunsKeepTheirOwnReservationsAndFaults(): void
    {
        // Seven immediate/retry cleanup outcomes and three job outcomes per run, in both orders.
        $this->assertSame(array_fill(0, 6174, [true, true, true, true]),
            $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
$cleanups = [[null, null]];
foreach (['clear', 'stat', 'unlink'] as $phase) {
    foreach ([new \RuntimeException('cleanup fault'), new \Error('cleanup fault')] as $failure) {
        $cleanups[] = [$phase, $failure];
    }
}
foreach ($cleanups as [$firstPhase, $firstCleanup])
foreach ($cleanups as [$secondPhase, $secondCleanup])
foreach ($cleanups as [$retryPhase, $retryFault])
foreach ([[0, 1], [1, 0]] as $order) {
    foreach ([null, new \RuntimeException('first fault'), new \Error('first fault')] as $first) {
        foreach ([null, new \RuntimeException('second fault'), new \Error('second fault')] as $second) {
            resetFixture(); $outcomes = [];
            foreach (['a' => [$first, $firstPhase, $firstCleanup], 'b' => [$second, $secondPhase, $secondCleanup]]
                as $entropy => [$failure, $phase, $cleanupFault]) {
                $GLOBALS['entropy'] = $entropy; $GLOBALS['jobFault'] = $failure;
                $GLOBALS['faults'] = $cleanupFault === null ? [] : [$phase => $cleanupFault];
                [$result, $caught] = runObserve();
                // Each run keeps its own finally precedence before either retained callback is retried.
                $expectedFault = $cleanupFault ?? $failure;
                $outcomes[] = $result === ($expectedFault === null ? [] : null) && $caught === $expectedFault;
            }
            $paths = array_keys($GLOBALS['files']);
            $retained = count($paths) === 2 && count($GLOBALS['callbacks']) === 2;
            $retrySafe = true;
            if ($retryFault !== null) {
                // A failed retained callback owns neither removal nor the other run's reservation.
                $reserved = $GLOBALS['files']; $GLOBALS['removed'] = true; $GLOBALS['faults'] = [$retryPhase => $retryFault];
                [$retryResult, $retryCaught, $retryEvents] = operationCaptureObserve($GLOBALS['callbacks'][$order[0]]);
                $retrySafe = $retryResult === null && $retryCaught === $retryFault && $GLOBALS['files'] === $reserved
                    && $retryEvents === array_slice(cleanupEvents($paths[$order[0]], true), 0,
                        ['clear' => 1, 'stat' => 2, 'unlink' => 3][$retryPhase]);
            }
            $GLOBALS['removed'] = true; $GLOBALS['faults'] = $GLOBALS['events'] = [];
            foreach (array_merge($order, $order) as $index) ($GLOBALS['callbacks'][$index])();
            $rows[] = [$outcomes === [true, true], $retained, $retrySafe,
                $GLOBALS['files'] === [] && $GLOBALS['events'] === array_merge(
                    cleanupEvents($paths[$order[0]], true), cleanupEvents($paths[$order[1]], true),
                    cleanupEvents($paths[$order[0]], false), cleanupEvents($paths[$order[1]], false))];
        }
    }
}
PHP)));
    }

    /** A later reservation at the same name must survive every invocation of the old callback. */
    public function testReusedPathCannotBeRemovedByAnEarlierRunCallback(): void
    {
        $this->assertSame(array_fill(0, 9, [true, true, true]),
            $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
foreach ([null, new \RuntimeException('first fault'), new \Error('first fault')] as $first) {
    foreach ([null, new \RuntimeException('second fault'), new \Error('second fault')] as $second) {
        resetFixture(); $GLOBALS['removed'] = true; $GLOBALS['jobFault'] = $first;
        [$initial, $initialFault] = runObserve();
        $GLOBALS['removed'] = false; $GLOBALS['jobFault'] = $second;
        [$later, $laterFault] = runObserve();
        $reserved = $GLOBALS['files']; $path = key($reserved);
        $GLOBALS['removed'] = true; $GLOBALS['events'] = [];
        ($GLOBALS['callbacks'][0])(); ($GLOBALS['callbacks'][0])();
        $untouched = $GLOBALS['files'] === $reserved
            && $GLOBALS['events'] === array_merge(cleanupEvents($path, false), cleanupEvents($path, false));
        ($GLOBALS['callbacks'][1])(); ($GLOBALS['callbacks'][0])();
        $rows[] = [$initial === ($first === null ? [] : null) && $initialFault === $first
            && $later === ($second === null ? [] : null) && $laterFault === $second, $untouched,
            $GLOBALS['files'] === [] && $GLOBALS['events'] === array_merge(
                cleanupEvents($path, false), cleanupEvents($path, false),
                cleanupEvents($path, true), cleanupEvents($path, false))];
    }
}
PHP)));
    }

    /** Replacement of either run's inode must not prevent release of the other run's reservation. */
    public function testReplacementIsolationSurvivesEitherShutdownOrder(): void
    {
        $this->assertSame(array_fill(0, 8, [true, true]),
            $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
foreach ([[0, 1], [1, 0]] as $order) foreach ([0, 1] as $replaced) foreach (['dev', 'ino'] as $field) {
    resetFixture(); runObserve(); $GLOBALS['entropy'] = 'b'; runObserve();
    $paths = array_keys($GLOBALS['files']); $path = $paths[$replaced];
    $GLOBALS['files'][$path][$field]++;
    $replacement = [$path => $GLOBALS['files'][$path]];
    $GLOBALS['removed'] = true; $GLOBALS['events'] = [];
    foreach (array_merge($order, $order) as $index) ($GLOBALS['callbacks'][$index])();
    $rows[] = [$GLOBALS['files'] === $replacement, $GLOBALS['events'] === array_merge(
        cleanupEvents($paths[$order[0]], $order[0] !== $replaced),
        cleanupEvents($paths[$order[1]], $order[1] !== $replaced),
        cleanupEvents($paths[$order[0]], false), cleanupEvents($paths[$order[1]], false))];
}
PHP)));
    }

    /** Exercise scripts/lib/storageBenchmark/file.php with per-path inode state and captured callbacks. */
    private function fixture(): string
    {
        return $this->pmssObservationFunctionsFixture('BenchmarkCleanupIsolationFixture', [
            'pmssFilesystemPathHasNulByte', 'pmssFilesystemStatSameInode', 'pmssFilesystemStatHasIdentity',
            'storageBenchmarkFileCleanup', 'storageBenchmarkRunFileTests',
        ], <<<'PHP'
function storageBenchmarkRequireCommandField(...$args) { return '1000'; }
function random_bytes($length) { return str_repeat($GLOBALS['entropy'], $length); }
function storageBenchmarkFileReserve($path) { return $GLOBALS['files'][$path] = ['dev' => 7, 'ino' => ++$GLOBALS['nextIno']]; }
function register_shutdown_function($callback) { $GLOBALS['callbacks'][] = $callback; }
function storageBenchmarkSignalExitInstall() {}
function pmssCommandPath($name) { return ''; }
function storageBenchmarkFileJobs($runtime) { return []; }
function storageBenchmarkEntryBase(...$args) { return []; }
function storageBenchmarkFioJobsRun(...$args) {
    if ($GLOBALS['jobFault'] !== null) throw $GLOBALS['jobFault'];
    yield from [];
}
function clearstatcache($clear, $path) { observe(['clear', $path], null, 'clear'); }
function lstat($path) { return observe(['stat', $path], $GLOBALS['files'][$path] ?? false, 'stat'); }
function unlink($path) {
    observe(['unlink', $path], null, 'unlink');
    if (!$GLOBALS['removed']) return false;
    unset($GLOBALS['files'][$path]); return true;
}
function resetFixture() {
    $GLOBALS['files'] = $GLOBALS['callbacks'] = $GLOBALS['faults'] = [];
    $GLOBALS['entropy'] = 'a'; $GLOBALS['nextIno'] = 19;
    $GLOBALS['removed'] = false; $GLOBALS['jobFault'] = null;
}
function runObserve() {
    return operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkRunFileTests',
        ['/fixture', '/fixture/log', 'stamp', 'label', 'id', '/dev/fixture', 'ext4', 500, 30]);
}
function cleanupEvents($path, $removed) {
    return array_merge([['clear', $path], ['stat', $path]], $removed ? [['unlink', $path]] : []);
}
PHP
            , ['observe', 'operationCaptureObserve']);
    }
}
