<?php
/** Verify meminfo capture shapes and counter ordering without reading host files. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class RuntimeMeminfoCaptureSafetyTest extends InputObservationTestCase
{
    public function testMalformedCapturesCannotSupplyOrOverwriteMemoryCounters(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
$bad = [null, false, true, 0, 1, 0.5, '2048', [], [1 => 'MemTotal'], [2 => '2048']];
$cases = $bad;
foreach (\pmssTestingFieldMutations([1 => 'MemTotal', 2 => '2048'], [1, 2],
    [null, false, true, 0, 1, 0.5, [], ['2048']]) as [, $capture]) $cases[] = $capture;
$valid = true;
foreach ($cases as $captures) {
    foreach ([
        [['MemTotal: 2048 kB'], [], 0],
        [['MemTotal: 1024 kB', 'MemTotal: 2048 kB'], ['MemTotal' => 1024], 1],
        [['MemTotal: 2048 kB', 'MemTotal: 4096 kB'], ['MemTotal' => 4096], 4],
    ] as [$middle, $expected, $mib]) {
        $lines = array_merge(['MemFree: 512 kB'], $middle, ['HugePages_Total: 0']);
        $valid = $valid && pmssProcMeminfoFieldsRead('/fixture/meminfo')
            === ['MemFree' => 512] + $expected + ['HugePages_Total' => 0]
            && pmssProcMeminfoTotalMiBRead('/fixture/meminfo') === $mib;
    }
}
echo json_encode([$valid]);
PHP));
    }

    public function testCaptureContainersNeverInvokeHooksOrConsumeStreams(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
$lines = ['MemTotal: 2048 kB'];
echo json_encode(\pmssTestingTextContainerCapture('2048', static function ($containers, $stream) {
    $containers[] = new class extends \ArrayObject {
        public function offsetExists($key): bool { throw new \Error('unexpected offset probe'); }
    };
    foreach ($containers as $value) {
        foreach ([$value, [1 => $value, 2 => '2048'], [1 => 'MemTotal', 2 => $value]] as $capture) {
            $GLOBALS['captures'] = $capture;
            if (pmssProcMeminfoFieldsRead('/fixture/meminfo') !== []
                || pmssProcMeminfoTotalMiBRead('/fixture/meminfo') !== 0) return false;
        }
    }
    return ftell($stream) === 0;
}));
PHP));
    }

    public function testNativeCapturesKeepUnitsBoundsZeroesAndDuplicateOrdering(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$valid = true;
foreach ([
    [[], [], 0],
    [['MemTotal: 0002048 kB', 'MemFree: 0 kB'], ['MemTotal' => 2048, 'MemFree' => 0], 2],
    [["MemTotal:\t4096 \t kB\r", 'HugePages_Total: 0002'], ['MemTotal' => 4096, 'HugePages_Total' => 2], 4],
    [['MemFree: 512', 'MemTotal: 2048', 'MemTotal: 4096 kB'], ['MemFree' => 512, 'MemTotal' => 4096], 4],
    [['MemTotal: 2048 kB', 'MemTotal: '.PHP_INT_MAX.'0 kB'], ['MemTotal' => 2048], 2],
    [['MemFree: '.PHP_INT_MAX.' kB'], ['MemFree' => PHP_INT_MAX], 0],
    [["MemTotal: 2048 kB\0", 'MemFree: 512 kB', 'MemTotal: nope'], ['MemFree' => 512], 0],
    [['MemTotal: 0 kB', 'HugePages_Total: 0'], ['MemTotal' => 0, 'HugePages_Total' => 0], 0],
] as [$lines, $expected, $mib]) {
    $valid = $valid && pmssProcMeminfoFieldsRead('/fixture/meminfo') === $expected
        && pmssProcMeminfoTotalMiBRead('/fixture/meminfo') === $mib;
}
echo json_encode([$valid]);
PHP));
    }

    public function testObservationThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$lines = ['MemTotal: 2048 kB'];
$valid = true;
foreach (['read', 'match'] as $phase) foreach ([new \RuntimeException('meminfo fault'), new \Error('meminfo fault')] as $failure) {
    $GLOBALS['faults'] = [$phase => $failure];
    foreach (['pmssProcMeminfoFieldsRead', 'pmssProcMeminfoTotalMiBRead'] as $function) {
        [[, $caught], $events] = operationObserve('pmssTestingOperationCapture', [__NAMESPACE__.'\\'.$function, ['/fixture/meminfo']]);
        $expected = [['read', '/fixture/meminfo']];
        if ($phase === 'match') $expected[] = ['match', 'MemTotal: 2048 kB'];
        $valid = $valid && $caught === $failure && $events === $expected;
    }
}
echo json_encode([$valid]);
PHP));
    }

    /** Intercept scripts/lib/runtime/filesystemHost.php reads and matching in the child namespace. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeMeminfoCaptureFixture', 'scripts/lib/runtime/filesystemHost.php', <<<'PHP'
$override = false;
$captures = null;
$lines = $GLOBALS['faults'] = [];
function pmssReadRegularFileNonEmptyLines($path) {
    return observe(['read', $path], $GLOBALS['lines'], 'read');
}
function preg_match($pattern, $subject, &$matches = null) {
    observe(['match', $subject], null, 'match');
    $result = \preg_match($pattern, $subject, $matches);
    if ($GLOBALS['override'] && $subject === 'MemTotal: 2048 kB') $matches = $GLOBALS['captures'];
    return $result;
}
PHP
            , ['observe', 'operationObserve'], ['values.php']);
    }
}
