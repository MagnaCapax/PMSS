<?php
/** Verify storage-health matcher evidence without commands, devices or host observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class StorageHealthMatcherEvidenceSafetyTest extends TestCase
{
    public function testMalformedStatusesCannotCertifyCapturedMeasurementsOrArrays(): void
    {
        $this->assertSame(array_fill(0, 30, [null, [], null]), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['native', 'empty', 'missing'] as $captures) {
    foreach ([false, null, true, '1', 1.0, 2, -1, [], [1], 'matched'] as $status) {
        $rows[] = [parseObserve('temperature'), parseObserve('array'), parseObserve('bitmap')];
    }
}
echo json_encode($rows);
PHP));
    }

    public function testNativeNoMatchIgnoresCapturesAndAloneCertifiesBitmapAbsence(): void
    {
        // Even plausible leftover captures cannot replace the native no-match result.
        $this->assertSame(array_fill(0, 3, [null, [], false]), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$status = 0;
$rows = [];
foreach (['native', 'empty', 'missing'] as $captures) {
    $rows[] = [parseObserve('temperature'), parseObserve('array'), parseObserve('bitmap')];
}
echo json_encode($rows);
PHP));
    }

    public function testNativeTemperatureMatchingRetainsUnitsZeroAndFirstSample(): void
    {
        $this->assertSame([0, 70, 69, 27, null], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (['temperature : 0', 'temperature : 343 K', 'temperature : 69 C',
    "temperature : 300 K\r\ntemperature : 90 C", 'unrecognized'] as $nvme) {
    $rows[] = parseObserve('temperature');
}
echo json_encode($rows);
PHP));
    }

    public function testFailedTemperatureMatchingRetainsIndependentMetricsAndFindings(): void
    {
        $this->assertSame([1, null, ['nvme_critical_warning']], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$status = false;
$target = 'temperature';
$entry = pmssStorageHealthParseNvmeOutput("critical_warning : 1\ntemperature : 343 K", [], null, 'fixture');
echo json_encode([$entry['metrics']['critical_warnings'], $entry['metrics']['temperature'], $entry['flags']]);
PHP));
    }

    public function testNativeBitmapMatchingRetainsPresentAbsentAndUnknownStates(): void
    {
        $this->assertSame([true, true, false, null, null, null], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach (["Raid Level : raid1\nState : clean\nIntent Bitmap : Internal",
    "Raid Level : raid5\r\nState : clean\r\nIntent Bitmap : /fixture/bitmap",
    "Raid Level : raid1\nState : clean", "Raid Level : raid1\nState : clean\nIntent Bitmap : ",
    'unrecognized', "Raid Level : raid1\nState : clean\0"] as $detail) {
    $rows[] = parseObserve('bitmap');
}
echo json_encode($rows);
PHP));
    }

    public function testNativeArrayMatchingRetainsPayloadBytesAndRepeatedActivityFlags(): void
    {
        $entry = ['timestamp' => 'fixture', 'kind' => 'raid', 'array' => 'md1', 'level' => 'raid1',
            'state' => 'active', 'detail' => 'sda1[0] [2/1] [U_]', 'ok' => false, 'severity' => 'fail',
            'flags' => ['degraded', 'rebuild_in_progress', 'rebuild_in_progress'],
            'operation' => 'recovery', 'resync' => 'recovery = 7.5%'];
        $this->assertSame([[$entry], json_encode([$entry])], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$mdstat = "md1 : active raid1 sda1[0] [2/1] [U_]\r\n recovery = 7.5%\r\n recovery = 7.5%\r\n";
$entries = parseObserve('array');
echo json_encode([$entries, json_encode($entries)]);
PHP));
    }

    public function testMatcherThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame(array_fill(0, 6, true), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('matcher fault'), new \Error('matcher fault')] as $fault) {
    foreach (['temperature', 'array', 'bitmap'] as $target) {
        [, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\parseObserve', [$target]);
        $rows[] = $caught === $fault;
    }
}
echo json_encode($rows);
PHP));
    }

    /** Intercept scripts/lib/storageHealth/deviceParse.php and raidParse.php matching only. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('StorageHealthMatcherFixture', ['warningsThrow']).<<<'PHP'
$status = $captures = 'native';
$fault = null;
$nvme = 'temperature : 343 K';
$detail = "Raid Level : raid1\nState : clean\nIntent Bitmap : Internal";
$mdstat = 'md1 : active raid1 sda1[0] sdb1[1] [2/2] [UU]';
function preg_match($pattern, $subject, &$matches = null) {
    $selected = ($GLOBALS['target'] === 'temperature' && strpos($pattern, '/temperature') === 0)
        || ($GLOBALS['target'] === 'array' && strpos($pattern, '/^(md') === 0)
        || ($GLOBALS['target'] === 'bitmap' && strpos($pattern, 'Intent Bitmap') !== false);
    if ($selected && $GLOBALS['fault'] !== null) throw $GLOBALS['fault'];
    $native = \preg_match($pattern, $subject, $matches);
    if (!$selected) return $native;
    // Populate captures first to model an engine error after partial progress.
    if ($GLOBALS['captures'] === 'empty') $matches = [];
    if ($GLOBALS['captures'] === 'missing') $matches = null;
    return $GLOBALS['status'] === 'native' ? $native : $GLOBALS['status'];
}
function parseObserve($target) {
    $GLOBALS['target'] = $target;
    if ($target === 'bitmap') return pmssStorageHealthRaidBitmapParse($GLOBALS['detail']);
    if ($target === 'array') return pmssStorageHealthRaidEntriesParse($GLOBALS['mdstat'], 'fixture');
    return pmssStorageHealthParseNvmeOutput($GLOBALS['nvme'], [], null, 'fixture')['metrics']['temperature'];
}
warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageHealth/deviceParse.php', 'StorageHealthMatcherFixture')
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageHealth/raidParse.php', 'StorageHealthMatcherFixture');
    }
}
