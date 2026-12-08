<?php
/** Verify native success gates for locked payload replacement without host filesystem writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeLockPayloadEvidenceSafetyTest extends TestCase
{
    /** Unknown seek/truncate observations must stop mutation; unknown flush cannot certify completion. */
    public function testMalformedBooleanObservationsStopAtTheirBoundary(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
$values = [false, null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', [], [true],
    new \stdClass(), \pmssTestingStringableValue('1', new \Error('Unexpected conversion'))];
foreach (['rewind', 'truncate', 'flush'] as $phase) {
    foreach ($values as $value) $rows[] = payloadObserve([$phase => $value]);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_merge(
            array_fill(0, 17, [false, true, true, ['rewind'], 'previous state']),
            array_fill(0, 17, [false, true, true, ['rewind', ['truncate', 0]], 'previous state']),
            array_fill(0, 17, [false, true, true, ['rewind', ['truncate', 0], ['write', 'fresh'], 'flush'], 'fresh'])
        ), $this->pmssRunInlinePhpJson($script));
    }

    /** Empty, binary and multiline payloads retain exact bytes and one write followed by one flush. */
    public function testNativeSuccessPreservesPayloadBytesAndCallerOwnership(): void
    {
        $payloads = ['', '0', "new\0payload", "line1\r\nline2\n", str_repeat('long', 64)];
        $script = $this->fixture().'$payloads = '.var_export($payloads, true).';'.<<<'PHP'
$rows = [];
foreach ($payloads as $payload) $rows[] = payloadObserve([], $payload);
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($payloads as $payload) $expected[] = [true, true, true,
            ['rewind', ['truncate', 0], ['write', $payload], 'flush'], $payload];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Failed, short and malformed byte counts retain failure without a retry or flush. */
    public function testIncompleteWritesRetainTheirExistingFailureResult(): void
    {
        $counts = [false, null, true, 0, 1, 4, -1, 6, 5.0, '5', [], [5]];
        $script = $this->fixture().'$counts = '.var_export($counts, true).';'.<<<'PHP'
$rows = [];
foreach ($counts as $count) $rows[] = payloadObserve(['write' => $count]);
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($counts as $count) $expected[] = [false, true, true,
            ['rewind', ['truncate', 0], ['write', 'fresh']],
            is_int($count) && $count >= 0 && $count <= 5 ? substr('fresh', 0, $count) : ''];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Each throwable propagates unchanged; the writer never takes ownership of the stream. */
    public function testIoThrowablesPreserveIdentityAndStopLaterOperations(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['rewind', 'truncate', 'write', 'flush'] as $phase) {
    foreach ([\RuntimeException::class, \Error::class] as $type) {
        $rows[] = payloadObserve([], 'fresh', [$phase => new $type($phase)]);
    }
}
echo json_encode($rows);
PHP;
        $expected = []; $events = ['rewind', ['truncate', 0], ['write', 'fresh'], 'flush'];
        foreach (['previous state', 'previous state', '', 'fresh'] as $index => $bytes) {
            $expected = array_merge($expected, array_fill(0, 2,
                [null, true, true, array_slice($events, 0, $index + 1), $bytes]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Closed streams and unrelated resources refuse before any intercepted I/O. */
    public function testInvalidHandlesRemainUntouched(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (\pmssTestingInvalidStreamValues($context) as $handle) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssLockHandleWritePayload', [$handle, 'fresh']);
}
echo json_encode([$rows, is_resource($context)]);
PHP;
        $this->assertSame([array_fill(0, 8, [false, []]), true], $this->pmssRunInlinePhpJson($script));
    }

    /** Export scripts/lib/runtime/locks.php into intercepted memory-stream I/O only. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('RuntimeLockPayloadFixture', ['observe', 'operationObserve'])
            .'require '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function rewind($handle) {
    $result = observe('rewind', $GLOBALS['results']['rewind']);
    if ($result === true) \rewind($handle);
    return $result;
}
function ftruncate($handle, $length) {
    $result = observe(['truncate', $length], $GLOBALS['results']['truncate'], 'truncate');
    if ($result === true) \ftruncate($handle, $length);
    return $result;
}
function fwrite($handle, $payload) {
    $result = observe(['write', $payload], $GLOBALS['results']['write'], 'write');
    if (is_int($result) && $result >= 0 && $result <= strlen($payload)) \fwrite($handle, substr($payload, 0, $result));
    return $result;
}
function fflush($handle) { return observe('flush', $GLOBALS['results']['flush']); }
function payloadObserve(array $results = [], string $payload = 'fresh', array $faults = []) {
    $handle = \pmssTestingMemoryStreamCreate('previous state');
    \fseek($handle, 5);
    $GLOBALS['results'] = array_replace(['rewind' => true, 'truncate' => true, 'write' => strlen($payload), 'flush' => true], $results);
    $GLOBALS['faults'] = $faults;
    try {
        [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
            [__NAMESPACE__.'\\pmssLockHandleWritePayload', [$handle, $payload]]);
        $open = is_resource($handle);
        \rewind($handle);
        return [$result, $caught === ($faults === [] ? null : reset($faults)), $open, $events, \stream_get_contents($handle)];
    } finally { \fclose($handle); }
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.\pmssTestingFunctionExports(['pmssStreamHandleIsOpen', 'pmssLockHandleWritePayload'],
            'RuntimeLockPayloadFixture');
    }
}
