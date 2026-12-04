<?php
/** Verify live-statistics text acquisition and tail cleanup with intercepted reads. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class LiveStatsReadTextSafetyTest extends TestCase
{
    public function testNonTextReadsSkipDecodingAndConversionWhileClosingTheTail(): void
    {
        $script = $this->fixture().<<<'PHP'
$containers = \pmssTestingTextContainerValues("{\"samples\":[{\"t\":1}]}\n", $stream, 'conversion fault');
$values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers));
$rows = [];
try {
    foreach ($values as $payload) $rows[] = observe($payload);
    $stillOpen = is_resource($stream);
} finally {
    \fclose($stream);
}
echo json_encode([$rows, $stillOpen, is_resource($containers['closed']),
    $containers['stringable']->calls, $containers['exception']->calls, $containers['error']->calls]);
PHP;
        $events = [['tail', 1024], 'close', ['ring', '/fixture/ring.json']];
        $this->assertSame([array_fill(0, 18, [null, [], $events, false]), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testTextReadsRetainOriginalBytesLinesAndRingSamples(): void
    {
        // The same bytes reach both readers; only the ring reader decodes them.
        $cases = [
            ['', null, []], ["\n\n", null, []], ['partial', null, []],
            ["first\npartial", 'first', []], ["first\n last \n\n", ' last ', []],
            ['{"samples":[{"t":1}]}', null, [['t' => 1]]],
            [" \t{\"samples\":[{\"t\":1}]}\r\n", " \t{\"samples\":[{\"t\":1}]}\r", [['t' => 1]]],
            ['{"samples":[]}', null, []], ['{"samples":1}', null, []],
            ["null\n", 'null', []], ["{\n", '{', []], ["\0\n", "\0", []],
        ];
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$payload]) $rows[] = observe($payload);
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [$payload, $tail, $samples]) {
            $expected[] = [$tail, $samples,
                [['tail', 1024], 'close', ['ring', '/fixture/ring.json'], ['decode', $payload]], false];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/liveStats.php reads; only the tail's private memory stream is opened. */
    private function fixture(): string
    {
        $script = 'namespace LiveStatsReadTextFixture; require_once '
            .var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function is_link($path) { return false; }
function is_file($path) { return true; }
function pmssRegularFileOpenVerified($path) { return $GLOBALS['tailStream'] = \fopen('php://temp', 'w+'); }
function fstat($handle) { return ['size' => 2048]; }
function fseek($handle, $offset) { return 0; }
function stream_get_contents($handle, $length) {
    $GLOBALS['events'][] = ['tail', $length];
    return $GLOBALS['payload'];
}
function fclose($handle) { $GLOBALS['events'][] = 'close'; return \fclose($handle); }
function file_get_contents($path) {
    $GLOBALS['events'][] = ['ring', $path];
    return $GLOBALS['payload'];
}
function pmssJsonDecodeAssoc($payload) {
    $GLOBALS['events'][] = ['decode', $payload];
    return \pmssJsonDecodeAssoc($payload);
}
function observe($payload) {
    $GLOBALS['payload'] = $payload;
    $GLOBALS['events'] = [];
    $tail = pmssLiveStatsLastLine('/fixture/log');
    $ring = pmssLiveStatsRingRead('/fixture/ring.json');
    return [$tail, $ring, $GLOBALS['events'], is_resource($GLOBALS['tailStream'])];
}
\set_error_handler(static function ($level, $message) { throw new \ErrorException($message, 0, $level); });
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/liveStats.php', 'LiveStatsReadTextFixture');
    }
}
