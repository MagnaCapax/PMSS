<?php
/** Verify JSON Lines reader lifetime and completion evidence with memory-only observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class LogReaderLifetimeSafetyTest extends InputObservationTestCase
{
    public function testRetiredReadersStopWithoutMaskingFaultsOrClosingTwice(): void
    {
        $cases = [
            ["{\"id\":1}\n", 'read', ['open', 'read'], []],
            ['', 'read', ['open', 'read'], []],
            ["{\"id\":1}\n", 'decode', ['open', 'read', 'decode'], []],
            ["invalid\n", 'decode', ['open', 'read', 'decode'], []],
            ["{\"id\":1}\n", 'handler', ['open', 'read', 'decode', 'handler'], [['id' => 1]]],
            ['', 'eof', ['open', 'read', 'eof'], []],
        ];
        $expected = [];
        foreach ($cases as [, , $events, $seen]) foreach ([false, true, true] as $throws) {
            $expected[] = [$throws ? null : false, true, false, $events, $seen];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture()
            .\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$payload, $retire] = $case;
    foreach ([null, new \RuntimeException('retired'), new \Error('retired')] as $failure) {
        $rows[] = readerObserve(['payload' => $payload, 'retire' => $retire, 'failure' => $failure]);
    }
PHP)));
    }

    public function testMalformedReadEofAndCloseResultsCannotCertifyCompletion(): void
    {
        $this->assertSame([true, true, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$unrelated = \pmssTestingMemoryStreamCreate('untouched');
$trap = new class { public function __toString() { throw new \RuntimeException('Unexpected conversion'); } };
$values = [null, 0, 1, -1, 0.0, 1.0, INF, NAN, [], [1], new \stdClass(), $unrelated, $trap];
$valid = true;
foreach (['read', 'eof', 'close'] as $stage) {
    $malformed = array_merge($values, $stage === 'read' ? [true] : ['', '0', '1', 'true']);
    foreach ($malformed as $value) {
        $events = $stage === 'read' ? ['open', 'read', 'close'] : ['open', 'read', 'eof', 'close'];
        $valid = readerObserve(['payload' => '', 'override' => $stage, 'value' => $value])
            === [false, true, false, $events, []] && $valid;
    }
}
echo json_encode([$valid, is_resource($unrelated), ftell($unrelated)]);
\fclose($unrelated);
PHP));
    }

    public function testNativeTraversalRetainsSkippingOrderAndConvenienceResults(): void
    {
        $this->assertSame([true, true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$valid = true;
foreach ([['', []], ["invalid\nnull\n", []], ["{\"id\":1}\n[]\n{\"id\":2}", [['id' => 1], [], ['id' => 2]]]] as [$payload, $seen]) {
    $row = readerObserve(['payload' => $payload]);
    $valid = $row[0] === true && $row[1] === true && $row[2] === false && $row[4] === $seen && $valid;
    $valid = pmssJsonLineFileRead('/fixture/events.jsonl') === $seen
        && pmssJsonLineFileLast('/fixture/events.jsonl') === ($seen === [] ? null : end($seen)) && $valid;
}
$row = readerObserve(['payload' => "{\"id\":1}\n{\"id\":2}\n", 'retire' => 'handler']);
$retained = $row[4] === [['id' => 1]];
// Collecting wrappers retain their empty fallbacks when a read retires the stream before delivery.
$GLOBALS['case'] = ['payload' => "{\"id\":1}\n", 'retire' => 'read'];
$retained = pmssJsonLineFileRead('/fixture/events.jsonl') === []
    && pmssJsonLineFileLast('/fixture/events.jsonl') === null && $retained;
echo json_encode([$valid, $retained]);
PHP));
    }

    /** A stalled read must preserve delivered rows without consuming a later record. */
    public function testZeroLengthReadsStopBeforeDecodingOrRetrying(): void
    {
        $this->assertSame(array_fill(0, 6, [true, true, true]), $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([
    [[], [], []],
    [["{\"id\":1}\n"], [['id' => 1]], ['read', 'decode', 'handler']],
    [["invalid\n"], [], ['read', 'decode']],
    [["\n"], [], ['read', 'decode']],
    [["\r\n"], [], ['read', 'decode']],
    [["{\"id\":1}\n", "invalid\n"], [['id' => 1]], ['read', 'decode', 'handler', 'read', 'decode']],
] as [$prefix, $seen, $expectedEvents]) {
    // Queue EOF after a later valid record so regressions fail without hanging the test.
    $scenario = ['payload' => '', 'reads' => array_merge($prefix, ['', "{\"id\":2}\n", false])];
    $observed = readerObserve($scenario);
    $GLOBALS['case'] = $scenario;
    $all = pmssJsonLineFileRead('/fixture/events.jsonl');
    $GLOBALS['case'] = $scenario;
    $last = pmssJsonLineFileLast('/fixture/events.jsonl');
    $rows[] = [$observed === [false, true, false, array_merge(['open'], $expectedEvents, ['read', 'close']), $seen],
        $all === $seen, $last === ($seen === [] ? null : end($seen))];
}
PHP)));
    }

    /** Intercept scripts/lib/log/jsonFiles.php without opening a host file or launching a command. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('LogReaderLifetimeFixture', 'scripts/lib/log/jsonFiles.php', <<<'PHP'
function pmssLogWritePathIsSafe($path) { return true; }
function pmssRegularFilePathIsReadable($path) { return true; }
function pmssRegularFileOpenVerified($path) {
    observe('open');
    return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate($GLOBALS['case']['payload']);
}
function step($phase, $value) {
    observe($phase);
    if (($GLOBALS['case']['retire'] ?? null) === $phase) {
        \fclose($GLOBALS['handle']);
        if (isset($GLOBALS['case']['failure'])) throw $GLOBALS['case']['failure'];
    }
    return ($GLOBALS['case']['override'] ?? null) === $phase ? $GLOBALS['case']['value'] : $value;
}
function fgets($handle) {
    return step('read', isset($GLOBALS['case']['reads'])
        ? (array_shift($GLOBALS['case']['reads']) ?? false) : \fgets($handle));
}
function pmssJsonDecodeAssoc($line) {
    $decoded = \json_decode($line, true);
    return step('decode', is_array($decoded) ? $decoded : null);
}
function feof($handle) { return step('eof', \feof($handle)); }
function fclose($handle) { \fclose($handle); return step('close', true); }
function readerObserve($case) {
    $GLOBALS['case'] = $case; $GLOBALS['events'] = []; $GLOBALS['handle'] = null; $seen = [];
    [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssJsonLineFileEach',
        ['/fixture/events.jsonl', static function ($row) use (&$seen) { $seen[] = $row; step('handler', null); }]);
    $live = is_resource($GLOBALS['handle']);
    if ($live) \fclose($GLOBALS['handle']);
    return [$result, $caught === ($case['failure'] ?? null), $live, $GLOBALS['events'], $seen];
}
PHP
            , ['observe']);
    }
}
