<?php
/** Verify saved benchmark report availability evidence without host filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkReportAvailabilitySafetyTest extends TestCase
{
    public function testMalformedAvailabilityCannotAuthorizeJsonReadsOrConversionHooks(): void
    {
        $refused = [1, '', [['file', '/fixture/report.jsonl'],
            ['error', "No log at /fixture/report.jsonl\n", 1]]];
        $this->assertSame([array_fill(0, 22, $refused), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('available', static function ($containers) {
    $rows = [];
    foreach (array_merge([null, false, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1', 'true'],
        $containers) as $value) {
        $GLOBALS['available'] = $value;
        $rows[] = reportObserve('/fixture/report.jsonl');
    }
    return $rows;
}));
PHP));
    }

    public function testNativeBooleansRetainPathBytesProbeOrderAndOutput(): void
    {
        $paths = ['/fixture/report.jsonl', 'relative.jsonl', '-h', '0', ' report.jsonl ', "tab\tfile"];
        $expected = [];
        foreach ([false, true] as $available) foreach ($paths as $path) {
            $expected[] = $available
                ? [0, "No runs found.\n", [['file', $path], ['read', $path]]]
                : [1, '', [['file', $path], ['error', "No log at {$path}\n", 1]]];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture()
            .'$paths = '.var_export($paths, true).';'.<<<'PHP'
$rows = [];
foreach ([false, true] as $available) foreach ($paths as $path) {
    $GLOBALS['available'] = $available;
    $rows[] = reportObserve($path);
}
echo json_encode($rows);
PHP));
    }

    public function testMalformedPathsStopBeforeEvenPositiveFileEvidence(): void
    {
        $paths = ['', "\0", "\0/fixture/report.jsonl", "/fixture/re\0port.jsonl", "/fixture/report.jsonl\0"];
        $expected = [];
        foreach ($paths as $path) $expected[] = [1, '', [['error', "No log at {$path}\n", 1]]];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture()
            .'$paths = '.var_export($paths, true).';'.<<<'PHP'
$GLOBALS['available'] = true;
echo json_encode(array_map(__NAMESPACE__.'\\reportObserve', $paths));
PHP));
    }

    public function testObservationThrowablesRetainIdentityAndPreventLaterOperations(): void
    {
        $expected = [];
        foreach (['file', 'read'] as $stage) {
            $events = [['file', '/fixture/report.jsonl']];
            if ($stage === 'read') $events[] = ['read', '/fixture/report.jsonl'];
            $expected = array_merge($expected, array_fill(0, 2, [null, true, $events]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
$GLOBALS['available'] = true;
foreach (['file', 'read'] as $stage) foreach (caseKinds([$stage => 'report fault']) as $type) {
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [__NAMESPACE__.'\\reportObserve', ['/fixture/report.jsonl']]);
    $rows[] = [$result, $caught === $GLOBALS['faults'][$stage], $events];
}
echo json_encode($rows);
PHP));
    }

    /** Intercept scripts/lib/storageBenchmark/report.php availability, reads and diagnostics. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('BenchmarkReportAvailabilityFixture',
            ['observe', 'operationObserve', 'caseKinds']).'require_once '
            .var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';require_once '
            .var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function is_file($path) { return observe(['file', $path], $GLOBALS['available'], 'file'); }
function pmssJsonLineFileRead($path) { return observe(['read', $path], [], 'read'); }
function pmssCliReturnWithStderr($message, $rc = 1) { return observe(['error', $message, $rc], $rc, 'error'); }
function reportObserve($path) {
    [$capture, $events] = operationObserve('pmssTestingStdoutCapture',
        [__NAMESPACE__.'\\storageBenchmarkShowLast', [$path]]);
    return array_merge($capture, [$events]);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark/report.php',
                'BenchmarkReportAvailabilityFixture');
    }
}
