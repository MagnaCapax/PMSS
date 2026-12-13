<?php
/** Verify capture shapes in scripts/lib/runtime/ioping.php without running probes. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/testing/InputObservationTestCase.php';

class RuntimeIopingCaptureSafetyTest extends InputObservationTestCase
{
    public function testMalformedSummaryContainersStayUnavailable(): void
    {
        $this->assertSame(array_fill(0, 9, null), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
$rows = [];
foreach ([null, false, true, 1, 1.5, '125', [], [1 => '1'], [2 => 'ms']] as $captures) {
    $rows[] = pmssIopingAverageMsFromOutput('min/avg/max/mdev = 0 ms / 1 ms / 2 ms / 0 ms');
}
echo json_encode($rows);
PHP));
    }

    public function testMalformedSummaryFieldsCannotBecomeZeroLatency(): void
    {
        $this->assertSame(array_fill(0, 14, null), $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
$rows = [];
foreach (\pmssTestingFieldMutations([1 => '1', 2 => 'ms'], [1, 2],
    [null, false, true, 0, 1.5, [], ['1']]) as [, $captures]) {
    $rows[] = pmssIopingAverageMsFromOutput('min/avg/max/mdev = 0 ms / 1 ms / 2 ms / 0 ms');
}
echo json_encode($rows);
PHP));
    }

    public function testMalformedSampleContainersAndRowsAreSkipped(): void
    {
        $this->assertSame([array_fill(0, 7, []), array_fill(0, 23, [0.125, 3.0])],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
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
echo json_encode([$containers, $rows], JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    public function testCaptureContainersAreNeverConvertedOrConsumed(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
echo json_encode(\pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    foreach ($containers as $value) {
        foreach ([$value, [1 => $value, 2 => 'ms'], [1 => '1', 2 => $value]] as $captures) {
            $GLOBALS['captures'] = $captures;
            if (pmssIopingAverageMsFromOutput('min/avg/max/mdev = 0 ms / 1 ms / 2 ms / 0 ms') !== null) return false;
            $GLOBALS['captures'] = [$captures];
            if (pmssIopingSamplesMsFromOutput('time=1 ms') !== []) return false;
        }
    }
    return ftell($stream) === 0;
}));
PHP));
    }

    public function testNativeCapturesKeepUnitsOrderZeroAndOverflowFallbacks(): void
    {
        $this->assertSame([[0.0, 0.125, 2.5, 500.0, null], [0.125, 0.0, 500.0, 3.0]],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$averages = [];
foreach (['0 ms', '125 us', '2.5 MS', '.5 S', str_repeat('9', 400).' s'] as $value) {
    $averages[] = pmssIopingAverageMsFromOutput('min/avg/max/mdev = 0 ms / '.$value.' / 3 ms / 0 ms');
}
echo json_encode([$averages, pmssIopingSamplesMsFromOutput("time=125 us\ntime=0 ms\ntime=.5 S\n"
    .'time='.str_repeat('9', 400)." s\ntime=3 MS")], JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    /** Replace captures after successful native matching; keep status and warning behavior observable. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeIopingCaptureFixture', 'scripts/lib/runtime/ioping.php', <<<'PHP'
$override = false;
$captures = null;
function preg_match($pattern, $subject, &$matches = null) {
    $result = \preg_match($pattern, $subject, $matches);
    if ($GLOBALS['override']) $matches = $GLOBALS['captures'];
    return $result;
}
function preg_match_all($pattern, $subject, &$matches, $flags = 0) {
    $result = \preg_match_all($pattern, $subject, $matches, $flags);
    if ($GLOBALS['override']) $matches = $GLOBALS['captures'];
    return $result;
}
PHP
            , ['operationObserve'], ['values.php']);
    }
}
