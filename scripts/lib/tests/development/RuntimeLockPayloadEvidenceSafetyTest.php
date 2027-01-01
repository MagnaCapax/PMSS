<?php
/** Verify native success gates for locked payload replacement without host filesystem writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class RuntimeLockPayloadEvidenceSafetyTest extends CaseRowsTestCase
{
    use TextContainerEvidenceTestTrait;

    /** Unknown seek/truncate observations must stop mutation; unknown flush cannot certify completion. */
    public function testMalformedBooleanObservationsStopAtTheirBoundary(): void
    {
        $this->assertSame(array_merge(
            array_fill(0, 17, [false, true, true, ['rewind'], 'previous state']),
            array_fill(0, 17, [false, true, true, ['rewind', ['truncate', 0]], 'previous state']),
            array_fill(0, 17, [false, true, true, ['rewind', ['truncate', 0], ['write', 'fresh'], 'flush'], 'fresh'])
        ), $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$values = [false, null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', [], [true],
    new \stdClass(), \pmssTestingStringableValue('1', new \Error('Unexpected conversion'))];
foreach (['rewind', 'truncate', 'flush'] as $phase) {
    foreach ($values as $value) $rows[] = payloadObserve([$phase => $value]);
}
PHP));
    }

    /** Empty, binary and multiline payloads retain exact bytes and one write followed by one flush. */
    public function testNativeSuccessPreservesPayloadBytesAndCallerOwnership(): void
    {
        $payloads = ['', '0', "new\0payload", "line1\r\nline2\n", str_repeat('long', 64)];
        $this->assertSame(array_map(static function (string $payload): array {
            return [true, true, true, ['rewind', ['truncate', 0], ['write', $payload], 'flush'], $payload];
        }, $payloads), $this->pmssRunCaseRowsFixture($this->fixture(), $payloads, <<<'PHP'
$rows[] = payloadObserve([], $case);
PHP));
    }

    /** Failed, short and malformed byte counts retain failure without a retry or flush. */
    public function testIncompleteWritesRetainTheirExistingFailureResult(): void
    {
        $counts = [false, null, true, 0, 1, 4, -1, 6, 5.0, '5', [], [5]];
        $this->assertSame(array_map(static function ($count): array {
            return [false, true, true, ['rewind', ['truncate', 0], ['write', 'fresh']],
                is_int($count) && $count >= 0 && $count <= 5 ? substr('fresh', 0, $count) : ''];
        }, $counts), $this->pmssRunCaseRowsFixture($this->fixture(), $counts, <<<'PHP'
$rows[] = payloadObserve(['write' => $case]);
PHP));
    }

    /** Later faults cannot replace the original throwable or consume the stream; the next write recovers. */
    public function testIoThrowablesPreserveIdentityAndStopLaterOperations(): void
    {
        $expected = []; $events = ['rewind', ['truncate', 0], ['write', 'fresh'], 'flush'];
        foreach (['previous state', 'previous state', '', 'fresh'] as $index => $bytes) {
            $expected = array_merge($expected, array_fill(0, 6,
                [[null, true, true, array_slice($events, 0, $index + 1), $bytes],
                    [true, true, true, $events, 'fresh']]));
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture(
            $this->fixture(), ['rewind', 'truncate', 'write', 'flush'], <<<'PHP'
    foreach ([\RuntimeException::class, \Error::class] as $type) {
        foreach ([null, new \RuntimeException('pending write'), new \Error('pending write')] as $pending) {
            $phases = ['rewind', 'truncate', 'write', 'flush'];
            $later = array_slice($phases, array_search($case, $phases, true) + 1);
            $failed = payloadObserve([], 'fresh', [$case => new $type($case)], array_fill_keys($later, $pending));
            $rows[] = [$failed, payloadObserve()];
        }
    }
PHP));
    }

    /** Failed evidence must stop before armed mutation boundaries, preserving bytes and caller ownership. */
    public function testRefusalsSkipPendingFaultsAndPermitFreshPayloadWrites(): void
    {
        $cases = [['rewind', false, 'previous state'], ['rewind', null, 'previous state'],
            ['truncate', false, 'previous state'], ['truncate', 1, 'previous state'],
            ['write', false, ''], ['write', 0, ''], ['write', 4, 'fres'], ['write', 5.0, ''],
            ['flush', false, 'fresh'], ['flush', 1, 'fresh']];
        $expected = []; $phases = ['rewind', 'truncate', 'write', 'flush'];
        $events = ['rewind', ['truncate', 0], ['write', 'fresh'], 'flush'];
        foreach ($cases as [$phase, $value, $bytes]) {
            array_push($expected, ...array_fill(0, 2,
                [[false, true, true, array_slice($events, 0, array_search($phase, $phases, true) + 1), $bytes],
                    [true, true, true, $events, 'fresh']]));
        }
        $this->assertSame($expected, $this->pmssRunObservationCasesFixture($this->fixture(), $cases, <<<'PHP'
foreach ($cases as [$phase, $value, $bytes]) foreach (['RuntimeException', 'Error'] as $kind) {
    $phases = ['rewind', 'truncate', 'write', 'flush'];
    $pending = array_fill_keys(array_slice($phases, array_search($phase, $phases, true) + 1), new $kind('pending write'));
    $failed = payloadObserve([$phase => $value], 'fresh', [], $pending);
    $rows[] = [$failed, payloadObserve()];
}
PHP));
    }

    /** Closed streams and unrelated resources refuse before any intercepted I/O. */
    public function testInvalidHandlesRemainUntouched(): void
    {
        $this->assertSame([array_fill(0, 8, [false, []]), true], $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (\pmssTestingInvalidStreamValues($context) as $handle) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssLockHandleWritePayload', [$handle, 'fresh']);
}
PHP, '[$rows, is_resource($context)]'));
    }

    /** Load scripts/lib/runtime/locks.php beside intercepted memory-stream I/O only. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeLockPayloadFixture', 'scripts/lib/runtime/locks.php', <<<'PHP'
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
function payloadObserve(array $results = [], string $payload = 'fresh', array $faults = [], array $pending = []) {
    $handle = \pmssTestingMemoryStreamCreate('previous state');
    \fseek($handle, 5);
    $GLOBALS['results'] = array_replace(['rewind' => true, 'truncate' => true, 'write' => strlen($payload), 'flush' => true], $results);
    $GLOBALS['faults'] = $faults + $pending;
    try {
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssLockHandleWritePayload', [$handle, $payload]);
        $open = is_resource($handle);
        \rewind($handle);
        return [$result, $caught === ($faults === [] ? null : reset($faults)), $open, $events, \stream_get_contents($handle)];
    } finally { \fclose($handle); }
}
PHP
            , ['observe', 'operationObserve', 'operationCaptureObserve'], ['filesystemStream.php']);
    }
}
