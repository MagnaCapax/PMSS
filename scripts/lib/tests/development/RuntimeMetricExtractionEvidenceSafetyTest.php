<?php
/** Verify native extraction counts in runtime/ioping.php and runtime/systemdProperties.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

final class RuntimeMetricExtractionEvidenceSafetyTest extends CaseRowsTestCase
{
    use TextContainerEvidenceTestTrait;
    public function testMalformedCountsCannotPublishPopulatedOrMissingCaptures(): void
    {
        $this->assertSame([], $this->pmssRunCaseRowsFixture($this->fixture(), ['partial', 'empty', 'missing'], <<<'PHP'
    $captureMode = $case;
    foreach ([false, null, true, '1', 1.0, 0, -1, [], [1], '', INF, NAN] as $matchResult) {
        // Matching input leaves plausible captures behind even when the status refuses them.
        if ([pmssIopingSamplesMsFromOutput("time=125 us\ntime=2 ms"),
            pmssSystemdTimeSpanUsec('1s 500ms'),
            pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s 500ms'])] !== [[], null, null]) $rows[] = $captureMode;
    }
PHP));
    }

    public function testCountContainersAreNeitherConvertedNorConsumed(): void
    {
        $this->pmssAssertTextContainerPredicate($this->fixture(), '1', <<<'PHP'
    foreach ($containers as $GLOBALS['matchResult']) {
        if (pmssIopingSamplesMsFromOutput('time=1 ms') !== []
            || pmssSystemdTimeSpanUsec('1s') !== null
            || pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s']) !== null) return false;
    }
PHP);
    }

    public function testNativeCountsPreserveUnitsOrderingZeroAndQuotaProjection(): void
    {
        $this->assertSame([[[], [], [0.125], [1.0, 0.0, 500.0], [1.0, 3.0]],
            [1.0, 1250.0, 1500000.0, 10920000000.0, 0.0], 150],
            $this->pmssRunObservationRowsFixture($this->fixture(), '', <<<'PHP'
[
    array_map(__NAMESPACE__.'\\pmssIopingSamplesMsFromOutput',
        ['', 'no samples', 'time=125 us', "time=1 ms\ntime=0 ms\ntime=.5 S", 'time=1 ms time=3 ms']),
    array_map(__NAMESPACE__.'\\pmssSystemdTimeSpanUsec', ['1us', '1.25ms', '1s 500ms', '2min 3h', '0s']),
    pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s 500ms']),
], JSON_PRESERVE_ZERO_FRACTION
PHP, ''));
    }

    public function testEarlyRefusalsAndBareDurationsKeepTheirExtractionBypass(): void
    {
        $this->assertSame(array_fill(0, 3, [[[], null, null, null, null, 0.0, 42.0], 0]),
            $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$matchResult = false;
foreach (\pmssTestingFaults('pending extraction', true) as $pending) {
    // Early refusals and bare durations must not reach an extraction that would throw.
    $GLOBALS['faults'] = ['extract' => $pending];
    $calls = 0;
    $rows[] = [[
        pmssIopingSamplesMsFromOutput("time=1 ms\0"), pmssSystemdTimeSpanUsec("1s\0"),
        pmssSystemdTimeSpanUsec(''), pmssSystemdTimeSpanUsec('infinity'), pmssSystemdTimeSpanUsec('invalid'),
        pmssSystemdTimeSpanUsec('0'), pmssSystemdTimeSpanUsec(' 42 '),
    ], $calls];
}
PHP, '$rows, JSON_PRESERVE_ZERO_FRACTION'));
    }

    public function testExtractionThrowablesRetainTheirIdentity(): void
    {
        $this->pmssAssertFaultIdentity($this->fixture(), 6, ['extract' => 'extraction fault'], "'call_user_func_array'", <<<'PHP'
[
    [__NAMESPACE__.'\\pmssIopingSamplesMsFromOutput', ['time=1 ms']],
    [__NAMESPACE__.'\\pmssSystemdTimeSpanUsec', ['1s']],
    [__NAMESPACE__.'\\pmssSystemdCpuQuotaPercent', [['CPUQuotaPerSecUSec' => '1s']]],
]
PHP);
    }

    /** Intercept only extraction; syntax matching, numeric parsing and capture generation stay native. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('RuntimeMetricExtractionFixture', 'scripts/lib/runtime/ioping.php',
            \pmssTestingMatcherEvidenceSource('$GLOBALS[\'captureMode\']', '$GLOBALS[\'matchResult\']',
                '++$GLOBALS[\'calls\']; fault(\'extract\');', true).'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
$matchResult = 'native';
$captureMode = 'partial';
$calls = 0;
PHP, ['fault', 'operationFaultArgumentRows'], ['systemdProperties.php']);
    }
}
