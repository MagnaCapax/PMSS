<?php
/** Guard SMART health and NVMe temperature captures with hermetic matcher observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

class StorageHealthDeviceCaptureSafetyTest extends InputObservationTestCase
{
    /** A native match result cannot authorize offsets on a non-array capture container. */
    public function testMalformedContainersCannotInspectOffsetsOrCertifyHealthOrTemperature(): void
    {
        $this->assertSame([array_fill(0, 11, ['UNKNOWN', 2, ['health_unknown', 'pending_sectors']]),
            array_fill(0, 11, [null, 1, ['nvme_critical_warning']])], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$offsets = new class extends \ArrayObject {
    public function offsetExists($key): bool { throw new \RuntimeException('Unexpected offset inspection'); }
};
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['smart', 'nvme'] as $kind) {
    $results = [];
    foreach ([null, false, true, 0, 1, 1.5, '', 'capture', new \stdClass,
        new \ArrayObject([1 => '343', 2 => 'K']), $offsets] as $capture) $results[] = parseObserve($kind);
    $rows[] = $results;
}
PHP)));
    }

    /** Text captures must remain strings even when a scalar cast would appear usable. */
    public function testMalformedRequiredCapturesCannotInvokeConversionHooks(): void
    {
        $this->assertSame([array_fill(0, 12, ['UNKNOWN', 2, ['health_unknown', 'pending_sectors']]),
            array_fill(0, 12, [null, 1, ['nvme_critical_warning']])], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$conversion = new class {
    public function __toString() { throw new \RuntimeException('Unexpected conversion'); }
};
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['smart', 'nvme'] as $kind) {
    $results = [];
    foreach ([null, false, true, 0, 1, 1.5, INF, NAN, [], new \stdClass, $conversion] as $value) {
        $capture = [1 => $value, 2 => 'K'];
        $results[] = parseObserve($kind);
    }
    $capture = [2 => 'K'];
    $results[] = parseObserve($kind);
    $rows[] = $results;
}
PHP)));
    }

    /** Corrupt units invalidate only temperature, retaining the independent warning counter. */
    public function testMalformedUnitsLeaveIndependentMetricsAndFindingsAvailable(): void
    {
        $this->assertSame(array_fill(0, 9, [null, 1, ['nvme_critical_warning']]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, true, 0, 1, 1.5, INF, [], new \stdClass, new \ArrayObject] as $unit) {
    $capture = [1 => '343', 2 => $unit];
    $rows[] = parseObserve('nvme');
}
PHP)));
    }

    /** A rejected primary capture must not hide an intact alternate health declaration. */
    public function testAlternateHealthLineRecoversAfterMissingOrMalformedPrimaryCapture(): void
    {
        $this->assertSame(array_fill(0, 5, ['OK', 2, ['pending_sectors']]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$firstOnly = true;
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, [], [1 => null], [1 => false], [1 => new \stdClass]] as $capture) $rows[] = parseObserve('smart');
PHP)));
    }

    /** Successful parsing keeps first-match precedence, overflow rejection and optional-unit defaults. */
    public function testNativeCapturesRetainTemperatureUnitsBoundsAndHealthPrecedence(): void
    {
        $this->assertSame([['PASSED', 2, ['pending_sectors']],
            [0, 70, 69, 27, 343, null, null], [343, 343, 343, 343, 70]], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$smart = parseObserve('smart');
$rows = [];
foreach (['temperature : 0', 'temperature : 343 K', 'temperature : 69 C',
    "temperature : 300 k\r\ntemperature : 90 C", 'temperature : 343',
    'temperature : '.PHP_INT_MAX.'0 K', 'unrecognized'] as $nvme) $rows[] = parseObserve('nvme')[0];
$units = [];
$nvme = 'temperature : 343 K';
foreach ([[1 => '343'], [1 => '343', 2 => null], [1 => '343', 2 => ''],
    [1 => '343', 2 => 'c'], [1 => '343', 2 => 'k']] as $capture) $units[] = parseObserve('nvme')[0];
echo json_encode([$smart, $rows, $units]);
PHP));
    }

    /** Guards must not wrap or replace exceptions thrown by the observation boundary. */
    public function testMatcherThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame(array_fill(0, 4, true), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(array_column(operationFaultArgumentRows(['match' => 'matcher fault'],
    __NAMESPACE__.'\\parseObserve', [['smart'], ['nvme']]), 1));
PHP));
    }

    /** Intercept scripts/lib/storageHealth/deviceParse.php matching without commands or device access. */
    private function fixture(): string
    {
        return $this->pmssObservationFixture('StorageHealthDeviceCaptureFixture',
            'scripts/lib/storageHealth/deviceParse.php', <<<'PHP'
$capture = 'native';
$firstOnly = false;
$nvme = "critical_warning : 1\ntemperature : 343 K";
PHP
            .\pmssTestingMatcherCaptureSource('$selected && $GLOBALS[\'capture\'] !== \'native\''
                .' && (!$GLOBALS[\'firstOnly\'] || strpos($pattern, \'overall-health\') !== false)'
                , <<<'PHP'
$selected = $GLOBALS['target'] === 'smart' ? strpos($pattern, '/SMART') === 0
        : strpos($pattern, '/temperature') === 0;
if ($selected) fault('match');
PHP
                , '$GLOBALS[\'capture\']').<<<'PHP'
function parseObserve($kind) {
    $GLOBALS['target'] = $kind;
    if ($kind === 'nvme') {
        $entry = pmssStorageHealthParseNvmeOutput($GLOBALS['nvme'], [], null, 'fixture');
        return [$entry['metrics']['temperature'], $entry['metrics']['critical_warnings'], $entry['flags']];
    }
    $entry = pmssStorageHealthParseSmartctlOutput("SMART overall-health self-assessment test result: PASSED\n"
        ."SMART Health Status: OK\nCurrent_Pending_Sector 2", [], null, 'fixture');
    return [$entry['metrics']['health'], $entry['metrics']['pending'], $entry['flags']];
}
PHP
        , ['operationFaultArgumentRows', 'fault']);
    }
}
