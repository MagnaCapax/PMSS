<?php
/** Verify command-pipe deadline observations without real clocks, child processes or host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/RuntimeCommandPipeTestCase.php';

class RuntimeCommandPipeClockSafetyTest extends RuntimeCommandPipeTestCase
{
    private const PREFIX = [['eof', 1], ['eof', 2], 'select', ['read', 1], ['read', 2]];

    public function testNonfiniteOriginsFailBeforeAnyPipeObservation(): void
    {
        $this->assertSame(array_fill(0, 3, [['stdout' => '', 'stderr' => 'stream failed', 'timed_out' => false],
            true, 2, [], '', '']), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([INF, -INF, NAN] as $start) $rows[] = clockObserve($start, 100.0);
echo json_encode($rows);
PHP));
    }

    public function testMalformedClockResultsRetainBytesMirroringAndBorrowedStreams(): void
    {
        // Include conversion traps and caller-owned resources without letting them enter arithmetic.
        $this->assertSame([[160, []], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('100', static function ($containers, $stream) {
    $count = 0; $failures = [];
    foreach (array_merge([null, false, true, 0, 100, -1, INF, -INF, NAN, '', '100'], $containers) as $now)
    foreach ([0, 3] as $limit) foreach ([false, true] as $mirror) foreach (['', 'stream failed'] as $diagnostic) {
        $out = "out\0bytes\n"; $err = "err\0bytes\n";
        $stdout = $limit > 0 ? substr($out, -$limit) : $out;
        $stderr = $limit > 0 ? substr($err, -$limit) : $err;
        if ($diagnostic !== '') $stderr .= "\n".$diagnostic;
        $expected = [['stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => false], true, 2,
            [['eof', 1], ['eof', 2], 'select', ['read', 1], ['read', 2], 'clock'],
            $mirror ? $out : '', $mirror ? $err : ''];
        if (clockObserve(100.0, $now, 10, $limit, $mirror, $diagnostic) !== $expected
            || !is_resource($stream) || ftell($stream) !== 0) $failures[] = [gettype($now), $limit, $mirror, $diagnostic];
        ++$count;
    }
    return [$count, $failures];
}));
PHP));
    }

    public function testFiniteClocksRetainStrictDeadlineAndBackwardClockComparisons(): void
    {
        $expected = [];
        foreach ([99.0, 100.0, 110.0, 110.5] as $now) {
            $timedOut = $now > 110.0;
            $events = array_merge(self::PREFIX, ['clock'], $timedOut ? [] : [['eof', 1], ['eof', 2]]);
            $expected[] = [['stdout' => "out\0bytes\n", 'stderr' => "err\0bytes\n", 'timed_out' => $timedOut],
                true, 2, $events, '', ''];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([99.0, 100.0, 110.0, 110.5] as $now) $rows[] = clockObserve(100.0, $now);
echo json_encode($rows);
PHP));
    }

    public function testUnboundedCaptureLeavesTheClockUnused(): void
    {
        $expected = [['stdout' => "out\0bytes\n", 'stderr' => "err\0bytes\n", 'timed_out' => false],
            true, 2, array_merge(self::PREFIX, [['eof', 1], ['eof', 2]]), '', ''];
        $this->assertSame(array_fill(0, 8, $expected), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([0, -1] as $timeout) foreach ([100.0, INF, -INF, NAN] as $start) {
    $rows[] = clockObserve($start, null, $timeout);
}
echo json_encode($rows);
PHP));
    }

    public function testClockThrowablesPropagateUnchangedWithoutClosingBorrowedStreams(): void
    {
        $expected = [null, true, 2, array_merge(self::PREFIX, ['clock']), "out\0bytes\n", "err\0bytes\n"];
        $this->assertSame([$expected, $expected], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('clock fault'), new \Error('clock fault')] as $fault) {
    $rows[] = clockObserve(100.0, 100.0, 10, 0, true, 'stream failed', $fault);
}
echo json_encode($rows);
PHP));
    }

    /** Inline scripts/lib/runtime/commandPipes.php beside memory-only acquisition and clock shims. */
    private function fixture(): string
    {
        return $this->pmssCommandPipeFixture('CommandPipeClockFixture', <<<'PHP'
function feof($stream) { observe(['eof', array_search($stream, $GLOBALS['pipes'], true)], null, 'eof'); return $GLOBALS['done']; }
function stream_select(&$read, &$write, &$except, $seconds, $microseconds) {
    if (++$GLOBALS['polls'] > 1) throw new \RuntimeException('unexpected extra poll');
    return observe('select', 2);
}
function fread($stream, $length) {
    $slot = array_search($stream, $GLOBALS['pipes'], true); $GLOBALS['done'] = true;
    return observe(['read', $slot], $slot === 1 ? "out\0bytes\n" : "err\0bytes\n", 'read');
}
function microtime($asFloat) {
    observe('clock');
    if ($GLOBALS['clockFault'] !== null) throw $GLOBALS['clockFault'];
    return $GLOBALS['now'];
}
function clockObserve($start, $now, $timeout = 10, $limit = 0, $mirror = false, $diagnostic = 'stream failed', $fault = null) {
    $GLOBALS['events'] = $GLOBALS['faults'] = []; $GLOBALS['done'] = false; $GLOBALS['polls'] = 0;
    $GLOBALS['now'] = $now; $GLOBALS['clockFault'] = $fault; $GLOBALS['mirroredError'] = '';
    $pipes = $GLOBALS['pipes'] = [1 => \pmssTestingMemoryStreamCreate(), 2 => \pmssTestingMemoryStreamCreate()];
    [[$result, $caught], $mirrored] = \pmssTestingStdoutCapture('pmssTestingOperationCapture',
        [__NAMESPACE__.'\\pmssCommandOutputPipesDrain', [$pipes, $timeout, $start, $limit, $mirror, $diagnostic]]);
    $live = \pmssTestingStreamLeaksClose($pipes);
    return [$result, $caught === $fault, $live, $GLOBALS['events'], $mirrored, $GLOBALS['mirroredError']];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
        );
    }
}
