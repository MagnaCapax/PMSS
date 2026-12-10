<?php
/** Verify size and closure evidence in scripts/lib/runtime/filesystemRead.php without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeFileReadMetadataSafetyTest extends TestCase
{
    public function testMalformedSizesCloseWithoutReadingOrPublishingMetadata(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('4', static function ($containers) {
    $rows = [];
    foreach (array_merge(['missing', null, false, true, -1, PHP_INT_MIN, 0.0, 4.0, 1.5,
        INF, -INF, NAN, '', '0', '4', '-1', 'size', 17, PHP_INT_MAX], array_values($containers)) as $size) {
        $rows[] = readObserve($size);
    }
    return $rows;
}));
PHP;
        // Even plausible numeric strings and conversion objects must not reach comparison or reading.
        $this->assertSame([array_fill(0, 28, [null, null, false, ['open', 'close'], 0, true]),
            true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeSizesRetainEmptyExactLimitAndBinaryReads(): void
    {
        $events = ['open', ['read', 17], 'close'];
        $cases = $expected = [];
        foreach ([['', 0, true], ['data', 4, true], [str_repeat('x', 16), 16, true], ["raw\0bytes\n", 10, true],
            ['data', 0, false], ['data', 3, false], ['data', 5, false]] as [$bytes, $size, $accepted]) {
            $cases[] = [$size, 16, true, $bytes];
            $expected[] = [$accepted ? $bytes : null, $accepted ? $size : null, $accepted, $events, 0, true];
        }
        // Unbounded pseudo-files may have zero or unavailable sizes despite containing bytes.
        foreach ([0, 'missing'] as $size) {
            $cases[] = [$size, null];
            $expected[] = ['data', $size === 'missing' ? null : $size, true, ['open', ['read', -1], 'close'], 0, true];
        }
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $arguments) $rows[] = readObserve(...$arguments);
echo json_encode($rows);
PHP;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testMalformedClosureResultsCannotPublishEitherReadPolicy(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('true', static function ($containers) {
    $rows = [];
    foreach (array_merge([false, null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'true'],
        array_values($containers)) as $close) {
        foreach ([16, null] as $limit) $rows[] = readObserve(4, $limit, $close);
    }
    return $rows;
}));
PHP;
        $pair = [];
        foreach ([17, -1] as $length) $pair[] = [null, null, false, ['open', ['read', $length], 'close'], 0, true];
        $this->assertSame([array_merge(...array_fill(0, 23, $pair)), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept acquisition, reads and closure; the shared helper detects leaks before cleanup. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('RuntimeReadMetadataFixture', ['observe'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime/filesystem.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function clearstatcache($clear, $path) {}
function lstat($path) { return ['mode' => 0100600, 'nlink' => 1]; }
function pmssRegularFileOpenVerified($path, $entry, &$opened) {
    $opened = $GLOBALS['stat'];
    observe('open');
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate($GLOBALS['bytes']);
}
function stream_get_contents($handle, $length = -1) {
    observe(['read', $length]);
    return \stream_get_contents($handle, $length);
}
function fclose($handle) {
    \pmssTestingMemoryStreamClose($handle, $GLOBALS['events'], null, true, 'close');
    return $GLOBALS['close'];
}
function readObserve($size, $limit = 16, $close = true, $bytes = 'data') {
    $GLOBALS['stat'] = ['mode' => 0100600, 'nlink' => 1, 'dev' => 7, 'ino' => 19, 'uid' => 17];
    if ($size !== 'missing') $GLOBALS['stat']['size'] = $size;
    $GLOBALS['bytes'] = $bytes;
    $GLOBALS['close'] = $close;
    $GLOBALS['events'] = $GLOBALS['handles'] = [];
    $metadata = ['stale' => true];
    [$value, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRegularFileRead',
        $GLOBALS['handles'], ['/fixture/record', null, $limit, &$metadata]);
    return [$value, $metadata['size'] ?? null, $metadata === $GLOBALS['stat'],
        $GLOBALS['events'], $live, $caught === null];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/runtime/filesystemRead.php', 'RuntimeReadMetadataFixture');
    }
}
