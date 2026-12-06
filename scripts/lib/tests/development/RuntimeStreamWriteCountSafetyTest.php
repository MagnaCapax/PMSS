<?php
/** Verify bounded write progress in scripts/lib/runtime/filesystemStream.php using memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class RuntimeStreamWriteCountSafetyTest extends TestCase
{
    public function testMalformedOrOversizedProgressStopsBeforeAnotherWrite(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
$handle = \pmssTestingMemoryStreamCreate();
try {
    foreach ([null, false, true, 0, -1, PHP_INT_MIN, 0.0, 1.0, 1.5, INF, NAN,
        '1', '7', [], [1], new \stdClass(), $handle, 8, PHP_INT_MAX] as $count) {
        foreach ([[], [2]] as $prefix) {
            $GLOBALS['results'] = array_merge($prefix, [$count]);
            [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssStreamWriteAll', [$handle, 'payload']);
            $rows[] = [$result, $events, is_resource($handle)];
        }
    }
} finally {
    fclose($handle);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_merge(...array_fill(0, 19, [
            [false, [['write', 'payload']], true],
            [false, [['write', 'payload'], ['write', 'yload']], true],
        ])), $this->pmssRunInlinePhpJson($script));
    }

    public function testValidProgressKeepsExactSuffixesAndCallerOwnedStream(): void
    {
        $cases = [
            ['payload', [7], ['payload']],
            ['payload', [1, 2, 4], ['payload', 'ayload', 'load']],
            ['abc', [2, 1], ['abc', 'c']],
            ["a\0b", [1, 2], ["a\0b", "\0b"]],
            ['', [], []], ['0', [1], ['0']],
        ];
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
$handle = \pmssTestingMemoryStreamCreate();
try {
    foreach ($cases as [$payload, $counts]) {
        $GLOBALS['results'] = $counts;
        [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssStreamWriteAll', [$handle, $payload]);
        $rows[] = [$result, $events, is_resource($handle), $GLOBALS['results']];
    }
} finally {
    fclose($handle);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [, , $requests]) {
            $expected[] = [true, array_map(static function (string $bytes): array {
                return ['write', $bytes];
            }, $requests), true, []];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testProgressIsBoundedByTheRemainderRatherThanTheOriginalLength(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
$handle = \pmssTestingMemoryStreamCreate();
try {
    foreach ([[1, 7], [2, 6], [6, 2]] as $counts) {
        $GLOBALS['results'] = $counts;
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssStreamWriteAll', [$handle, 'payload']);
    }
} finally {
    fclose($handle);
}
echo json_encode($rows);
PHP;
        $this->assertSame([
            [false, [['write', 'payload'], ['write', 'ayload']]],
            [false, [['write', 'payload'], ['write', 'yload']]],
            [false, [['write', 'payload'], ['write', 'd']]],
        ], $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept only fwrite; real memory streams retain native handle checks and caller cleanup. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('RuntimeStreamWriteCountFixture', ['observe', 'operationObserve'])
            .<<<'PHP'
function fwrite($handle, $bytes) {
    if ($GLOBALS['results'] === []) throw new \RuntimeException('Unexpected write retry');
    return observe(['write', $bytes], array_shift($GLOBALS['results']), 'write');
}
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystemStream.php', 'RuntimeStreamWriteCountFixture');
    }
}
