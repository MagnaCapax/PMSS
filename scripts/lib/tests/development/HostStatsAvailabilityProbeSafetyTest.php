<?php
/** Verify host-statistics availability gates without kernel reads or disk probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

final class HostStatsAvailabilityProbeSafetyTest extends TestCase
{
    public function testMalformedAvailabilityCannotAuthorizeAcquisition(): void
    {
        $this->assertSame([[array_fill(0, 66, true), 0], true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    $checks = [];
    foreach (array_merge([null, false, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1', []], $containers) as $value) {
        $GLOBALS['available'] = $value;
        foreach (['stats', 'disk', 'latency'] as $kind) {
            $checks[] = operationObserve(__NAMESPACE__.'\\'.functionName($kind), ['/fixture/target'])
                === [$kind === 'disk' ? null : 'na', gateEvents($kind, '/fixture/target')];
        }
    }
    return [$checks, ftell($stream)];
}));
PHP));
    }

    public function testNativeBooleansRetainExactPathsOrderAndResults(): void
    {
        $this->assertSame(array_fill(0, 36, true), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$checks = [];
foreach ([true, false] as $available) foreach (['/fixture/target', 'relative', '/', '0', '/fixture/target/', " /fixture/quote'\t"] as $path) {
    $GLOBALS['available'] = $available;
    foreach (['stats' => '0.0/na/na/na/na/0.6/na/na', 'disk' => 0.567, 'latency' => '1.3ms'] as $kind => $value) {
        $events = gateEvents($kind, $path);
        if ($available) $events[] = $kind === 'latency' ? ['latency', $path, true] : ['read', $path];
        $checks[] = operationObserve(__NAMESPACE__.'\\'.functionName($kind), [$path])
            === [$available ? $value : ($kind === 'disk' ? null : 'na'), $events];
    }
}
echo json_encode($checks);
PHP));
    }

    public function testMalformedSelectorsStillStopBeforeTheAvailabilityGate(): void
    {
        $this->assertSame(array_fill(0, 18, true), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$checks = [];
foreach (['', "\0", "\0/fixture", "/fix\0ture", "/fixture\0", "/fixture\0/target"] as $path) {
    foreach (['stats', 'disk', 'latency'] as $kind) {
        $checks[] = operationObserve(__NAMESPACE__.'\\'.functionName($kind), [$path])
            === [$kind === 'disk' ? null : 'na', $kind === 'latency' ? [['mode']] : []];
    }
}
echo json_encode($checks);
PHP));
    }

    public function testTestModeSkipsBothDirectoryAndLatencyProbes(): void
    {
        $this->assertSame(array_fill(0, 5, ['na', [['mode']]]), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['mode'] = true;
$GLOBALS['faults']['gate'] = new \RuntimeException('unexpected availability probe');
$rows = [];
foreach (['/fixture/target', '/', 'relative', '', "\0"] as $path) {
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssSystemStatsIopingMs', [$path]);
}
echo json_encode($rows);
PHP));
    }

    public function testProbeFaultsKeepTheirIdentityAndStopLaterAcquisition(): void
    {
        $this->assertSame(array_fill(0, 12, true), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$checks = [];
foreach (['stats', 'disk', 'latency'] as $kind) foreach (['gate', 'acquire'] as $stage) {
    foreach (caseKinds([$stage => 'probe failure']) as $type) {
        [[$value, $caught], $events] = operationObserve('pmssTestingOperationCapture',
            [__NAMESPACE__.'\\'.functionName($kind), ['/fixture/target']]);
        $expected = gateEvents($kind, '/fixture/target');
        if ($stage === 'acquire') $expected[] = $kind === 'latency'
            ? ['latency', '/fixture/target', true] : ['read', '/fixture/target'];
        $checks[] = $value === null && $caught === $GLOBALS['faults'][$stage] && $events === $expected;
    }
}
echo json_encode($checks);
PHP));
    }

    /** Load both real collectors beside intercepted acquisition; retain their shared parsers. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('HostStatsAvailabilityFixture', ['observe', 'operationObserve', 'caseKinds'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/systemStats.php', true).';require_once '
            .var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function functionName($kind) {
    return ['stats' => 'pmssSystemStatsPsiRead', 'disk' => 'pmssDiskIostatReadPsiFullAvg300', 'latency' => 'pmssSystemStatsIopingMs'][$kind];
}
function gateEvents($kind, $path) { return $kind === 'latency' ? [['mode'], ['directory', $path]] : [['readable', $path]]; }
function pmssTestModeEnabled() { return observe(['mode'], $GLOBALS['mode'], 'mode'); }
function is_readable($path) { return observe(['readable', $path], $GLOBALS['available'], 'gate'); }
function is_dir($path) { return observe(['directory', $path], $GLOBALS['available'], 'gate'); }
function file_get_contents($path) { return observe(['read', $path], "some avg10=0\nfull avg300=0.567\n", 'acquire'); }
function pmssReadRegularFileContents($path) { return file_get_contents($path); }
function pmssIopingMedianMs($path, $keep) { return observe(['latency', $path, $keep], 1.25, 'acquire'); }
$GLOBALS['available'] = true; $GLOBALS['mode'] = false;
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/systemStats/observe.php', 'HostStatsAvailabilityFixture')
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/diskIostat/observe.php', 'HostStatsAvailabilityFixture');
    }
}
