<?php
/** Verify bounded progress in scripts/lib/runtime/filesystemStream.php and etc/skel/bin/pmssSupport/localFilesystem.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

class RuntimeStreamWriteCountSafetyTest extends InputObservationTestCase
{
    /** Plausible counts in containers must not invoke conversion hooks or consume borrowed input. */
    public function testContainerProgressRefusesBeforeConversionOrRetryAtEveryOffset(): void
    {
        $stages = [];
        foreach ([[], [1], [1, 1]] as $prefix) {
            $events = [];
            for ($offset = 0; $offset <= count($prefix); ++$offset) $events[] = ['write', substr("a\0b", $offset)];
            $stages[] = [false, $events, true, []];
        }
        $this->assertWritersSame([[array_merge(...array_fill(0, 9, $stages)), 0], true, false, 0, 0, 0],
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .'\\PMSS\\Testing\\ProcessFixture\\warningsThrow();'
            .TextContainerTestCase::pmssTextContainerSource('1', <<<'PHP'
    $handle = \pmssTestingMemoryStreamCreate();
    \fwrite($stream, 'borrowed input'); \rewind($stream);
    $rows = [];
    try {
        foreach ($containers as $value) foreach ([[], [1], [1, 1]] as $prefix) {
            $GLOBALS['results'] = array_merge($prefix, [$value]);
            [$result, $events] = operationObserve($writer, [$handle, "a\0b"]);
            $rows[] = [$result, $events, is_resource($handle), $GLOBALS['results']];
        }
        return [$rows, ftell($stream)];
    } finally {
        \fclose($handle);
    }
PHP, ['$writer']));
    }

    public function testMalformedOrOversizedProgressStopsBeforeAnotherWrite(): void
    {
        $this->assertWritersSame(array_merge(...array_fill(0, 19, [
            [false, [['write', 'payload']], true],
            [false, [['write', 'payload'], ['write', 'yload']], true],
        ])), FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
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
PHP));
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
        $expected = [];
        foreach ($cases as [, , $requests]) {
            $expected[] = [true, array_map(static function (string $bytes): array {
                return ['write', $bytes];
            }, $requests), true, []];
        }
        $this->assertWritersSame($expected, '$cases = '.var_export($cases, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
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
PHP));
    }

    public function testProgressIsBoundedByTheRemainderRatherThanTheOriginalLength(): void
    {
        $this->assertWritersSame([
            [false, [['write', 'payload'], ['write', 'ayload']]],
            [false, [['write', 'payload'], ['write', 'yload']]],
            [false, [['write', 'payload'], ['write', 'd']]],
        ], FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$handle = \pmssTestingMemoryStreamCreate();
try {
    foreach ([[1, 7], [2, 6], [6, 2]] as $counts) {
        $GLOBALS['results'] = $counts;
        $rows[] = operationObserve($writer, [$handle, 'payload']);
    }
} finally {
    fclose($handle);
}
PHP));
    }

    /** Exercise both independently delivered implementations with identical assertions. */
    private function assertWritersSame(array $expected, string $script): void
    {
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            // Intercept only fwrite; memory-stream checks and caller cleanup remain native.
            $this->assertSame($expected, $this->pmssRunInlinePhpJson(
                $this->pmssObservationLibraryFixture('RuntimeStreamWriteCountFixture', $prefix === 'pmss'
                    ? 'scripts/lib/runtime/filesystemStream.php' : 'etc/skel/bin/pmssSupport/localFilesystem.php', <<<'PHP'
function fwrite($handle, $bytes) {
    if ($GLOBALS['results'] === []) throw new \RuntimeException('Unexpected write retry');
    return observe(['write', $bytes], array_shift($GLOBALS['results']), 'write');
}
PHP
                )
                .'$writer = '.var_export('RuntimeStreamWriteCountFixture\\'.$prefix.'StreamWriteAll', true).';'.$script), $prefix);
        }
    }
}
