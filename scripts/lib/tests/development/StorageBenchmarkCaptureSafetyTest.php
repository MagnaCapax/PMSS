<?php
/** Verify storage benchmark capture types before field decoding without running commands. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkCaptureSafetyTest extends TestCase
{
    public function testMalformedStatusesAndOutputTypesRemainUnavailableWithoutConversion(): void
    {
        $script = $this->fixture().<<<'PHP'
$captures = [[], ['rc' => 0], ['stdout' => '1048576']];
foreach ([null, false, true, '0', '0suffix', '', 0.0, 0.5, -0.5, 1, -1, 124,
    [], [0], new \stdClass()] as $status) {
    $captures[] = ['rc' => $status, 'stdout' => '1048576'];
}
// Text conversion must never run, even for an object with a plausible representation.
$text = \pmssTestingStringableValue('1048576');
foreach ([null, false, true, 1048576, 1048576.0, INF, NAN, [], ['1048576'], new \stdClass(), $text] as $output) {
    $captures[] = ['rc' => 0, 'stdout' => $output];
}
$rows = [];
foreach ($captures as $capture) {
    $GLOBALS['capture'] = $capture;
    $GLOBALS['events'] = [];
    $rows[] = [storageBenchmarkCommandFieldRead('fixture command'),
        storageBenchmarkCommandFieldRead('fixture command', true),
        storageBenchmarkDeviceSizeBytesRead('/dev/fixture'), $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 29, [null, null, null, $this->captureEvents()]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeSuccessPreservesTextIntegerBoundsAndDeviceSize(): void
    {
        $cases = [
            [" \t001048576\r\n", '001048576', '001048576', 1048576],
            [(string) PHP_INT_MAX, (string) PHP_INT_MAX, (string) PHP_INT_MAX, PHP_INT_MAX],
            ['000'.PHP_INT_MAX, '000'.PHP_INT_MAX, '000'.PHP_INT_MAX, PHP_INT_MAX],
            ['9223372036854775808', '9223372036854775808', null, null],
            [str_repeat('9', 80), str_repeat('9', 80), null, null],
            [" ext4\n", 'ext4', null, null], ['/dev/fixture', '/dev/fixture', null, null],
            ['0', '0', null, null], ['-1', '-1', null, null],
            ['', null, null, null], [" \t\r\n", null, null, null],
            ["1048\n576", null, null, null], ["1048\r576", null, null, null],
            ["\0".'1048576', null, null, null], ["1048576\0", null, null, null],
            ["1048\0".'576', null, null, null],
        ];
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['capture'] = ['rc' => 0, 'stdout' => $case[0]];
    $GLOBALS['events'] = [];
    $rows[] = [storageBenchmarkCommandFieldRead('fixture command'),
        storageBenchmarkCommandFieldRead('fixture command', true),
        storageBenchmarkDeviceSizeBytesRead('/dev/fixture'), $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as $case) $expected[] = [$case[1], $case[2], $case[3], $this->captureEvents()];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testCaptureThrowablesPropagateUnchanged(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (caseKinds(['capture' => 'capture fault']) as $type) {
    foreach ([false, true] as $positive) {
        $GLOBALS['events'] = [];
        [, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\storageBenchmarkCommandFieldRead', ['fixture command', $positive]);
        $rows[] = [$caught === $GLOBALS['faults']['capture'], $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 4, [true, [['fixture command', 30]]]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Pin command bytes and timeout independently of the capture-field decoder. */
    private function captureEvents(): array
    {
        return [['fixture command', 30], ['fixture command', 30], ["blockdev --getsize64 '/dev/fixture'", 30]];
    }

    /** Intercept scripts/lib/storageBenchmark.php captures and load its device-size consumer. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkCaptureFixture', ['observe', 'caseKinds'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssCommandCapture($command, $timeout) {
    observe([$command, $timeout], null, 'capture');
    return $GLOBALS['capture'];
}
\set_error_handler(static function ($level, $message) { throw new \ErrorException($message, 0, $level); });
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkCaptureFixture', ['storageBenchmark/device.php']);
    }
}
