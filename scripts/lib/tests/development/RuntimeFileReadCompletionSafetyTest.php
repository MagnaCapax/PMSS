<?php
/** Verify regular-file read completion and metadata publication with isolated stream faults. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeFileReadCompletionSafetyTest extends TestCase
{
    public function testContentsAndMetadataRequireSuccessfulClosure(): void
    {
        $cases = $expected = [];
        foreach ([false, true] as $bounded) {
            foreach (['kept', '', "raw\0bytes\n"] as $bytes) {
                foreach ([true, false, 'exception', 'error'] as $close) {
                    foreach ([true, false, 'ke', 'keptmore', 'exception', 'error'] as $read) {
                        $contents = $read === true ? $bytes : $read;
                        $valid = $close === true && !in_array($read, [false, 'exception', 'error'], true)
                            && (!$bounded || strlen($contents) === strlen($bytes));
                        $stat = ['mode' => 0100600, 'nlink' => 1, 'dev' => 7, 'ino' => 19,
                            'uid' => 17, 'size' => strlen($bytes)];
                        $cases[] = [$bytes, $stat, $bounded ? 16 : null, $close, $read];
                        $expected[] = [$valid ? $contents : null, $valid ? $stat : null, true,
                            ['open', 'read', 'close'], false];
                    }
                }
            }
        }
        // Intercept every path probe and acquisition; only private memory streams are opened.
        $script = \PMSS\Testing\ProcessFixture\source('RuntimeReadCompletionFixture', ['observe', 'releaseThenObserve']).'require_once '.
            var_export($this->pmssRepoPath('scripts/lib/runtime/filesystem.php'), true).";\n";
        $script .= <<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingStreamOperationCapture;
function clearstatcache($clear, $path) {}
function lstat($path) { return $GLOBALS['stat']; }
function pmssRegularFileOpenVerified($path, $entry, &$opened) {
    $opened = $GLOBALS['stat'];
    observe('open');
    return $GLOBALS['handles'][] = pmssTestingMemoryStreamCreate($GLOBALS['bytes']);
}
function stream_get_contents($handle, $length = -1) {
    observe('read');
    if ($GLOBALS['readResult'] !== true) return $GLOBALS['readResult'];
    return \stream_get_contents($handle, $length);
}
function fclose($handle) { return releaseThenObserve('close', $handle, $GLOBALS['closeResult'] === true); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystemRead.php', 'RuntimeReadCompletionFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$bytes, $stat, $limit, $close, $read]) {
    $closeResult = $close === 'exception' ? new \RuntimeException('close') : ($close === 'error' ? new \Error('close') : $close);
    $readResult = $read === 'exception' ? new \RuntimeException('read') : ($read === 'error' ? new \Error('read') : $read);
    $GLOBALS['bytes'] = $bytes;
    $GLOBALS['stat'] = $stat;
    $GLOBALS['readResult'] = $readResult;
    $GLOBALS['faults'] = ['read' => $readResult instanceof \Throwable ? $readResult : null,
        'close' => $closeResult instanceof \Throwable ? $closeResult : null];
    $GLOBALS['closeResult'] = $closeResult;
    $GLOBALS['events'] = $GLOBALS['handles'] = [];
    $metadata = ['stale' => true];
    [$value, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRegularFileRead',
        $GLOBALS['handles'], ['/fixture/record', null, $limit, &$metadata]);
    $expectedFailure = $closeResult instanceof \Throwable ? $closeResult
        : ($readResult instanceof \Throwable ? $readResult : null);
    $rows[] = [$value, $metadata, $caught === $expectedFailure,
        $GLOBALS['events'], (bool) $live];
}
echo json_encode($rows);
PHP;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
