<?php
/** Verify dd summary capture shapes before numeric decoding without storage probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkDdCaptureShapeSafetyTest extends TestCase
{
    public function testMalformedCapturesCannotDecodeEitherMeasurementOrInvokeHooks(): void
    {
        $this->assertSame([true, true, true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$stream = fopen('php://memory', 'w+');
$object = new class extends \ArrayObject {
    public function offsetExists($key): bool { throw new \Error('unexpected offset probe'); }
    public function __toString(): string { throw new \Error('unexpected conversion'); }
};
$bad = [null, false, true, 0, 1, 0.5, INF, NAN, '', '0.5', [], $object, $stream];
$cases = $bad;
// Every field must be present and textual before even a valid peer may be decoded.
foreach ([1, 2] as $field) {
    $missing = [1 => '0.5', 2 => '2.1'];
    unset($missing[$field]);
    $cases[] = $missing;
    foreach ($bad as $value) {
        if (!is_string($value)) $cases[] = array_replace([1 => '0.5', 2 => '2.1'], [$field => $value]);
    }
}
$valid = true;
foreach ($cases as $captures) {
    [$result, $events] = operationObserve(__NAMESPACE__.'\measurement', [$captures]);
    $valid = $valid && $result === ['rc' => 0, 'mbps' => null, 'secs' => null]
        && $events === ['execute', 'match'];
}
$open = is_resource($stream);
$position = ftell($stream);
fclose($stream);
echo json_encode([$valid, $open, $position === 0]);
PHP));
    }

    public function testNativeTextCapturesKeepCommandsMeasurementValuesAndDecodeOrder(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$valid = true;
foreach (['copied, 0.5 s, 2.1 MB/s', 'copied, 0 s, 0 MB/s',
    "copied, 00.50\ts,\t002.10 MB/s\n", 'copied, .5 s, 2.1 MB/s'] as $summary) {
    $GLOBALS['summary'] = $summary;
    \preg_match('/[ \t]([0-9.]+)[ \t]+s,[ \t]+([0-9.]+)[ \t]+MB\/s/', $summary, $expected);
    [$result, $events] = operationObserve(__NAMESPACE__.'\measurement', [null, true]);
    $valid = $valid && $result === ['rc' => 0, 'mbps' => (float) $expected[2], 'secs' => (float) $expected[1]]
        && $events === ['execute', 'match', ['decode', $expected[1]], ['decode', $expected[2]]];
}
echo json_encode([$valid]);
PHP));
    }

    public function testMalformedNumericTextRetainsTheUnavailableResult(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$valid = true;
foreach (['', '.', '1.2.3', 'invalid', str_repeat('9', 400), "2\0"] as $text) {
    foreach ([1, 2] as $field) {
        $captures = array_replace([1 => '0.5', 2 => '2.1'], [$field => $text]);
        [$result, $events] = operationObserve(__NAMESPACE__.'\measurement', [$captures]);
        $valid = $valid && $result === ['rc' => 0, 'mbps' => null, 'secs' => null]
            && $events === ['execute', 'match', ['decode', $captures[1]], ['decode', $captures[2]]];
    }
}
echo json_encode([$valid]);
PHP));
    }

    /** Intercept scripts/lib/storageBenchmark/device.php execution, matching and numeric decoding. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('BenchmarkDdCaptureShapeFixture', ['observe', 'operationObserve']).<<<'PHP'
function runCommand($command, $verbose) {
    if ($command !== "dd if='/dev/fixture' of=/dev/null bs=1M count=2 skip=3 iflag=direct 2>&1"
        || $verbose !== true) throw new \RuntimeException('unexpected command');
    $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = ['stdout' => $GLOBALS['summary']];
    return observe('execute', 0);
}
function preg_match($pattern, $subject, &$matches) {
    observe('match');
    if ($GLOBALS['native']) return \preg_match($pattern, $subject, $matches);
    $matches = $GLOBALS['captures'];
    return 1;
}
function pmssFiniteNonNegativeFloat($value) {
    observe(['decode', $value]);
    return \pmssFiniteNonNegativeFloat($value);
}
function measurement($captures, $native = false) {
    $GLOBALS['captures'] = $captures;
    $GLOBALS['native'] = $native;
    return storageBenchmarkDdSeqread('/dev/fixture', 2, 3);
}
$GLOBALS['summary'] = 'copied, 0.5 s, 2.1 MB/s';
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark/device.php', 'BenchmarkDdCaptureShapeFixture');
    }
}
