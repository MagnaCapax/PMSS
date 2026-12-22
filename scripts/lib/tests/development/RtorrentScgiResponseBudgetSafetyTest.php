<?php
/** Verify SCGI response budgets and socket cleanup using memory streams and a scripted clock. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/streamFixture.php';

class RtorrentScgiResponseBudgetSafetyTest extends InputObservationTestCase
{
    public function testResponseCapAcceptsOneMebibyteAndRejectsAnAdditionalByte(): void
    {
        $this->assertSame([
            [[0, true], true, 0, [0, 0, 1, 1]],
            [[1048575, true], true, 0, [256, 256, 257, 1]],
            [[1048576, true], true, 0, [256, 256, 257, 1]],
            [false, true, 0, [257, 256, 257, 1]],
            [false, true, 0, [257, 256, 257, 1]],
        ], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([0, 1048575, 1048576, 1048577, 1052672] as $size) {
    // Binary bytes cross read boundaries; accepted replies must retain every byte.
    $body = substr(str_repeat("x\0", 526336), 0, $size);
    $rows[] = responseObserve($size === 0 ? [] : str_split($body, 4096), [], 1);
}
PHP
        )));
    }

    public function testWholeResponseDeadlineIsStrictAndUsesTheRequestedTimeout(): void
    {
        $this->assertSame([
            [[3, true], true, 0, [2, 2, 3, 1]],
            [[3, true], true, 0, [2, 2, 3, 1]],
            [false, true, 0, [2, 1, 3, 1]],
            [false, true, 0, [1, 0, 2, 1]],
            [[3, true], true, 0, [2, 2, 3, 1]],
            [false, true, 0, [2, 1, 3, 1]],
        ], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([
    [1, [100.0, 102.0, 102.5]], [1, [100.0, 102.5, 103.0]],
    [1, [100.0, 103.0, 103.25]], [1, [100.0, 103.25]],
    [7, [100.0, 120.5, 121.0]], [7, [100.0, 121.0, 121.25]],
] as [$timeout, $ticks]) {
    // Per-read metadata stays healthy while total reply time can exceed its budget.
    $rows[] = responseObserve(['a', "\0b"], $ticks, $timeout);
}
PHP
        )));
    }

    public function testEmptyReadsCannotResetOrEvadeTheWholeResponseDeadline(): void
    {
        $this->assertSame([
            [false, true, 0, [1, 0, 2, 1]],
            [false, true, 0, [2, 1, 3, 1]],
            [[0, true], true, 0, [2, 2, 3, 1]],
        ], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[100.0, 103.25], [100.0, 103.0, 103.25], [100.0, 102.5, 103.0]] as $ticks) {
    $rows[] = responseObserve(['', ''], $ticks, 1);
}
PHP
        )));
    }

    public function testClockFaultsCloseTheSocketAndPreserveTheThrownObject(): void
    {
        $expected = [];
        foreach ([1, 2, 3] as $tick) {
            // The origin is sampled before reads; later faults follow one or two reads.
            array_push($expected, ...array_fill(0, 2, [null, true, 0,
                [$tick - 1, max(0, $tick - 2), $tick, 1]]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([1, 2, 3] as $tick) {
    foreach ([new \RuntimeException('clock fault'), new \Error('clock fault')] as $fault) {
        $rows[] = responseObserve(['a', "\0b"], [], 1, $fault, $tick);
    }
}
PHP
        )));
    }

    /** Intercept scripts/lib/rtorrent/scgi/transport.php boundaries without sockets, sleeps or host probes. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('ScgiResponseBudgetFixture', 'scripts/lib/rtorrent/scgi/transport.php', <<<'PHP'
function file_exists($path) { return true; }
function filetype($path) { return 'socket'; }
function fsockopen($endpoint, $port, &$errno, &$errstr, $timeout) {
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate();
}
function stream_set_timeout($handle, $timeout) { return true; }
function fwrite($handle, $request) { return strlen($request); }
function feof($handle) { return $GLOBALS['chunks'] === []; }
function fread($handle, $length) {
    ++$GLOBALS['counts'][0];
    $chunk = array_shift($GLOBALS['chunks']);
    if (strlen($chunk) > $length) throw new \RuntimeException('fixture chunk exceeds requested length');
    return $chunk;
}
function stream_get_meta_data($handle) { ++$GLOBALS['counts'][1]; return ['timed_out' => false]; }
function microtime($asFloat) {
    $tick = ++$GLOBALS['counts'][2];
    if ($tick === $GLOBALS['faultTick']) throw $GLOBALS['clockFault'];
    return $GLOBALS['ticks'] === [] ? 100.0 : array_shift($GLOBALS['ticks']);
}
function responseObserve($chunks, $ticks, $timeout, $fault = null, $faultTick = 0) {
    $body = implode('', $chunks);
    $GLOBALS['chunks'] = $chunks; $GLOBALS['ticks'] = $ticks;
    $GLOBALS['clockFault'] = $fault; $GLOBALS['faultTick'] = $faultTick;
    $GLOBALS['events'] = $GLOBALS['handles'] = []; $GLOBALS['counts'] = [0, 0, 0, 0];
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\rtorrentScgiSend',
        $GLOBALS['handles'], ['/fixture/scgi.socket', "request\0bytes", $timeout]);
    // Compact output still compares the complete binary response and checks leaks before cleanup.
    return [is_string($result) ? [strlen($result), $result === $body] : $result,
        $caught === $fault, $live, $GLOBALS['counts']];
}
PHP
            .\pmssTestingMemoryStreamCloseSource('null', 'true', '"close"', '++$GLOBALS["counts"][3];'));
    }
}
