<?php
/** Verify capture shapes in scripts/lib/runtime/ioping.php without running probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';
require_once dirname(__DIR__, 2).'/testing/TextContainerTestCase.php';
require_once dirname(__DIR__, 2).'/testing/matcherFixture.php';

class RuntimeIopingCaptureSafetyTest extends TextContainerTestCase
{
    public function testMalformedSummaryContainersStayUnavailable(): void
    {
        $this->assertSame(array_fill(0, 9, null), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, false, true, 1, 1.5, '125', [], [1 => '1'], [2 => 'ms']] as $captures) {
    $rows[] = pmssIopingAverageMsFromOutput('min/avg/max/mdev = 0 ms / 1 ms / 2 ms / 0 ms');
}
PHP)));
    }

    public function testMalformedSummaryFieldsCannotBecomeZeroLatency(): void
    {
        $this->assertSame(array_fill(0, 14, null), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (\pmssTestingFieldMutations([1 => '1', 2 => 'ms'], [1, 2],
    [null, false, true, 0, 1.5, [], ['1']]) as [, $captures]) {
    $rows[] = pmssIopingAverageMsFromOutput('min/avg/max/mdev = 0 ms / 1 ms / 2 ms / 0 ms');
}
PHP)));
    }

    public function testMalformedSampleContainersAndRowsAreSkipped(): void
    {
        $this->assertSame([array_fill(0, 7, []), array_fill(0, 23, [0.125, 3.0])],
            $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
$containers = $rows = [];
$invalid = [null, false, true, 1, 1.5, '125', []];
foreach ($invalid as $captures) $containers[] = pmssIopingSamplesMsFromOutput('time=1 ms');
// Test both malformed whole rows and individually absent or mistyped capture fields.
$invalid[] = [1 => '1'];
$invalid[] = [2 => 'ms'];
foreach (\pmssTestingFieldMutations([1 => '1', 2 => 'ms'], [1, 2],
    [null, false, true, 0, 1.5, [], ['1']]) as [, $row]) $invalid[] = $row;
foreach ($invalid as $row) {
    $captures = [[1 => '125', 2 => 'us'], $row, [1 => '3', 2 => 'MS']];
    $rows[] = pmssIopingSamplesMsFromOutput('time=1 ms');
}
PHP, '[$containers, $rows], JSON_PRESERVE_ZERO_FRACTION', '$override = true;')));
    }

    public function testUnusableTextCapturesCannotPublishLatency(): void
    {
        $this->assertSame(array_fill(0, 18, [null, true]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
$invalid = [];
foreach (['', 'bad', '1ms', '1.2.3', '-1', 'INF', 'NaN', "1\0", str_repeat('9', 400)] as $value) {
    $invalid[] = [1 => $value, 2 => 'ms'];
}
foreach (['', 'ns', 'm', 'seconds', 'MS ', "ms\0", "\0ms", '1', 'milliseconds'] as $unit) {
    $invalid[] = [1 => '1', 2 => $unit];
}
PHP
            ."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($invalid as $capture) {
    $captures = $capture;
    $average = pmssIopingAverageMsFromOutput('min/avg/max/mdev = 0 ms / 1 ms / 2 ms / 0 ms');
    $captures = [[1 => '125', 2 => 'us'], $capture, [1 => '3', 2 => 'MS']];
    $rows[] = [$average, pmssIopingSamplesMsFromOutput('time=1 ms') === [0.125, 3.0]];
}
PHP)));
    }

    public function testCaptureContainersAreNeverConvertedOrConsumed(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunTextContainerFixture($this->fixture().'$override = true;', '1', <<<'PHP'
    foreach ($containers as $value) {
        foreach ([$value, [1 => $value, 2 => 'ms'], [1 => '1', 2 => $value]] as $captures) {
            $GLOBALS['captures'] = $captures;
            if (pmssIopingAverageMsFromOutput('min/avg/max/mdev = 0 ms / 1 ms / 2 ms / 0 ms') !== null) return false;
            $GLOBALS['captures'] = [$captures];
            if (pmssIopingSamplesMsFromOutput('time=1 ms') !== []) return false;
        }
    }
    return ftell($stream) === 0;
PHP));
    }

    public function testNativeCapturesKeepUnitsOrderZeroAndOverflowFallbacks(): void
    {
        $this->assertSame([[0.0, 0.125, 2.5, 500.0, null], [0.125, 0.0, 500.0, 3.0]],
            $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingJsonReportSource(<<<'PHP'
foreach (['0 ms', '125 us', '2.5 MS', '.5 S', str_repeat('9', 400).' s'] as $value) {
    $averages[] = pmssIopingAverageMsFromOutput('min/avg/max/mdev = 0 ms / '.$value.' / 3 ms / 0 ms');
}
PHP, '[$averages, pmssIopingSamplesMsFromOutput("time=125 us\\ntime=0 ms\\ntime=.5 S\\n"
    .\'time=\'.str_repeat(\'9\', 400)." s\\ntime=3 MS")], JSON_PRESERVE_ZERO_FRACTION', '$averages = [];')));
    }

    /** Replace captures after successful native matching; keep status and warning behavior observable. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeIopingCaptureFixture', 'scripts/lib/runtime/ioping.php', <<<'PHP'
$override = false;
$captures = null;
PHP
            .\pmssTestingMatcherCaptureSource('$GLOBALS[\'override\']')
            .\pmssTestingMatcherCaptureSource('$GLOBALS[\'override\']', '', '$GLOBALS[\'captures\']', true)
            , ['operationObserve'], ['values.php']);
    }
}
