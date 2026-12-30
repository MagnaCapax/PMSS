<?php
/** Verify native extraction counts in runtime/ioping.php and runtime/systemdProperties.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

final class RuntimeMetricExtractionEvidenceSafetyTest extends TextContainerTestCase
{
    use TextContainerEvidenceTestTrait;
    public function testMalformedCountsCannotPublishPopulatedOrMissingCaptures(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
foreach (['partial', 'empty', 'missing'] as $captureMode) {
    foreach ([false, null, true, '1', 1.0, 0, -1, [], [1], '', INF, NAN] as $matchResult) {
        // Matching input leaves plausible captures behind even when the status refuses them.
        if ([pmssIopingSamplesMsFromOutput("time=125 us\ntime=2 ms"),
            pmssSystemdTimeSpanUsec('1s 500ms'),
            pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s 500ms'])] !== [[], null, null]) $rows[] = $captureMode;
    }
}
PHP);
    }

    public function testCountContainersAreNeitherConvertedNorConsumed(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunTextContainerFixture($this->fixture(), '1', <<<'PHP'
    foreach ($containers as $GLOBALS['matchResult']) {
        if (pmssIopingSamplesMsFromOutput('time=1 ms') !== []
            || pmssSystemdTimeSpanUsec('1s') !== null
            || pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s']) !== null) return false;
    }
    return ftell($stream) === 0;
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
        $this->assertSame(array_fill(0, 3, [[[], null, null, null, null, 0.0, 42.0], 0]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$matchResult = false;
$rows = [];
foreach ([null, new \RuntimeException('pending extraction'), new \Error('pending extraction')] as $pending) {
    // Early refusals and bare durations must not reach an extraction that would throw.
    $GLOBALS['faults'] = ['extract' => $pending];
    $calls = 0;
    $rows[] = [[
        pmssIopingSamplesMsFromOutput("time=1 ms\0"), pmssSystemdTimeSpanUsec("1s\0"),
        pmssSystemdTimeSpanUsec(''), pmssSystemdTimeSpanUsec('infinity'), pmssSystemdTimeSpanUsec('invalid'),
        pmssSystemdTimeSpanUsec('0'), pmssSystemdTimeSpanUsec(' 42 '),
    ], $calls];
}
echo json_encode($rows, JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    public function testExtractionThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame(array_fill(0, 6, true), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(array_column(operationFaultArgumentRows(['extract' => 'extraction fault'], 'call_user_func_array', [
    [__NAMESPACE__.'\\pmssIopingSamplesMsFromOutput', ['time=1 ms']],
    [__NAMESPACE__.'\\pmssSystemdTimeSpanUsec', ['1s']],
    [__NAMESPACE__.'\\pmssSystemdCpuQuotaPercent', [['CPUQuotaPerSecUSec' => '1s']]],
]), 1));
PHP));
    }

    /** Intercept only extraction; syntax matching, numeric parsing and capture generation stay native. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('RuntimeMetricExtractionFixture', 'scripts/lib/runtime/ioping.php',
            \pmssTestingMatcherEvidenceSource('$GLOBALS[\'captureMode\']', '$GLOBALS[\'matchResult\']',
                '++$GLOBALS[\'calls\']; fault(\'extract\');', true).<<<'PHP'
$matchResult = 'native';
$captureMode = 'partial';
$calls = 0;
PHP, ['fault', 'operationFaultArgumentRows'], ['systemdProperties.php']);
    }
}
