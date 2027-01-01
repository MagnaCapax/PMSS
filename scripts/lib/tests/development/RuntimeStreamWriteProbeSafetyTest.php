<?php
/** Verify stream-writer probe faults, skipped boundaries and recovery with memory-only I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

final class RuntimeStreamWriteProbeSafetyTest extends CaseRowsTestCase
{
    /** A probe can fail before any write, between partial writes or after the final committed byte. */
    public function testProbeFaultsPreserveIdentityCommittedBytesAndRecovery(): void
    {
        $expected = [];
        foreach ([1, 2, 3, 4] as $probe) {
            $events = [];
            for ($offset = 0; $offset < $probe - 1; ++$offset) {
                array_push($events, 'type', ['write', substr("a\0b", $offset)]);
            }
            $events[] = 'type';
            $bytes = substr("a\0b", 0, $probe - 1);
            array_push($expected, ...array_fill(0, 6, [
                [null, true, $events, true, $probe - 1, $bytes],
                [true, true, ['type', ['write', "R\0"], 'type', ['write', "\0"], 'type'], true, $bytes."R\0"],
            ]));
        }
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture($prefix), [1, 2, 3, 4], <<<'PHP'
    foreach (\pmssTestingFaultPairs('type fault', 'pending write boundary') as [$failure, $pending]) {
        $handle = \pmssTestingMemoryStreamCreate();
        $GLOBALS['failAt'] = $case; $GLOBALS['probes'] = 0; $GLOBALS['faults'] = [];
        try {
            [$result, $caught, $events] = operationCaptureObserve($writer, [$handle, "a\0b"]);
            $position = \ftell($handle);
            \rewind($handle); $bytes = \stream_get_contents($handle);
            $before = [$result, $caught === $failure, $events, is_resource($handle), $position, $bytes];
            // Readback leaves the cursor at the committed prefix; recovery must append without cleanup I/O.
            $GLOBALS['failAt'] = 0; $GLOBALS['probes'] = 0;
            $GLOBALS['faults'] = ['flush' => $pending, 'close' => $pending];
            [$again, $fault, $later] = operationCaptureObserve($writer, [$handle, "R\0"]);
            \rewind($handle); $bytes = \stream_get_contents($handle);
            $rows[] = [$before, [$again, $fault === null, $later, is_resource($handle), $bytes]];
        } finally { \pmssTestingStreamLeaksClose([$handle]); }
    }
PHP), $prefix);
        }
    }

    /** Invalid handles skip type probes; empty payloads also skip probes on live streams and contexts. */
    public function testUnusableHandlesAndEmptyPayloadsLeaveProbeFaultsPending(): void
    {
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame([[], true, 0, true, 0], $this->pmssRunInlinePhpJson($this->fixture($prefix).<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate('borrowed');
$values = \pmssTestingInvalidStreamValues($context);
// The context requires a type probe for nonempty writes, so keep it in the empty-payload cases only.
array_pop($values);
$rows = [];
try {
    foreach (\pmssTestingFaults('pending probe') as $failure) {
        $GLOBALS['failAt'] = 1; $GLOBALS['probes'] = 0;
        $GLOBALS['faults'] = array_fill_keys(['type', 'write', 'flush', 'close'], $failure);
        foreach ($values as $index => $handle) {
            if (operationCaptureObserve($writer, [$handle, "a\0b"]) !== [false, null, []]) $rows[] = $index;
        }
        foreach (array_merge($values, [$context, $stream]) as $index => $handle) {
            if (operationCaptureObserve($writer, [$handle, '']) !== [true, null, []]) $rows[] = ['empty', $index];
        }
    }
    echo json_encode([$rows, is_resource($stream), \ftell($stream), is_resource($context), $GLOBALS['probes']]);
} finally { \pmssTestingStreamLeaksClose([$stream]); }
PHP), $prefix);
        }
    }

    /** Load each delivered copy with intercepted probes/writes; no host file or process is touched. */
    private function fixture(string $prefix): string
    {
        return $this->pmssInputObservationFixture('StreamWriteProbeFixture', $prefix === 'pmss'
            ? 'scripts/lib/runtime/filesystemStream.php' : 'etc/skel/bin/pmssSupport/localFilesystem.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function get_resource_type($handle) {
    if (++$GLOBALS['probes'] === $GLOBALS['failAt']) {
        // Arm later boundaries only at the failing probe so earlier partial writes can complete.
        $GLOBALS['faults'] = ['type' => $GLOBALS['failure'], 'write' => $GLOBALS['pending'],
            'flush' => $GLOBALS['pending'], 'close' => $GLOBALS['pending']];
    }
    return observe('type', \get_resource_type($handle));
}
function fwrite($handle, $payload) {
    observe(['write', $payload], null, 'write');
    return \fwrite($handle, substr($payload, 0, 1));
}
function fflush($handle) { observe('flush'); return \fflush($handle); }
function fclose($handle) { observe('close'); return \fclose($handle); }
PHP
            , ['observe', 'operationCaptureObserve'])
            .'$writer = '.var_export('StreamWriteProbeFixture\\'.$prefix.'StreamWriteAll', true).';';
    }
}
