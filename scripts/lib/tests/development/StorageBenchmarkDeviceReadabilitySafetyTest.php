<?php
/** Verify block-device readability evidence and probe ordering without host filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkDeviceReadabilitySafetyTest extends TestCase
{
    public function testMalformedReadabilityCannotReachTheFileTypeProbe(): void
    {
        $this->assertSame([array_fill(0, 22, [false, $this->events('readable')]), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('readable', static function ($containers) {
    $rows = [];
    foreach (array_merge([null, false, 0, 1, -1, 1.5, INF, NAN, '', '0', '1', [], ['1']], $containers) as $value) {
        $GLOBALS['readable'] = $value;
        $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkDeviceIsReadableBlock', ['/dev/fixture']);
    }
    return $rows;
}));
PHP));
    }

    public function testMalformedFileTypesCannotCertifyABlockDevice(): void
    {
        $this->assertSame([array_fill(0, 21, [false, $this->events('type')]), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('block', static function ($containers) {
    $rows = [];
    foreach (array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN, '', 'Block', 'block '], $containers) as $value) {
        $GLOBALS['type'] = $value;
        $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkDeviceIsReadableBlock', ['/dev/fixture']);
    }
    return $rows;
}));
PHP));
    }

    public function testNativeProbeResultsKeepTheirOrderAndBooleanResult(): void
    {
        $expected = [[true, $this->events('type')], [false, $this->events('readable')]];
        $expected = array_merge($expected, array_fill(0, 6, [false, $this->events('type')]));
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([[true, 'block'], [false, 'block'], [true, 'file'], [true, 'link'],
    [true, 'dir'], [true, 'fifo'], [true, 'char'], [true, false]] as [$readable, $type]) {
    $GLOBALS['readable'] = $readable; $GLOBALS['type'] = $type;
    $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkDeviceIsReadableBlock', ['/dev/fixture']);
}
echo json_encode($rows);
PHP));
    }

    public function testUnsafePathsAndRefusedSegmentsStopBeforeReadability(): void
    {
        $expected = array_fill(0, 8, [false, []]);
        $expected[] = [false, $this->events('segments')];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['', '/', '/tmp/fixture', 'dev/fixture', '-fixture', "/dev/fixt\0ure",
    "/dev/fixture\n", "/dev/\rfixture"] as $path) {
    $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkDeviceIsReadableBlock', [$path]);
}
$GLOBALS['segments'] = false;
$rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkDeviceIsReadableBlock', ['/dev/fixture']);
echo json_encode($rows);
PHP));
    }

    public function testProbeThrowablesRetainTheirIdentityAndStopLaterProbes(): void
    {
        $expected = [];
        foreach (['segments', 'readable', 'type'] as $stage) {
            $expected = array_merge($expected, array_fill(0, 2, [null, true, $this->events($stage)]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['segments', 'readable', 'type'] as $stage) foreach (caseKinds([$stage => 'probe fault']) as $kind) {
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [__NAMESPACE__.'\\storageBenchmarkDeviceIsReadableBlock', ['/dev/fixture']]);
    $rows[] = [$result, $caught === $GLOBALS['faults'][$stage], $events];
}
echo json_encode($rows);
PHP));
    }

    /** Pin the last permitted probe independently of the runtime predicate. */
    private function events(string $stage): array
    {
        $events = [['segments', '/dev/fixture', false, false], ['readable', '/dev/fixture'], ['type', '/dev/fixture']];
        return array_slice($events, 0, ['segments' => 1, 'readable' => 2, 'type' => 3][$stage]);
    }

    /** Intercept scripts/lib/storageBenchmark/device.php; no block device or command is accessed. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('BenchmarkDeviceReadabilityFixture', ['observe', 'operationObserve', 'caseKinds'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssPathSegmentsAreSafe($path, $missing, $symlinks) {
    return observe(['segments', $path, $missing, $symlinks], $GLOBALS['segments'], 'segments');
}
function is_readable($path) { return observe(['readable', $path], $GLOBALS['readable'], 'readable'); }
function filetype($path) { return observe(['type', $path], $GLOBALS['type'], 'type'); }
$GLOBALS['segments'] = $GLOBALS['readable'] = true;
$GLOBALS['type'] = 'block';
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark/device.php', 'BenchmarkDeviceReadabilityFixture');
    }
}
