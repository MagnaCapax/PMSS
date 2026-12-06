<?php
/** Verify bounded progress in scripts/lib/runtime/filesystemStream.php and etc/skel/bin/pmssSupport/localFilesystem.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class RuntimeStreamWriteCountSafetyTest extends TestCase
{
    public function testMalformedOrOversizedProgressStopsBeforeAnotherWrite(): void
    {
        $script = <<<'PHP'
$rows = [];
$handle = \pmssTestingMemoryStreamCreate();
try {
    foreach ([null, false, true, 0, -1, PHP_INT_MIN, 0.0, 1.0, 1.5, INF, NAN,
        '1', '7', [], [1], new \stdClass(), $handle, 8, PHP_INT_MAX] as $count) {
        foreach ([[], [2]] as $prefix) {
            $GLOBALS['results'] = array_merge($prefix, [$count]);
            [$result, $events] = operationObserve($writer, [$handle, 'payload']);
            $rows[] = [$result, $events, is_resource($handle)];
        }
    }
} finally {
    fclose($handle);
}
echo json_encode($rows);
PHP;
        $this->assertWritersSame(array_merge(...array_fill(0, 19, [
            [false, [['write', 'payload']], true],
            [false, [['write', 'payload'], ['write', 'yload']], true],
        ])), $script);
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
        $script = '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
$handle = \pmssTestingMemoryStreamCreate();
try {
    foreach ($cases as [$payload, $counts]) {
        $GLOBALS['results'] = $counts;
        [$result, $events] = operationObserve($writer, [$handle, $payload]);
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
        $this->assertWritersSame($expected, $script);
    }

    public function testProgressIsBoundedByTheRemainderRatherThanTheOriginalLength(): void
    {
        $script = <<<'PHP'
$rows = [];
$handle = \pmssTestingMemoryStreamCreate();
try {
    foreach ([[1, 7], [2, 6], [6, 2]] as $counts) {
        $GLOBALS['results'] = $counts;
        $rows[] = operationObserve($writer, [$handle, 'payload']);
    }
} finally {
    fclose($handle);
}
echo json_encode($rows);
PHP;
        $this->assertWritersSame([
            [false, [['write', 'payload'], ['write', 'ayload']]],
            [false, [['write', 'payload'], ['write', 'yload']]],
            [false, [['write', 'payload'], ['write', 'd']]],
        ], $script);
    }

    /** Exercise both independently delivered implementations with identical assertions. */
    private function assertWritersSame(array $expected, string $script): void
    {
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture($prefix).$script), $prefix);
        }
    }

    /** Intercept only fwrite; real memory streams retain native handle checks and caller cleanup. */
    private function fixture(string $prefix): string
    {
        return \PMSS\Testing\ProcessFixture\source('RuntimeStreamWriteCountFixture', ['observe', 'operationObserve'])
            .<<<'PHP'
function fwrite($handle, $bytes) {
    if ($GLOBALS['results'] === []) throw new \RuntimeException('Unexpected write retry');
    return observe(['write', $bytes], array_shift($GLOBALS['results']), 'write');
}
PHP
            .$this->pmssInlinePhpLibraryInNamespace($prefix === 'pmss'
                ? 'scripts/lib/runtime/filesystemStream.php' : 'etc/skel/bin/pmssSupport/localFilesystem.php',
                'RuntimeStreamWriteCountFixture')
            .'$writer = '.var_export('RuntimeStreamWriteCountFixture\\'.$prefix.'StreamWriteAll', true).';';
    }
}
