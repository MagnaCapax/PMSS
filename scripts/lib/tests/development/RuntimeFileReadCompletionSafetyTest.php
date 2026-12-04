<?php
/** Verify regular-file read completion and metadata publication with isolated stream faults. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeFileReadCompletionSafetyTest extends TestCase
{
    public function testContentsAndMetadataRequireSuccessfulClosure(): void
    {
        // Intercept every path probe and acquisition; only private memory streams are opened.
        $script = \PMSS\Testing\ProcessFixture\source('RuntimeReadCompletionFixture', ['observe']).'require_once '.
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
function fclose($handle) {
    return \pmssTestingMemoryStreamClose($handle, $GLOBALS['events'],
        $GLOBALS['closeResult'] instanceof \Throwable ? $GLOBALS['closeResult'] : null, $GLOBALS['closeResult'] === true, 'close');
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystemRead.php', 'RuntimeReadCompletionFixture');
        $script .= <<<'PHP'
$rows = [];
foreach ([false, true] as $bounded) {
    foreach (['kept', '', "raw\0bytes\n"] as $bytes) {
        foreach ([true, false, new \RuntimeException('close'), new \Error('close')] as $closeResult) {
            foreach ([true, false, 'ke', 'keptmore', new \RuntimeException('read'), new \Error('read')] as $readResult) {
                $GLOBALS['bytes'] = $bytes;
                $GLOBALS['stat'] = ['mode' => 0100600, 'nlink' => 1, 'dev' => 7, 'ino' => 19,
                    'uid' => 17, 'size' => strlen($bytes)];
                $GLOBALS['readResult'] = $readResult;
                $GLOBALS['faults'] = ['read' => $readResult instanceof \Throwable ? $readResult : null];
                $GLOBALS['closeResult'] = $closeResult;
                $GLOBALS['events'] = $GLOBALS['handles'] = [];
                $metadata = ['stale' => true];
                [$value, $caught, $live] = pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRegularFileRead',
                    $GLOBALS['handles'], ['/fixture/record', null, $bounded ? 16 : null, &$metadata]);
                $expectedFailure = $closeResult instanceof \Throwable ? $closeResult
                    : ($readResult instanceof \Throwable ? $readResult : null);
                $rows[] = [$value, $metadata, $caught === $expectedFailure,
                    $GLOBALS['events'], (bool) $live];
            }
        }
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([false, true] as $bounded) {
            foreach (['kept', '', "raw\0bytes\n"] as $bytes) {
                foreach (['true', 'false', 'exception', 'error'] as $close) {
                    foreach ([true, false, 'ke', 'keptmore', 'exception', 'error'] as $read) {
                        $contents = $read === true ? $bytes : $read;
                        $valid = $close === 'true' && !in_array($read, [false, 'exception', 'error'], true)
                            && (!$bounded || strlen($contents) === strlen($bytes));
                        $stat = ['mode' => 0100600, 'nlink' => 1, 'dev' => 7, 'ino' => 19,
                            'uid' => 17, 'size' => strlen($bytes)];
                        $expected[] = [$valid ? $contents : null, $valid ? $stat : null, true,
                            ['open', 'read', 'close'], false];
                    }
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
