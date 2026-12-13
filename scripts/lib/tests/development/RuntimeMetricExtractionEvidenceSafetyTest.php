<?php
/** Verify native extraction counts in runtime/ioping.php and runtime/systemdProperties.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class RuntimeMetricExtractionEvidenceSafetyTest extends TestCase
{
    public function testMalformedCountsCannotPublishPopulatedOrMissingCaptures(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach (['partial', 'empty', 'missing'] as $captureMode) {
    foreach ([false, null, true, '1', 1.0, 0, -1, [], [1], '', INF, NAN] as $matchResult) {
        // Matching input leaves plausible captures behind even when the status refuses them.
        $result = [pmssIopingSamplesMsFromOutput("time=125 us\ntime=2 ms"),
            pmssSystemdTimeSpanUsec('1s 500ms'),
            pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s 500ms'])];
        if ($result !== [[], null, null]) $failures[] = $captureMode;
    }
}
echo json_encode($failures);
PHP));
    }

    public function testCountContainersAreNeitherConvertedNorConsumed(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    foreach ($containers as $value) {
        $GLOBALS['matchResult'] = $value;
        if (pmssIopingSamplesMsFromOutput('time=1 ms') !== []
            || pmssSystemdTimeSpanUsec('1s') !== null
            || pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s']) !== null) return false;
    }
    return ftell($stream) === 0;
}));
PHP));
    }

    public function testNativeCountsPreserveUnitsOrderingZeroAndQuotaProjection(): void
    {
        $this->assertSame([[[], [], [0.125], [1.0, 0.0, 500.0], [1.0, 3.0]],
            [1.0, 1250.0, 1500000.0, 10920000000.0, 0.0], 150],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode([
    array_map(__NAMESPACE__.'\\pmssIopingSamplesMsFromOutput',
        ['', 'no samples', 'time=125 us', "time=1 ms\ntime=0 ms\ntime=.5 S", 'time=1 ms time=3 ms']),
    array_map(__NAMESPACE__.'\\pmssSystemdTimeSpanUsec', ['1us', '1.25ms', '1s 500ms', '2min 3h', '0s']),
    pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s 500ms']),
], JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    public function testEarlyRefusalsAndBareDurationsKeepTheirExtractionBypass(): void
    {
        $this->assertSame([[[], null, null, null, null, 0.0, 42.0], 0],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$matchResult = false;
echo json_encode([[
    pmssIopingSamplesMsFromOutput("time=1 ms\0"), pmssSystemdTimeSpanUsec("1s\0"),
    pmssSystemdTimeSpanUsec(''), pmssSystemdTimeSpanUsec('infinity'), pmssSystemdTimeSpanUsec('invalid'),
    pmssSystemdTimeSpanUsec('0'), pmssSystemdTimeSpanUsec(' 42 '),
], $calls], JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    public function testExtractionThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame(array_fill(0, 6, true), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('extraction fault'), new \Error('extraction fault')] as $fault) {
    foreach (['pmssIopingSamplesMsFromOutput' => ['time=1 ms'], 'pmssSystemdTimeSpanUsec' => ['1s'],
        'pmssSystemdCpuQuotaPercent' => [['CPUQuotaPerSecUSec' => '1s']]] as $function => $arguments) {
        [, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\'.$function, $arguments);
        $rows[] = $caught === $fault;
    }
}
echo json_encode($rows);
PHP));
    }

    /** Intercept only extraction; syntax matching, numeric parsing and capture generation stay native. */
    private function fixture(): string
    {
        return 'namespace RuntimeMetricExtractionFixture;require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
$matchResult = 'native';
$captureMode = 'partial';
$fault = null;
$calls = 0;
function preg_match_all($pattern, $subject, &$matches, $flags = 0) {
    ++$GLOBALS['calls'];
    if ($GLOBALS['fault'] !== null) throw $GLOBALS['fault'];
    $count = \preg_match_all($pattern, $subject, $matches, $flags);
    // Failure evidence must win independently of empty, absent or plausible partial captures.
    if ($GLOBALS['captureMode'] === 'empty') $matches = [];
    if ($GLOBALS['captureMode'] === 'missing') $matches = null;
    return $GLOBALS['matchResult'] === 'native' ? $count : $GLOBALS['matchResult'];
}
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/ioping.php', 'RuntimeMetricExtractionFixture')
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/systemdProperties.php', 'RuntimeMetricExtractionFixture');
    }
}
