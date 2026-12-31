<?php
/** Verify console-mirror failures in runtime/commandPipes.php with intercepted output and memory pipes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

final class RuntimeCommandMirrorSafetyTest extends LibraryFixtureTestCase
{
    /** Coercion and tail limits cannot turn failed completion into successful collection. */
    public function testMalformedWriteAndFlushResultsRetainCaptureWithoutAnotherPoll(): void
    {
        $this->assertSame([], $this->mirrorObservations(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, null, true, 0, -1, 3, 5, '4', 4.0, [], new \stdClass()] as $value) {
    foreach ([0, 2] as $limit) foreach (['', 'stream failed'] as $diagnostic) {
        if (!check(2, 'write', $value, false, null, true, true, $limit, $diagnostic)) $rows[] = 'write';
    }
}
foreach ([false, null, 0, 1, '1', 1.0, [], new \stdClass()] as $value) foreach ([1, 2] as $slot) {
    foreach ([0, 2] as $limit) foreach (['', 'stream failed'] as $diagnostic) {
        if (!check($slot, 'flush', $value, false, null, true, true, $limit, $diagnostic)) $rows[] = 'flush';
    }
}
PHP)));
    }

    /** Cover retirement before output, between output and flush, and during flush. */
    public function testRetiredSinksStopBeforeFurtherOutputOrFlush(): void
    {
        $this->assertSame([], $this->mirrorObservations(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[1, 'before'], [2, 'before'], [1, 'echo'], [2, 'write'], [1, 'flush'], [2, 'flush']] as [$slot, $phase]) {
    if (!check($slot, $phase, true, true, null, true)) $rows[] = [$slot, $phase];
}
PHP)));
    }

    /** Stdout keeps echo buffering while stderr uses its own write sink. */
    public function testNativeSuccessPreservesBinaryBytesTailLimitsAndSinkSelection(): void
    {
        $this->assertSame([], $this->mirrorObservations(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([1, 2] as $slot) foreach ([0, 2] as $limit) foreach (['', 'stream failed'] as $diagnostic) {
    if (!check($slot, 'none', true, false, null, false, true, $limit, $diagnostic)) $rows[] = [$slot, $limit];
}
PHP)));
    }

    /** A thrown observation keeps its identity and cannot transfer pipe ownership. */
    public function testWriteAndFlushThrowablesKeepTheirIdentityAndBorrowedPipes(): void
    {
        $this->assertSame([], $this->mirrorObservations(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[2, 'write'], [1, 'flush'], [2, 'flush']] as [$slot, $phase]) {
    foreach (\pmssTestingFaults('mirror fault') as $fault) {
        if (!check($slot, $phase, true, false, $fault, false)) $rows[] = [$slot, $phase];
    }
}
PHP)));
    }

    /** Ordinary collection must not depend on console availability when mirroring is disabled. */
    public function testDisabledMirroringIgnoresUnavailableSinks(): void
    {
        $this->assertSame([true, true], $this->mirrorObservations(
            'echo json_encode([check(1, "before", false, true, null, false, false),'
            .'check(2, "before", false, true, null, false, false)]);'));
    }

    /** Intercept only console operations; real stream probes protect caller-owned memory pipes. */
    private function mirrorObservations(string $script): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('CommandMirrorFixture', 'scripts/lib/runtime/commandPipes.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function pmssStreamHandleIsOpen($handle) {
    // Virtual retirement leaves the test process's real standard streams untouched.
    return ($handle === STDOUT || $handle === STDERR) ? $GLOBALS['sinkLive'] : \pmssStreamHandleIsOpen($handle);
}
function feof($stream) { \stream_get_meta_data($stream); return $GLOBALS['polls'] > 0; }
function stream_select(&$read, &$write, &$except, $seconds, $microseconds) {
    ++$GLOBALS['polls']; $read = [$GLOBALS['pipes'][$GLOBALS['slot']]]; return 1;
}
function fread($stream, $length) { return "x\0yz"; }
function observation($phase, $native) {
    // Any operation after retirement is a fixture failure, independent of its reported status.
    if (!$GLOBALS['sinkLive']) throw new \RuntimeException('stale sink operation');
    $GLOBALS['events'][] = $phase;
    if ($GLOBALS['phase'] !== $phase) return $native;
    if ($GLOBALS['retire']) $GLOBALS['sinkLive'] = false;
    if ($GLOBALS['fault'] !== null) throw $GLOBALS['fault'];
    return $GLOBALS['retire'] ? $native : $GLOBALS['value'];
}
function fwrite($sink, $chunk) {
    if ($sink !== STDERR) throw new \RuntimeException('wrong stderr sink');
    $GLOBALS['mirroredError'] .= $chunk;
    return observation('write', strlen($chunk));
}
function fflush($sink) {
    if ($sink !== ($GLOBALS['slot'] === 1 ? STDOUT : STDERR)) throw new \RuntimeException('wrong flush sink');
    return observation('flush', true);
}
function check($slot, $phase, $value, $retire, $fault, $failed, $mirror = true, $limit = 0, $diagnostic = 'stream failed') {
    $GLOBALS['slot'] = $slot; $GLOBALS['phase'] = $phase; $GLOBALS['value'] = $value;
    $GLOBALS['retire'] = $retire; $GLOBALS['fault'] = $fault; $GLOBALS['sinkLive'] = $phase !== 'before';
    $GLOBALS['polls'] = 0; $GLOBALS['events'] = []; $GLOBALS['mirroredError'] = ''; $mirroredOut = '';
    $pipes = $GLOBALS['pipes'] = [1 => \pmssTestingMemoryStreamCreate(), 2 => \pmssTestingMemoryStreamCreate()];
    // A one-byte threshold lets the stdout callback retire its sink during the actual echo.
    ob_start(static function ($chunk) use (&$mirroredOut) {
        $mirroredOut .= $chunk;
        if ($chunk !== '') observation('echo', true);
        return '';
    }, 1);
    try {
        [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssCommandOutputPipesDrain',
            [$pipes, 0, 0.0, $limit, $mirror, $diagnostic]);
    } finally { ob_end_clean(); }
    try {
        // Full binary bytes reach the mirror even when only a tail is retained in the capture.
        $text = $limit > 0 ? substr("x\0yz", -$limit) : "x\0yz";
        $expected = ['stdout' => $slot === 1 ? $text : '', 'stderr' => $slot === 2 ? $text : '', 'timed_out' => false];
        if ($failed && $diagnostic !== '') $expected['stderr'] .= ($slot === 2 ? "\n" : '').$diagnostic;
        $events = !$mirror || $phase === 'before' ? [] : [$slot === 1 ? 'echo' : 'write'];
        if ($mirror && $phase !== 'before' && !($phase === 'write' || $phase === 'echo')) $events[] = 'flush';
        return $caught === $fault && $result === ($fault === null ? $expected : null)
            && $mirroredOut === ($mirror && $slot === 1 && $phase !== 'before' ? "x\0yz" : '')
            && $GLOBALS['mirroredError'] === ($mirror && $slot === 2 && $phase !== 'before' ? "x\0yz" : '')
            && $GLOBALS['events'] === $events && $GLOBALS['polls'] === 1
            && is_resource($pipes[1]) && is_resource($pipes[2]);
    } finally { \pmssTestingStreamLeaksClose($pipes); } // Only the fixture closes borrowed survivors.
}
PHP).$script);
    }
}
