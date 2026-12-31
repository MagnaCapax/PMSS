<?php
/** Verify support/stream.php failure diagnostics and localFilesystem.php recovery with memory-only writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

final class SupportStreamWriteFailureSafetyTest extends CaseRowsTestCase
{
    /** A failed write can commit bytes; only a surviving stream permits timeout inspection. */
    public function testRefusedProgressKeepsContextBytesAndCallerOwnership(): void
    {
        $cases = $expected = [];
        foreach ([0, 1, 2] as $offset) foreach ([false, null, true, 0, -1, 4, '1'] as $count) {
            foreach ([false, true] as $retire) foreach ([false, true] as $timeout) {
                $counts = array_merge(array_fill(0, $offset, 1), [$count]);
                $cases[] = [$counts, $retire, null, $retire ? 'Error' : null, ['timed_out' => $timeout], "a\0b"];
                $events = array_slice([['write', "a\0b"], ['write', "\0b"], ['write', 'b']], 0, $offset + 1);
                $events[] = $retire ? 'retire' : 'metadata';
                $expected[] = $this->expected('Unable to write fixture output'.(!$retire && $timeout ? ' timed out' : '').'.',
                    $events, substr("a\0b", 0, $offset + 1), !$retire);
            }
        }
        $this->assertSame($expected, $this->observeCases($cases));
    }

    /** A write fault skips diagnostics; a diagnostic fault propagates without wrapper replacement. */
    public function testWriteAndMetadataFaultsKeepExactIdentityAndPermitRecovery(): void
    {
        $cases = $expected = [];
        foreach ([0, 1, 2] as $offset) foreach (['RuntimeException', 'Error'] as $kind) {
            foreach ([false, true] as $retire) foreach ([null, 'RuntimeException', 'Error'] as $pending) {
                $cases[] = [array_fill(0, $offset + 1, 1), $retire, $kind, $pending, [], "a\0b"];
                $events = array_slice([['write', "a\0b"], ['write', "\0b"], ['write', 'b']], 0, $offset + 1);
                if ($retire) $events[] = 'retire';
                $expected[] = $this->expected('write fault', $events, substr("a\0b", 0, $offset + 1), !$retire);
            }
            $cases[] = [array_merge(array_fill(0, $offset, 1), [false]), false, null, $kind, [], "a\0b"];
            $events = array_slice([['write', "a\0b"], ['write', "\0b"], ['write', 'b']], 0, $offset + 1);
            $events[] = 'metadata';
            $expected[] = $this->expected('metadata fault', $events, substr("a\0b", 0, $offset + 1), true);
        }
        $this->assertSame($expected, $this->observeCases($cases));
    }

    /** Successful and empty writes must leave diagnostic faults pending and retain their void result. */
    public function testSuccessfulWritesSkipMetadataAndKeepExactBinarySuffixes(): void
    {
        $cases = $expected = [];
        foreach ([null, 'RuntimeException', 'Error'] as $pending) {
            foreach ([['', [], []], ['0', [1], [['write', '0']]],
                ["a\0b", [1, 1, 1], [['write', "a\0b"], ['write', "\0b"], ['write', 'b']]]] as [$bytes, $counts, $events]) {
                $cases[] = [$counts, false, null, $pending, ['timed_out' => true], $bytes];
                $expected[] = $this->expected(null, $events, $bytes, true);
            }
        }
        $this->assertSame($expected, $this->observeCases($cases));
    }

    /** Recovery appends a new binary request at the existing cursor without resetting earlier committed bytes. */
    private function expected(?string $message, array $events, string $bytes, bool $live): array
    {
        return [null, $message, true, $events, $live, $bytes, $live
            ? [null, true, [['write', "R\0"], ['write', "\0"]], true, $bytes."R\0"] : null];
    }

    /** Load both real customer helpers together; native I/O touches only fixture-owned memory streams. */
    private function observeCases(array $cases): array
    {
        return $this->pmssRunCaseRowsFixture($this->pmssObservationFixture('SupportStreamWriteFailureFixture',
            'etc/skel/bin/pmssSupport/stream.php', <<<'PHP'
class RuntimeException extends \RuntimeException {}
function fwrite($handle, $payload) {
    $GLOBALS['events'][] = ['write', $payload];
    if ($GLOBALS['counts'] === []) throw new \Error('unexpected write retry');
    $count = array_shift($GLOBALS['counts']);
    if (\fwrite($handle, substr($payload, 0, 1)) !== 1) throw new \Error('fixture write failed');
    \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle);
    if ($GLOBALS['counts'] === []) {
        if ($GLOBALS['retire']) { $GLOBALS['events'][] = 'retire'; \fclose($handle); }
        fault('write');
    }
    return $count;
}
function stream_get_meta_data($handle) {
    \stream_get_meta_data($handle);
    return observe('metadata', $GLOBALS['metadata']);
}
// Unexpected ownership operations expose the pending fault instead of quietly cleaning up.
function fflush($handle) { return observe('flush', true); }
function fclose($handle) { return observe('close', true); }
PHP
            , ['observe', 'fault', 'operationCaptureObserve'], ['localFilesystem.php']), $cases, <<<'PHP'
    [$counts, $retire, $writeKind, $metadataKind, $metadata, $payload] = $case;
    $GLOBALS['faults'] = ['write' => $writeKind === null ? null : new $writeKind('write fault'),
        'metadata' => $metadataKind === null ? null : new $metadataKind('metadata fault'),
        'flush' => new \Error('unexpected flush'), 'close' => new \Error('unexpected close')];
    $handle = \pmssTestingMemoryStreamCreate();
    $GLOBALS['bytes'] = '';
    try {
        [$result, $caught, $beforeEvents] = operationCaptureObserve(__NAMESPACE__.'\\pmssSupportStreamWriteAll',
            [$handle, $payload, 'fixture output']);
        $live = is_resource($handle);
        $failure = $GLOBALS['faults']['write'] ?? ($live ? $GLOBALS['faults']['metadata'] : null);
        // Successful calls leave metadata faults pending; failed writes preserve the first reached fault.
        $identity = $caught === null ? $result === null : ($failure === null
            ? $caught instanceof \RuntimeException : $caught === $failure);
        $beforeBytes = $GLOBALS['bytes'];
        $recovery = null;
        if ($live) {
            $GLOBALS['counts'] = [1, 1]; $GLOBALS['retire'] = false;
            $GLOBALS['faults']['write'] = null;
            [$again, $fault, $later] = operationCaptureObserve(__NAMESPACE__.'\\pmssSupportStreamWriteAll',
                [$handle, "R\0", 'recovery output']);
            \rewind($handle);
            $recovery = [$again, $fault === null, $later, is_resource($handle), \stream_get_contents($handle)];
        }
        $rows[] = [$result, $caught === null ? null : $caught->getMessage(), $identity,
            $beforeEvents, $live, $beforeBytes, $recovery];
    } finally { \pmssTestingStreamLeaksClose([$handle]); }
PHP);
    }
}
