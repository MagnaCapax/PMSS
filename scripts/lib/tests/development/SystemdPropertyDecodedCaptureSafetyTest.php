<?php
/** Verify systemd property capture shapes without querying the host. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';

final class SystemdPropertyDecodedCaptureSafetyTest extends InputObservationTestCase
{
    public function testMalformedTrailingCapturesKeepTheUnavailableResult(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
$valid = true;
foreach ([null, false, true, 0, 1, 0.5, '12', [], [0 => '12'],
    [1 => null], [1 => false], [1 => 12], [1 => 1.5], [1 => []]] as $captures) {
    $valid = $valid && pmssSystemdPropertyTrailingInt('8:0 12') === null;
}
echo json_encode([$valid]);
PHP));
    }

    public function testMalformedDurationCapturesCannotPublishPartialSumsOrQuotas(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
$valid = true;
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
echo json_encode([$valid]);
PHP));
    }

    public function testContainersNeverInvokeHooksOrConsumeStreams(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$override = true;
echo json_encode(\pmssTestingTextContainerCapture('12', static function ($containers, $stream) {
    $containers[] = new class extends \ArrayObject {
        public function offsetExists($key): bool { throw new \Error('unexpected offset probe'); }
    };
    foreach ($containers as $value) {
        foreach ([$value, [1 => $value]] as $capture) {
            $GLOBALS['captures'] = $capture;
            if (pmssSystemdPropertyTrailingInt('12') !== null) return false;
        }
        foreach ([$value, [$value], [[1 => $value, 2 => 's']], [[1 => '1', 2 => $value]]] as $capture) {
            $GLOBALS['captures'] = $capture;
            if (pmssSystemdTimeSpanUsec('1s') !== null) return false;
        }
    }
    return ftell($stream) === 0;
}));
PHP));
    }

    public function testNativeCapturesKeepBoundsUnitsAndQuotaProjection(): void
    {
        $this->assertSame([[12, 12, 999999999999999, null, null, null, null, null],
            [1.0, 1250.0, 1500000.0, 10920000000.0, 0.0, 42.0, null], 150],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode([
    array_map(__NAMESPACE__.'\\pmssSystemdPropertyTrailingInt',
        ['8:0 12', '-12', '999999999999999', '1000000000000000', '0', 'infinity 12', "12\0", '']),
    array_map(__NAMESPACE__.'\\pmssSystemdTimeSpanUsec',
        ['1us', '1.25MS', '1s 500ms', '2min 3h', '0s', ' 42 ', str_repeat('9', 400).'h']),
    pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1s 500ms']),
], JSON_PRESERVE_ZERO_FRACTION);
PHP));
    }

    public function testMatchingFaultsRetainTheirIdentity(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$valid = true;
foreach (['match', 'extract'] as $phase) foreach ([new \RuntimeException('capture fault'), new \Error('capture fault')] as $failure) {
    $GLOBALS['faults'] = [$phase => $failure];
    $functions = $phase === 'match' ? ['pmssSystemdPropertyTrailingInt' => ['12']]
        : ['pmssSystemdTimeSpanUsec' => ['1s'], 'pmssSystemdCpuQuotaPercent' => [['CPUQuotaPerSecUSec' => '1s']]];
    foreach ($functions as $function => $arguments) {
        [, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\'.$function, $arguments);
        $valid = $valid && $caught === $failure;
    }
}
echo json_encode([$valid]);
PHP));
    }

    /** Intercept scripts/lib/runtime/systemdProperties.php matching; numeric helpers remain native. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('SystemdPropertyDecodedCaptureFixture',
            'scripts/lib/runtime/systemdProperties.php', <<<'PHP'
$override = false;
$captures = null;
$GLOBALS['faults'] = [];
function preg_match($pattern, $subject, &$matches = null) {
    observe('match', null, 'match');
    $result = \preg_match($pattern, $subject, $matches);
    if ($GLOBALS['override'] && $pattern === '/(\d+)\s*$/') $matches = $GLOBALS['captures'];
    return $result;
}
function preg_match_all($pattern, $subject, &$matches, $flags = 0) {
    observe('extract', null, 'extract');
    $result = \preg_match_all($pattern, $subject, $matches, $flags);
    if ($GLOBALS['override']) $matches = $GLOBALS['captures'];
    return $result;
}
PHP
        );
    }
}
