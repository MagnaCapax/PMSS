<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

/** Path and mode guards in scripts/lib/runtime/filesystemStream.php precede stream acquisition. */
class RegularFileAcquisitionSafetyTest extends TestCase
{
    public function testInvalidPathsSkipAcquisitionAndValidPathsKeepTheirBytes(): void
    {
        // Only memory streams are opened; record the original path at each boundary.
        $script = \PMSS\Testing\ProcessFixture\source('RegularFileAcquisitionFixture', ['observe', 'operationObserve']).<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingStreamLeaksClose;
function clearstatcache($clear, $path) { observe(['cache', $clear, $path], null, 'cache'); }
function lstat($path) { return observe(['lstat', $path], $GLOBALS['snapshot'], 'lstat'); }
function fopen($path, $mode) {
    observe(['open', $path, $mode], null, 'open');
    return $GLOBALS['handle'] = pmssTestingMemoryStreamCreate();
}
function fstat($handle) { return observe(['fstat'], $GLOBALS['snapshot'], 'fstat'); }
PHP;
        // Exercise the real path predicate and inode matcher through the existing facade.
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystem.php',
            'RegularFileAcquisitionFixture', ['filesystemStream.php']);
        $invalid = ['', "\0", "\0/fixture/file", "/fixture/fi\0le", "/fixture/file\0", "/fixture/file\0suffix"];
        // Relative paths, literal zero and whitespace remain caller-owned policy.
        $valid = ['/fixture/file', 'relative-file', '0', '/fixture/file with spaces', " \t/fixture/file \r\n"];
        $paths = array_merge($invalid, $valid);
        // Only the first two snapshots describe native regular-file modes.
        $snapshots = [['mode' => 0100644], ['mode' => 0100600], [], ['mode' => null],
            ['mode' => false], ['mode' => true], ['mode' => (float) 0100644], ['mode' => '33188'],
            ['mode' => '0100644'], ['mode' => 'invalid'], ['mode' => []], ['mode' => [0100644]],
            ['mode' => new \stdClass()], ['mode' => 0040755], ['mode' => 0120777], ['mode' => 0010600]];
        foreach ($snapshots as &$snapshot) $snapshot += ['dev' => 1, 'ino' => 2];
        unset($snapshot);
        $script .= '$cases = '.var_export($paths, true).';$snapshots = '.var_export($snapshots, true).';'.<<<'PHP'
$results = [];
foreach ($cases as $path) {
    foreach ($snapshots as $snapshot) {
        $GLOBALS['snapshot'] = $snapshot;
        foreach ([false, true] as $supplied) {
            $GLOBALS['handle'] = null;
            $metadata = ['stale' => true];
            $result = null;
            try {
                [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssRegularFileOpenVerified',
                    [$path, $supplied ? $GLOBALS['snapshot'] : null, &$metadata]);
                // Successful acquisition transfers a live stream to the caller.
                $results[] = [$result === false, $result === $GLOBALS['handle'],
                    is_resource($GLOBALS['handle']), $metadata, $events];
            } finally {
                pmssTestingStreamLeaksClose([$GLOBALS['handle']]);
            }
        }
    }
}
echo json_encode($results);
PHP;
        $expected = [];
        foreach ($paths as $path) {
            foreach ($snapshots as $index => $snapshot) {
                foreach ([false, true] as $supplied) {
                    $validPath = in_array($path, $valid, true);
                    $accepted = $validPath && $index < 2;
                    $events = [];
                    if ($validPath && !$supplied) $events = [['cache', true, $path], ['lstat', $path]];
                    if ($accepted) {
                        $events[] = ['open', $path, 'rbn'];
                        $events[] = ['fstat'];
                    }
                    $expected[] = [!$accepted, $accepted, $accepted,
                        $accepted ? $snapshot : null, $events];
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
