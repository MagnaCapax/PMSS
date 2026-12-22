<?php
/** Verify regular-file read completion and metadata publication with isolated stream faults. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class RuntimeFileReadCompletionSafetyTest extends InputObservationTestCase
{
    public function testContentsAndMetadataRequireSuccessfulClosure(): void
    {
        $cases = $expected = [];
        foreach ([[false, false], [false, true], [true, false], [true, true]] as [$bounded, $retired]) {
            foreach (['kept', '', "raw\0bytes\n"] as $bytes) {
                foreach ([true, false, 'exception', 'error'] as $close) {
                    foreach ([true, false, 'ke', 'keptmore', 'exception', 'error'] as $read) {
                        $contents = $read === true ? $bytes : $read;
                        $valid = !$retired && $close === true && !in_array($read, [false, 'exception', 'error'], true)
                            && (!$bounded || strlen($contents) === strlen($bytes));
                        $stat = ['mode' => 0100600, 'nlink' => 1, 'dev' => 7, 'ino' => 19,
                            'uid' => 17, 'size' => strlen($bytes)];
                        $cases[] = [$bytes, $stat, $bounded ? 16 : null, $close, $read, $retired];
                        $expected[] = [$valid ? $contents : null, $valid ? $stat : null, true,
                            $retired ? ['open', 'read'] : ['open', 'read', 'close'], false];
                    }
                }
            }
        }
        // Intercept every path probe and acquisition; only private memory streams are opened.
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture()
            .\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$bytes, $stat, $limit, $close, $read, $retired] = $case;
    $opened = $stat;
    $closeResult = $close === 'exception' ? new \RuntimeException('close') : ($close === 'error' ? new \Error('close') : $close);
    $readResult = $read === 'exception' ? new \RuntimeException('read') : ($read === 'error' ? new \Error('read') : $read);
    $GLOBALS['faults'] = ['read' => $readResult instanceof \Throwable ? $readResult : null,
        'close' => $closeResult instanceof \Throwable ? $closeResult : null];
    $GLOBALS['events'] = $GLOBALS['handles'] = [];
    $metadata = ['stale' => true];
    [$value, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRegularFileRead',
        $GLOBALS['handles'], ['/fixture/record', null, $limit, &$metadata]);
    $expectedFailure = !$retired && $closeResult instanceof \Throwable ? $closeResult
        : ($readResult instanceof \Throwable ? $readResult : null);
    $rows[] = [$value, $metadata, $caught === $expectedFailure,
        $GLOBALS['events'], (bool) $live];
PHP)));
    }

    public function testRejectedOpenedMetadataStillClosesAndPreservesCloseFaults(): void
    {
        $stat = ['mode' => 0100600, 'nlink' => 1, 'size' => 4];
        $snapshots = [];
        // Type and link refusals apply to both policies; size refusals apply only to bounded reads.
        foreach ([null, false, [], ['nlink' => 1], ['mode' => 0100600],
            array_replace($stat, ['mode' => 0040700]), array_replace($stat, ['nlink' => 2])] as $opened) {
            foreach ([null, 16] as $limit) $snapshots[] = [$opened, $limit];
        }
        $snapshots[] = [['mode' => 0100600, 'nlink' => 1], 16];
        foreach ([null, false, true, -1, 0.0, 4.0, '4', [], 17, PHP_INT_MAX] as $size) {
            $snapshots[] = [array_replace($stat, ['size' => $size]), 16];
        }
        // Unbounded readers also reject a known oversized inode before reading, even if close fails.
        foreach ([33554433, PHP_INT_MAX] as $size) {
            $snapshots[] = [array_replace($stat, ['size' => $size]), null];
        }
        $cases = [];
        foreach ($snapshots as [$opened, $limit]) {
            foreach ([true, false, null, 0, 1, '1', 'exception', 'error'] as $close) {
                $cases[] = [$opened, $limit, $close];
            }
        }
        $this->assertSame(array_fill(0, count($cases), [null, null, true, ['open', 'close'], false]),
            $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$opened, $limit, $close] = $case;
    $stat = ['mode' => 0100600, 'nlink' => 1, 'size' => 4];
    $bytes = 'data'; $retired = false;
    $closeResult = $close === 'exception' ? new \RuntimeException('close') : ($close === 'error' ? new \Error('close') : $close);
    // A read is forbidden after rejection, including when its cleanup will also throw.
    $readResult = new \Error('rejected metadata reached read');
    $GLOBALS['faults'] = ['read' => $readResult, 'close' => $closeResult instanceof \Throwable ? $closeResult : null];
    $GLOBALS['events'] = $GLOBALS['handles'] = [];
    $metadata = ['stale' => true];
    [$value, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRegularFileRead',
        $GLOBALS['handles'], ['/fixture/record', null, $limit, &$metadata]);
    $rows[] = [$value, $metadata, $caught === $GLOBALS['faults']['close'], $GLOBALS['events'], (bool) $live];
PHP)));
    }

    /** Keep pathname evidence valid while varying the acquired stream's metadata and closure. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('RuntimeReadCompletionFixture', 'scripts/lib/runtime/filesystemRead.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime/filesystem.php'), true).";\n".<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingStreamOperationCapture;
function clearstatcache($clear, $path) {}
function lstat($path) { return $GLOBALS['stat']; }
function pmssRegularFileOpenVerified($path, $entry, &$opened) {
    $opened = $GLOBALS['opened'];
    observe('open');
    return $GLOBALS['handles'][] = pmssTestingMemoryStreamCreate($GLOBALS['bytes']);
}
function stream_get_contents($handle, $length = -1) {
    $contents = $GLOBALS['readResult'] === true ? \stream_get_contents($handle, $length) : $GLOBALS['readResult'];
    // Retire before returning or throwing; cleanup must not re-close an invalid handle.
    if ($GLOBALS['retired']) \fclose($handle);
    observe('read');
    return $contents;
}
function fclose($handle) { return releaseThenObserve('close', $handle, $GLOBALS['closeResult']); }
PHP, ['observe', 'releaseThenObserve']);
    }
}
