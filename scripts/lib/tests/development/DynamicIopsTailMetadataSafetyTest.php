<?php
/** Verify opened-size boundaries in scripts/lib/cgroup/dynamicIopsShadow.php without host log access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class DynamicIopsTailMetadataSafetyTest extends TestCase
{
    public function testMalformedOpenedSizesCloseBeforeSeekingOrReading(): void
    {
        $script = <<<'PHP'
$rows = [];
$sizes = [null, false, true, -1, PHP_INT_MIN, 0.0, 1.0, 1.5, INF, -INF, NAN,
    '', '0', '65536', [], [1], new \stdClass()];
foreach (array_merge([[]], array_map(static function ($size) { return ['size' => $size]; }, $sizes)) as $opened) {
    $GLOBALS['opened'] = $opened;
    $rows[] = runTail();
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 18, [[], true, ['open', 'close'], 0]),
            $this->pmssRunInlinePhpJson($this->fixture().$script));
    }

    public function testNativeSizesRetainTailOffsetsAndCompleteRecordSelection(): void
    {
        $cases = [
            [0, '', [], 0],
            [1, "\n", [''], 0],
            [9, "one\ntwo\nx", ['one', 'two'], 0],
            [65535, "one\ntwo\nx", ['one', 'two'], 0],
            [65536, "one\ntwo\nx", ['one', 'two'], 0],
            [65537, "xone\ntwo\nx", ['two'], 1],
            [65538, "xxone\ntwo\nx", ['two'], 2],
        ];
        $script = '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$size, $bytes]) {
    $GLOBALS['opened'] = ['size' => $size];
    $GLOBALS['bytes'] = $bytes;
    $rows[] = runTail();
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [, , $lines, $offset]) {
            $expected[] = [$lines, true, ['open', ['seek', $offset], ['read', 65536], 'close'], 0];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().$script));
    }

    /** Closure must confirm acquisition before either full or bounded tails become evidence. */
    public function testFailedAndMalformedCloseResultsDiscardReadRecords(): void
    {
        $script = <<<'PHP'
$rows = [];
foreach ([0, 65537] as $size) {
    $GLOBALS['opened'] = ['size' => $size];
    $GLOBALS['bytes'] = "one\ntwo\npartial";
    foreach ([false, null, 0, 1, -1, 0.0, 1.0, 1.5, INF, NAN, '', '1', 'true', [], [true], new \stdClass()] as $closed) {
        $GLOBALS['closed'] = $closed;
        $rows[] = runTail();
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([0, 1] as $offset) {
            $expected = array_merge($expected, array_fill(0, 16,
                [[], true, ['open', ['seek', $offset], ['read', 65536], 'close'], 0]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().$script));
    }

    public function testRefusedSeeksAndThrowablesStillReleaseTheStream(): void
    {
        $script = <<<'PHP'
$rows = [];
foreach ([-1, false, '0'] as $status) {
    $GLOBALS['opened'] = ['size' => PHP_INT_MAX];
    $GLOBALS['seekStatus'] = $status;
    $rows[] = runTail();
}
unset($GLOBALS['seekStatus']);
$GLOBALS['closed'] = false;
foreach (['seek', 'read', 'close'] as $phase) {
    foreach ([new \RuntimeException($phase), new \Error($phase)] as $failure) {
        $GLOBALS['opened'] = ['size' => 0];
        $rows[] = runTail([$phase => $failure], $failure);
    }
}
echo json_encode($rows);
PHP;
        $expected = array_fill(0, 3, [[], true, ['open', ['seek', PHP_INT_MAX - 65536], 'close'], 0]);
        foreach (['seek', 'read', 'close'] as $phase) {
            $events = ['open', ['seek', 0]];
            if ($phase !== 'seek') $events[] = ['read', 65536];
            $events[] = 'close';
            array_push($expected, [null, true, $events, 0], [null, true, $events, 0]);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().$script));
    }

    /** Intercept acquisition and metadata; native I/O touches private memory streams only. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('DynamicIopsTailMetadataFixture', ['observe', 'releaseThenObserve']).<<<'PHP'
function pmssPathTargetIsSafe(...$args) { return true; }
function lstat($path) { return ['mode' => 0100600, 'nlink' => 1]; }
function pmssRegularFileOpenVerified($path, $stat, &$opened) {
    $opened = $GLOBALS['opened'];
    return observe('open', $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate($GLOBALS['bytes'] ?? ''));
}
function fseek($handle, $offset) {
    observe(['seek', $offset], null, 'seek');
    return $GLOBALS['seekStatus'] ?? \fseek($handle, $offset);
}
function stream_get_contents($handle, $length) {
    observe(['read', $length], null, 'read');
    return \stream_get_contents($handle, $length);
}
function fclose($handle) {
    return releaseThenObserve('close', $handle, array_key_exists('closed', $GLOBALS) ? $GLOBALS['closed'] : true);
}
function runTail(array $faults = [], $expectedFailure = null): array {
    $GLOBALS['events'] = $GLOBALS['handles'] = [];
    $GLOBALS['faults'] = $faults;
    [$value, $caught, $live] = \pmssTestingStreamOperationCapture(
        __NAMESPACE__.'\\pmssDynamicIopsTailLines', $GLOBALS['handles'], ['/fixture/history']);
    return [$value, $caught === $expectedFailure, $GLOBALS['events'], $live];
}
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/filesystem.php', 'DynamicIopsTailMetadataFixture')
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/cgroup/dynamicIopsShadow.php', 'DynamicIopsTailMetadataFixture');
    }
}
