<?php
/** Verify bounded and capped read growth, truncation and cleanup in scripts/lib/runtime/filesystemRead.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class RuntimeFileReadBoundsSafetyTest extends InputObservationTestCase
{
    public function testChangedContentsCannotEscapeSnapshotLengthOrByteLimit(): void
    {
        // Expected contents and consumed bytes are explicit; null consumption means no read is allowed.
        $cases = [
            ['', 0, 1, '', 0],
            ['0', 1, 1, '0', 1],
            ['a', 1, 1, 'a', 1],
            ['', 1, 1, null, 0],
            ['a', 0, 1, null, 1],
            ['ab', 1, 1, null, 2],
            ['abcdefgh', 1, 1, null, 2],
            ['abc', 3, 4, 'abc', 3],
            ['abcd', 4, 4, 'abcd', 4],
            ['abc', 4, 4, null, 3],
            ['abcde', 4, 4, null, 5],
            ['abcdefgh', 4, 4, null, 5],
            // An already-oversized snapshot is refused before consuming even one byte.
            ['abcd', 4, 3, null, null],
            ['abcde', 5, 4, null, null],
            ['', 5, 4, null, null],
            ["a\0b\n", 4, 4, "a\0b\n", 4],
            [str_repeat('x', 16), 16, 16, str_repeat('x', 16), 16],
            [str_repeat('x', 17), 16, 16, null, 17],
            [str_repeat('x', 64), 16, 16, null, 17],
        ];
        $expected = [];
        foreach ($cases as [, $size, $limit, $contents, $consumed]) {
            $events = ['open'];
            if ($consumed !== null) $events[] = ['read', $limit + 1];
            $events[] = ['close', $consumed ?? 0];
            $expected[] = [$contents, $contents === null ? null : ['mode' => 0100600, 'nlink' => 1, 'size' => $size],
                $events, 0, true];
        }
        $this->assertSame($expected, $this->runCases($cases));
    }

    public function testUnboundedGrowthStopsAtTheCapDespiteSmallReportedSizes(): void
    {
        // A child-only eight-byte cap exercises real reads without allocating production-sized payloads.
        $cases = [
            ['', 0, null, '', 0],
            ['a', 0, null, 'a', 1],
            ['abcdefgh', 0, null, 'abcdefgh', 8],
            ['abcdefghi', 0, null, null, 9],
            [str_repeat('x', 64), 0, null, null, 9],
            ['abcdefghi', 7, null, null, 9],
            ['abcdefgh', 8, null, 'abcdefgh', 8],
            ['abc', 8, null, 'abc', 3],
            ['', 8, null, '', 0],
            ["a\0b\n", 0, null, "a\0b\n", 4],
            ['', 9, null, null, null],
            ['abcdefgh', 9, null, null, null],
            ['', PHP_INT_MAX, null, null, null],
        ];
        $expected = [];
        foreach ($cases as [, $size, , $contents, $consumed]) {
            $events = $consumed === null ? ['open'] : ['open', ['read', 9]];
            $events[] = ['close', $consumed ?? 0];
            $expected[] = [$contents, $contents === null ? null : ['mode' => 0100600, 'nlink' => 1, 'size' => $size],
                $events, 0, true];
        }
        $this->assertSame($expected, $this->runCases($cases, true));
    }

    /** Observe actual byte consumption and closure while intercepting every pathname operation. */
    private function runCases(array $cases, bool $smallCap = false): array
    {
        return $this->pmssRunInlinePhpJson(
            $this->pmssObservationFixture('RuntimeReadBoundsFixture', 'scripts/lib/runtime/filesystemRead.php',
            ($smallCap ? "define('PMSS_REGULAR_FILE_READ_CAP_BYTES', 8);" : '').
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime/filesystem.php'), true).';'.<<<'PHP'
function clearstatcache($clear, $path) {}
function lstat($path) { return $GLOBALS['stat']; }
function pmssRegularFileOpenVerified($path, $entry, &$opened) {
    $opened = $GLOBALS['stat'];
    observe('open');
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate($GLOBALS['bytes']);
}
function stream_get_contents($handle, $length = -1) {
    observe(['read', $length], null, 'read');
    return \stream_get_contents($handle, $length);
}
function fclose($handle) {
    // Measure before closure so overconsumption and skipped reads remain observable.
    $position = \ftell($handle);
    \fclose($handle);
    observe(['close', $position], null, 'close');
    return true;
}
PHP
            ).\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$bytes, $size, $limit] = $case;
    $GLOBALS['stat'] = ['mode' => 0100600, 'nlink' => 1, 'size' => $size];
    $GLOBALS['events'] = $GLOBALS['handles'] = [];
    $metadata = ['stale' => true];
    // Keep the public bounded entrypoint; null selects the shared reader's pseudo-file policy.
    $reader = $limit === null ? 'pmssRegularFileRead' : 'pmssReadRegularFileContentsVerified';
    [$value, $caught, $live] = \pmssTestingStreamOperationCapture(
        __NAMESPACE__.'\\'.$reader, $GLOBALS['handles'],
        ['/fixture/record', null, $limit, &$metadata]);
    $rows[] = [$value, $metadata, $GLOBALS['events'], $live, $caught === null];
PHP));
    }
}
