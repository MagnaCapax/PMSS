<?php
/** Verify size capture shapes in scripts/lib/runtime/values.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

class RuntimeSizeCaptureSafetyTest extends TextContainerTestCase
{
    public function testMalformedCaptureContainersAndMissingFieldsRemainUnavailable(): void
    {
        $this->assertSame(array_fill(0, 12, null), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$offsets = new class extends \ArrayObject {
    public function offsetExists($key): bool { throw new \RuntimeException('Unexpected offset inspection'); }
};
foreach ([null, false, true, 1, 1.5, '1M', [], [1 => '1'], [2 => 'M'],
    new \ArrayObject([1 => '1', 2 => 'M']), $offsets, new \stdClass()] as $captures) {
    $rows[] = pmssParseSizeToBytes('1M');
}
PHP)));
    }

    public function testMalformedMagnitudeAndUnitFieldsCannotBecomeSizes(): void
    {
        $this->assertSame(array_fill(0, 18, null), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (\pmssTestingFieldMutations([1 => '1', 2 => 'M'], [1, 2],
    [null, false, true, 0, 1, 1.5, [], ['1'], ['unit' => 'M']]) as [, $captures]) {
    $rows[] = pmssParseSizeToBytes('1M');
}
PHP)));
    }

    public function testCaptureContainersAreNeverConvertedOrConsumed(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunTextContainerFixture(
            $this->fixture().'$override = true;', '1', <<<'PHP'
    foreach ($containers as $value) {
        foreach ([$value, [1 => $value, 2 => 'M'], [1 => '1', 2 => $value]] as $captures) {
            $GLOBALS['captures'] = $captures;
            if (pmssParseSizeToBytes('1M') !== null) return false;
        }
    }
    return ftell($stream) === 0;
PHP));
    }

    public function testNativeCapturesKeepUnitsOptionsZeroAndMiBProjection(): void
    {
        $this->assertSame([[0.0, 12.0, 1572864.0, 2048.0, 1024.0, 1073741824.0,
            1152921504606846976.0, null, null, null, null], [500, 1, 1, -1]],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([['0', false, false], ['00012', true, true], [" \t1.5 MiB\r\n", false, false],
    ['2 kb', false, false], ['1Ki', false, true], ['1G', true, true], ['1 EiB', false, false],
    ['1.5M', true, true], ['1Ki', false, false], [str_repeat('9', 400).' MiB', false, false],
    ["1M\0", false, false]] as [$raw, $whole, $bare]) $rows[] = pmssParseSizeToBytes($raw, $whole, $bare);
echo json_encode([$rows, array_map(__NAMESPACE__.'\\pmssParseSizeToMiB',
    ['500M', '1024K', '0.5M', '-1048576'])], JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    public function testMatcherThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame([true, true], $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([new \RuntimeException('matcher fault'), new \Error('matcher fault')] as $fault) {
    [, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssParseSizeToBytes', ['1M']);
    $rows[] = $caught === $fault;
}
PHP)));
    }

    /** Replace captures after native success; preserve the real parser and warning promotion. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeSizeCaptureFixture', 'scripts/lib/runtime/values.php', <<<'PHP'
$override = false;
$captures = null;
$fault = null;
PHP
            .\pmssTestingMatcherCaptureSource('$GLOBALS[\'override\']',
                'if ($GLOBALS[\'fault\'] !== null) throw $GLOBALS[\'fault\'];')
        , ['operationObserve']);
    }
}
