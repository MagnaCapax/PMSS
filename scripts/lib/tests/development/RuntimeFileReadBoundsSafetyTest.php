<?php
/** Verify bounded read growth, truncation and cleanup in scripts/lib/runtime/filesystemRead.php. */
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
            $stat = ['mode' => 0100600, 'nlink' => 1, 'size' => $size];
            $events = ['open'];
            if ($consumed !== null) $events[] = ['read', $limit + 1];
            $events[] = ['close', $consumed ?? 0];
            $expected[] = [$contents, $contents === null ? null : $stat, $events, 0, true];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson(
            $this->pmssObservationFixture('RuntimeReadBoundsFixture', 'scripts/lib/runtime/filesystemRead.php',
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
    // Exercise the public bounded reader; all pathname I/O is intercepted above.
    [$value, $caught, $live] = \pmssTestingStreamOperationCapture(
        __NAMESPACE__.'\\pmssReadRegularFileContentsVerified', $GLOBALS['handles'],
        ['/fixture/record', null, $limit, &$metadata]);
    $rows[] = [$value, $metadata, $GLOBALS['events'], $live, $caught === null];
PHP)));
    }
}
