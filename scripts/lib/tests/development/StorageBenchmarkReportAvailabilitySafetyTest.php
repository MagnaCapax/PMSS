<?php
/** Verify saved benchmark report availability evidence without host filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class StorageBenchmarkReportAvailabilitySafetyTest extends TextContainerTestCase
{
    public function testMalformedAvailabilityCannotAuthorizeJsonReadsOrConversionHooks(): void
    {
        $refused = [1, '', [['file', '/fixture/report.jsonl'],
            ['error', "No log at /fixture/report.jsonl\n", 1]]];
        $this->assertSame([array_fill(0, 22, $refused), true, false, 0, 0, 0],
            $this->pmssRunTextContainerFixture($this->fixture(), 'available', <<<'PHP'
    $rows = [];
    foreach (array_merge([null, false, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1', 'true'],
        $containers) as $value) {
        $GLOBALS['available'] = $value;
        $rows[] = reportObserve('/fixture/report.jsonl');
    }
    return $rows;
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
            .'$paths = '.var_export($paths, true).';'.\pmssTestingCaseRowsSource([false, true], <<<'PHP'
    $available = $case;
    foreach ($paths as $path) $rows[] = reportObserve($path);
PHP)));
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
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().'$GLOBALS[\'available\'] = true;'
            .\pmssTestingCaseRowsSource(['file', 'read'], <<<'PHP'
    $stage = $case;
    foreach (caseKinds([$stage => 'report fault']) as $type) {
        [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
            [__NAMESPACE__.'\\reportObserve', ['/fixture/report.jsonl']]);
        $rows[] = [$result, $caught === $GLOBALS['faults'][$stage], $events];
    }
PHP)));
    }

    /** Intercept scripts/lib/storageBenchmark/report.php availability, reads and diagnostics. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('BenchmarkReportAvailabilityFixture', 'scripts/lib/storageBenchmark/report.php',
            'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function is_file($path) { return observe(['file', $path], $GLOBALS['available'], 'file'); }
function pmssJsonLineFileRead($path) { return observe(['read', $path], [], 'read'); }
function pmssCliReturnWithStderr($message, $rc = 1) { return observe(['error', $message, $rc], $rc, 'error'); }
function reportObserve($path) {
    [$capture, $events] = operationObserve('pmssTestingStdoutCapture',
        [__NAMESPACE__.'\\storageBenchmarkShowLast', [$path]]);
    return array_merge($capture, [$events]);
}
PHP
            , ['observe', 'operationObserve', 'caseKinds']);
    }
}
