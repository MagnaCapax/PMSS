<?php
/** Verify SCGI cleanup results and fault precedence without opening host sockets. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class RtorrentScgiCleanupSafetyTest extends InputObservationTestCase
{
    public function testEveryReturnPathClosesOnceAndRetainsCleanupFaultIdentity(): void
    {
        $prefix = ['exists', 'type', 'open', 'timeout', 'write', 'clock'];
        $read = array_merge($prefix, ['eof', 'read']);
        $cases = $expected = [];
        // A false close result is ignored; a thrown close fault supersedes the pending return.
        foreach ([
            ['timeout-false', false, array_slice($prefix, 0, 4)],
            ['write-false', false, array_slice($prefix, 0, 5)],
            ['short-write', false, array_slice($prefix, 0, 5)],
            ['zero-write', false, array_slice($prefix, 0, 5)],
            ['read-false', '', $read],
            ['partial-read-false', 'raw', array_merge($read, ['clock', 'meta', 'eof', 'read'])],
            ['timed-out', false, array_merge($read, ['clock', 'meta'])],
            ['empty', '', array_merge($prefix, ['eof'])],
            ['empty-chunk', '', array_merge($read, ['clock', 'meta', 'eof'])],
            ['success', "raw\0", array_merge($read, ['clock', 'meta', 'eof'])],
            ['cap', false, $read],
            ['deadline', false, array_merge($read, ['clock'])],
        ] as [$case, $result, $events]) {
            foreach ([true, false, 'RuntimeException', 'Error'] as $close) {
                $cases[] = [$case, null, null, $close];
                $expected[] = [is_string($close) ? null : $result, true, 0, array_merge($events, ['close'])];
            }
        }
        $this->assertSame($expected, $this->runCases($cases));
    }

    public function testCleanupFaultPrecedenceAcrossBothIoThrowableFamilies(): void
    {
        $steps = ['exists', 'type', 'open', 'timeout', 'write', 'clock', 'eof', 'read', 'clock', 'meta'];
        $cases = $expected = [];
        foreach (['timeout' => 3, 'write' => 4, 'clock' => 5, 'eof' => 6, 'read' => 7, 'meta' => 9] as $phase => $index) {
            foreach (['RuntimeException', 'Error'] as $kind) {
                foreach ([true, false, 'RuntimeException', 'Error'] as $close) {
                    $cases[] = ['success', $phase, $kind, $close];
                    $expected[] = [null, true, 0, array_merge(array_slice($steps, 0, $index + 1), ['close'])];
                }
            }
        }
        // Successful and false closure preserve the I/O object; throwing closure preserves its own object.
        $this->assertSame($expected, $this->runCases($cases));
    }

    public function testPreAcquisitionFailuresNeverAttemptSocketClosure(): void
    {
        $steps = ['exists', 'type', 'open'];
        $cases = $expected = [];
        foreach ($steps as $index => $phase) {
            foreach (['RuntimeException', 'Error'] as $kind) {
                $cases[] = ['success', $phase, $kind, 'Error'];
                $expected[] = [null, true, 0, array_slice($steps, 0, $index + 1)];
            }
        }
        foreach (['missing', 'regular', 'open-false'] as $index => $case) {
            $cases[] = [$case, null, null, 'Error'];
            $expected[] = [false, true, 0, array_slice($steps, 0, $index + 1)];
        }
        $this->assertSame($expected, $this->runCases($cases));
    }

    /** Intercept scripts/lib/rtorrent/scgi/transport.php I/O and clock; count leaks before fixture cleanup. */
    private function runCases(array $cases): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFixture('ScgiCleanupFixture',
            'scripts/lib/rtorrent/scgi/transport.php', <<<'PHP'
// A child-only cap keeps the overflow branch small; no production constants change.
define('RTORRENT_SCGI_MAX_RESPONSE_BYTES', 8);
function file_exists($path) { return observe('exists', $GLOBALS['case'] !== 'missing'); }
function filetype($path) { return observe('type', $GLOBALS['case'] === 'regular' ? 'file' : 'socket'); }
function fsockopen($endpoint, $port, &$errno, &$errstr, $timeout) {
    observe('open');
    if ($GLOBALS['case'] === 'open-false') return false;
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate();
}
function stream_set_timeout($handle, $timeout) { return observe('timeout', $GLOBALS['case'] !== 'timeout-false'); }
function fwrite($handle, $request) {
    observe('write');
    return ['write-false' => false, 'short-write' => 1, 'zero-write' => 0][$GLOBALS['case']] ?? strlen($request);
}
function microtime($asFloat) {
    observe('clock');
    return $GLOBALS['case'] === 'deadline' && $GLOBALS['reads'] > 0 ? 104.0 : 100.0;
}
function feof($handle) { return observe('eof', $GLOBALS['chunks'] === []); }
function fread($handle, $length) {
    observe('read');
    ++$GLOBALS['reads'];
    return array_shift($GLOBALS['chunks']);
}
function stream_get_meta_data($handle) { return observe('meta', ['timed_out' => $GLOBALS['case'] === 'timed-out']); }
function fclose($handle) { return releaseThenObserve('close', $handle, $GLOBALS['close']); }
PHP
            , ['observe', 'releaseThenObserve']).\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$case, $phase, $kind, $close] = $case;
    $GLOBALS['case'] = $case;
    $GLOBALS['events'] = $GLOBALS['handles'] = $GLOBALS['faults'] = [];
    $GLOBALS['close'] = $close;
    $GLOBALS['reads'] = 0;
    $GLOBALS['chunks'] = ['empty' => [], 'empty-chunk' => [''], 'read-false' => [false],
        'partial-read-false' => ['raw', false], 'cap' => ['123456789']][$case] ?? ["raw\0"];
    $expectedFault = null;
    if ($phase !== null) $GLOBALS['faults'][$phase] = $expectedFault = new $kind('I/O fault');
    if (is_string($close)) $GLOBALS['faults']['close'] = new $close('cleanup fault');
    // No acquired stream means no cleanup fault may displace the earlier fault or refusal.
    if (is_string($close) && !in_array($phase, ['exists', 'type', 'open'], true)
        && !in_array($case, ['missing', 'regular', 'open-false'], true)) $expectedFault = $GLOBALS['faults']['close'];
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\rtorrentScgiSend',
        $GLOBALS['handles'], ['/fixture/scgi.socket', "request\0bytes", 1]);
    $rows[] = [$result, $caught === $expectedFault, $live, $GLOBALS['events']];
PHP));
    }
}
