<?php
/** Verify scripts/lib/runtime/filesystemStream.php and pmssSupport/localFilesystem.php against write retirement. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/outputFixture.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

final class RuntimeStreamWriteLifetimeSafetyTest extends InputObservationTestCase
{
    /** Complete and partial writes must stop after retirement without claiming success or retrying. */
    public function testRetiredStreamsCannotCertifyCompletion(): void
    {
        $this->assertWrites([null]);
    }

    /** A write that retires then throws must preserve the exact exception or error. */
    public function testRetirementThrowablesPropagateUnchanged(): void
    {
        $this->assertWrites([\RuntimeException::class, \Error::class]);
    }

    /** A write may commit bytes then throw without retiring the caller's stream. */
    public function testLiveWriteFaultsRetainIdentityBytesAndCallerOwnership(): void
    {
        $cases = [['payload', 2, 1, 'pa'], ['payload', 2, 2, 'payl'], ['payload', 2, 4, 'payload'],
            ["a\0b", 1, 2, "a\0"], ['0', 1, 1, '0']];
        $expected = [];
        foreach ($cases as [$payload, $chunk, $failAt, $bytes]) {
            $events = [];
            for ($index = 0; $index < $failAt; ++$index) $events[] = ['write', substr($payload, $index * $chunk)];
            array_push($expected, ...array_fill(0, 6, [null, true, true, $events, $bytes]));
        }
        $this->assertSame($expected, $this->observe(\pmssTestingCaseRowsSource($cases, <<<'PHP'
[$payload, $chunk, $failAt] = $case;
foreach (['RuntimeException', 'Error'] as $type) foreach ([null, 'RuntimeException', 'Error'] as $pending) {
    $handle = \pmssTestingMemoryStreamCreate();
    $GLOBALS['events'] = []; $GLOBALS['retireAt'] = 0;
    $GLOBALS['failure'] = new $type('live write fault');
    $GLOBALS['faults'] = array_fill_keys(['write', 'flush', 'close'],
        $pending === null ? null : new $pending('pending write boundary'));
    try {
        [$result, $caught] = \pmssTestingOperationCapture($writer, [$handle, $payload]);
        $open = is_resource($handle);
        $bytes = null;
        if ($open) { \rewind($handle); $bytes = \stream_get_contents($handle); }
        $rows[] = [$result, $caught === $GLOBALS['failure'], $open, $GLOBALS['events'], $bytes];
    } finally {
        \pmssTestingStreamLeaksClose([$handle]);
    }
}
PHP)));
    }

    /** Empty payloads remain successful without inspecting or consuming any supplied handle. */
    public function testEmptyPayloadsRetainNoIoSuccessForEveryHandleType(): void
    {
        $this->assertSame([array_fill(0, 9, true), [], true, true], $this->observe(<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate();
$closed = \pmssTestingMemoryStreamCreate(); \fclose($closed);
$context = \stream_context_create();
$GLOBALS['events'] = [];
$rows = [];
try {
    foreach ([null, false, 0, 'invalid', [], new \stdClass(), $context, $closed, $stream] as $handle) {
        $rows[] = $writer($handle, '');
    }
    echo json_encode([$rows, $GLOBALS['events'], is_resource($context), is_resource($stream)]);
} finally {
    \fclose($stream);
}
PHP));
    }

    /** Observe bytes and lifetime before caller cleanup; all writes use private memory streams. */
    private function assertWrites(array $types): void
    {
        $cases = [['0', 1], ['payload', 7], ['payload', 2], ["a\0b", 3], ["a\0b", 1], ["line\r\n", 2]];
        $expected = [];
        foreach ($cases as [$payload, $chunk]) foreach ($types as $type) {
            $writes = (int) ceil(strlen($payload) / $chunk);
            foreach ([0, 1, $writes] as $retireAt) {
                $events = [];
                for ($index = 0; $index < ($retireAt ?: $writes); ++$index) {
                    $events[] = ['write', substr($payload, $index * $chunk)];
                }
                if ($retireAt !== 0) $events[] = 'close';
                array_push($expected, ...array_fill(0, 3, [$retireAt === 0 ? true : ($type === null ? false : null),
                    true, $retireAt === 0, $events,
                    substr($payload, 0, ($retireAt ?: $writes) * $chunk)]));
            }
        }
        $this->assertSame($expected, $this->observe(
            '$types = '.var_export($types, true).';'.\pmssTestingCaseRowsSource($cases, <<<'PHP'
[$payload, $chunk] = $case;
foreach ($types as $type) {
    // Include a later complete-write retirement after a successful partial prefix.
    foreach ([0, 1, (int) ceil(strlen($payload) / $chunk)] as $retireAt)
    foreach ([null, 'RuntimeException', 'Error'] as $pending) {
        $handle = \pmssTestingMemoryStreamCreate();
        $GLOBALS['events'] = []; $GLOBALS['bytes'] = '';
        $GLOBALS['failure'] = $type === null || $retireAt === 0 ? null : new $type('write retired');
        $GLOBALS['faults'] = array_fill_keys(['write', 'flush', 'close'],
            $pending === null ? null : new $pending('pending write boundary'));
        try {
            [$result, $caught] = \pmssTestingOperationCapture($writer, [$handle, $payload]);
            $open = is_resource($handle);
            if ($open) { \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle); }
            $rows[] = [$result, $caught === $GLOBALS['failure'], $open, $GLOBALS['events'], $GLOBALS['bytes']];
        } finally {
            \pmssTestingStreamLeaksClose([$handle]);
        }
    }
}
PHP)));
    }

    /** Compare both independently delivered writers before checking their expected results. */
    private function observe(string $script): array
    {
        $runtime = $this->pmssRunInlinePhpJson($this->fixture('pmss').$script);
        $this->assertSame($runtime, $this->pmssRunInlinePhpJson($this->fixture('pmssSupportLocal').$script),
            'Customer-local write lifetime');
        return $runtime;
    }

    /** Native stream probes expose stale handles; pending faults expose unauthorized later I/O. */
    private function fixture(string $prefix): string
    {
        return $this->pmssObservationFixture('StreamWriteLifetimeFixture', $prefix === 'pmss'
            ? 'scripts/lib/runtime/filesystemStream.php' : 'etc/skel/bin/pmssSupport/localFilesystem.php', <<<'PHP'
function fwrite($handle, $payload) {
    $GLOBALS['events'][] = ['write', $payload];
    $stopAt = $GLOBALS['failAt'] ?? $GLOBALS['retireAt'];
    if ($stopAt > 0 && count($GLOBALS['events']) > $stopAt) fault('write');
    $count = \fwrite($handle, substr($payload, 0, $GLOBALS['chunk']));
    if (count($GLOBALS['events']) === $GLOBALS['retireAt']) {
        \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle);
        \pmssTestingMemoryStreamClose($handle, $GLOBALS['events'], $GLOBALS['failure'], true, 'close');
    }
    if (count($GLOBALS['events']) === ($GLOBALS['failAt'] ?? 0)) throw $GLOBALS['failure'];
    return $count;
}
function fflush($handle) { observe('flush'); return \fflush($handle); }
function fclose($handle) { observe('close'); return \fclose($handle); }
PHP
        , ['warningsThrow', 'observe', 'fault'])
            .'$writer = '.var_export('StreamWriteLifetimeFixture\\'.$prefix.'StreamWriteAll', true).';';
    }
}
