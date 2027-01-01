<?php
/** Verify systemd property capture shapes without querying the host. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

final class SystemdPropertyDecodedCaptureSafetyTest extends TextContainerTestCase
{
    use TextContainerEvidenceTestTrait;
    public function testMalformedTrailingCapturesKeepTheUnavailableResult(): void
    {
        $this->assertSame([true], $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$override = true;
foreach ([null, false, true, 0, 1, 0.5, '12', [], [0 => '12'],
    [1 => null], [1 => false], [1 => 12], [1 => 1.5], [1 => []]] as $captures) {
    $valid = $valid && pmssSystemdPropertyTrailingInt('8:0 12') === null;
}
PHP, '[$valid]', '$valid = true;'));
    }

    public function testMalformedDurationCapturesCannotPublishPartialSumsOrQuotas(): void
    {
        $this->assertSame([true], $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$override = true;
$bad = [null, false, true, 0, 1, 0.5, '500ms', [], [1 => '500'], [2 => 'ms'],
    [1 => null, 2 => 'ms'], [1 => 500, 2 => 'ms'], [1 => [], 2 => 'ms'],
    [1 => '500', 2 => false], [1 => '500', 2 => []], [1 => '500', 2 => 'unknown']];
$cases = $bad;
foreach ($bad as $row) {
    $cases[] = [$row];
    $cases[] = [[1 => '1', 2 => 's'], $row];
    $cases[] = [$row, [1 => '1', 2 => 's']];
}
foreach ($cases as $captures) {
    $valid = $valid && pmssSystemdTimeSpanUsec('1s 500ms') === null
        && pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s 500ms']) === null;
}
PHP, '[$valid]', '$valid = true;'));
    }

    public function testIncompleteDurationExtractionCannotPublishSumsOrQuotas(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
$override = true;
$first = [1 => '1', 2 => 's'];
$last = [1 => '500', 2 => 'ms'];
// Native extraction reports two components; fewer or extra rows cannot certify that duration.
foreach ([[], [$first], [$last], [$first, $last, $first], [$last, $first, $last],
    [$first, $first, $last, $last]] as $index => $captures) {
    if (pmssSystemdTimeSpanUsec('1s 500ms') !== null
        || pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s 500ms']) !== null) $rows[] = $index;
}
PHP);
    }

    public function testMalformedDurationMagnitudesCannotPublishSumsOrQuotas(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
$override = true;
// Neither numeric prefixes nor negative components may reduce or fabricate a usable quota.
foreach (['', 'not-a-number', '500suffix', '-1', '-0.5', '1e9999'] as $index => $number) {
    $captures = [[1 => '1', 2 => 's'], [1 => $number, 2 => 'ms']];
    if (pmssSystemdTimeSpanUsec('1s 500ms') !== null
        || pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s 500ms']) !== null) $rows[] = $index;
}
PHP);
    }

    public function testContainersNeverInvokeHooksOrConsumeStreams(): void
    {
        $this->pmssAssertTextContainerPredicate($this->fixture().'$override = true;', '12', <<<'PHP'
    $containers[] = new \PmssTestingOffsetTrap(new \Error('unexpected offset probe'));
    foreach ($containers as $value) {
        foreach ([$value, [1 => $value]] as $GLOBALS['captures']) {
            if (pmssSystemdPropertyTrailingInt('12') !== null) return false;
        }
        foreach ([$value, [$value], [[1 => $value, 2 => 's']], [[1 => '1', 2 => $value]]] as $GLOBALS['captures']) {
            if (pmssSystemdTimeSpanUsec('1s') !== null) return false;
        }
    }
PHP);
    }

    public function testNativeCapturesKeepBoundsUnitsAndQuotaProjection(): void
    {
        $this->assertSame([[12, 12, 999999999999999, null, null, null, null, null],
            [1.0, 1250.0, 1500000.0, 10920000000.0, 0.0, 42.0, null], 150],
            $this->pmssRunObservationRowsFixture($this->fixture(), '', <<<'PHP'
[
    array_map(__NAMESPACE__.'\\pmssSystemdPropertyTrailingInt',
        ['8:0 12', '-12', '999999999999999', '1000000000000000', '0', 'infinity 12', "12\0", '']),
    array_map(__NAMESPACE__.'\\pmssSystemdTimeSpanUsec',
        ['1us', '1.25MS', '1s 500ms', '2min 3h', '0s', ' 42 ', str_repeat('9', 400).'h']),
    pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s 500ms']),
], JSON_PRESERVE_ZERO_FRACTION
PHP, ''));
    }

    public function testMatchingFaultsRetainTheirIdentity(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
foreach ([
    ['pmssSystemdPropertyTrailingInt', ['12'], 12, ['match']],
    ['pmssSystemdTimeSpanUsec', ['1s'], 1000000.0, ['match', 'extract']],
    ['pmssSystemdCpuQuotaPercent', [['CPUQuotaPerSecUSec' => '1s']], 100, ['match', 'extract']],
    ['pmssSystemdTimeSpanUsec', ['1s 500ms'], 1500000.0, ['match', 'extract']],
    ['pmssSystemdCpuQuotaPercent', [['CPUQuotaPerSecUSec' => '1s 500ms']], 150, ['match', 'extract']],
] as [$function, $arguments, $expected, $phases]) {
    foreach (\pmssTestingPhaseFaults($phases, 'capture fault', 'pending extraction fault') as [$phase, $failure, $injected]) {
        $GLOBALS['faults'] = $injected;
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\'.$function, $arguments);
        if ($result !== null || $caught !== $failure
            || $events !== array_slice($phases, 0, array_search($phase, $phases, true) + 1)) $rows[] = [$function, $phase];
        // A syntax fault must skip extraction; a fresh call must decode the whole duration or quota.
        $GLOBALS['faults'] = [];
        if (operationObserve(__NAMESPACE__.'\\'.$function, $arguments) !== [$expected, $phases]) $rows[] = $function;
    }
}
PHP);
    }

    /** Intercept scripts/lib/runtime/systemdProperties.php matching; numeric helpers remain native. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('SystemdPropertyDecodedCaptureFixture',
            'scripts/lib/runtime/systemdProperties.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
$override = false;
$captures = null;
$GLOBALS['faults'] = [];
PHP
            .\pmssTestingMatcherCaptureSource('$GLOBALS[\'override\'] && $pattern === \'/(\\d+)\\s*$/\'',
                'observe(\'match\', null, \'match\');')
            .\pmssTestingMatcherCaptureSource('$GLOBALS[\'override\']', 'observe(\'extract\', null, \'extract\');',
                '$GLOBALS[\'captures\']', true)
            , ['observe', 'operationObserve', 'operationCaptureObserve']);
    }
}
