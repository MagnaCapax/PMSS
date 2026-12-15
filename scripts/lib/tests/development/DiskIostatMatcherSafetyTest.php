<?php
/** Verify supplemental iostat matcher evidence without host probes or process execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

class DiskIostatMatcherSafetyTest extends InputObservationTestCase
{
    public function testFailedMatchersLeaveOnlyTheirOwnMetricUnknown(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$ok = true;
// Even plausible captures cannot override failed or non-native match status.
foreach (['latency', 'blocked', 'raid'] as $phase) {
    $values = [null, false, true, 0.0, 1.0, 2, '0', '1', [], new \stdClass()];
    if ($phase !== 'raid') $values[] = 0;
    foreach ($values as $status) {
        $statuses = [$phase => $status];
        $expected = array_replace($baseline, [$phase === 'raid' ? 'mdSyncActive' : 'procsBlocked' => null]);
        $result = $phase === 'latency' ? pmssDiskIostatReadIopingHomeMs() : pmssDiskIostatReadContention('/fixture/proc');
        $ok = ($result === ($phase === 'latency' ? null : $expected)) && $ok;
    }
}
echo json_encode([$ok]);
PHP));
    }

    public function testMalformedCapturesCannotInvokeHooksOrConsumeStreams(): void
    {
        $this->assertSame([true, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('7', static function ($containers, $stream) {
    $containers[] = new class extends \ArrayObject {
        public function offsetExists($key): bool { throw new \Error('unexpected capture lookup'); }
    };
    // Reject malformed whole rows and individual fields before any lookup or conversion.
    $cases = array_merge([null, false, true, 0, 1, 0.5, '7', [], [0 => '7'], [2 => '7']], array_values($containers));
    foreach (array_merge([null, false, true, 0, 1, 0.5], array_values($containers)) as $value) $cases[] = [1 => $value];
    $ok = true;
    foreach (['latency', 'blocked'] as $phase) foreach ($cases as $capture) {
        $GLOBALS['captures'] = [$phase => $capture];
        $result = $phase === 'latency' ? pmssDiskIostatReadIopingHomeMs() : pmssDiskIostatReadContention('/fixture/proc');
        $expected = $phase === 'latency' ? null : array_replace($GLOBALS['baseline'], ['procsBlocked' => null]);
        $ok = ($result === $expected) && $ok;
    }
    return $ok && ftell($stream) === 0;
}));
PHP));
    }

    public function testNativeMatchesRetainValuesFormattingAndIndependentMissingSources(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$ok = true;
// Preserve decimals, leading zeroes, missing signals and case-sensitive suffixes.
foreach ([['0ms', 0.0], ['0.25ms', 0.25], ['0001.50ms', 1.5], ['1ms', 1.0],
    ['na', null], ['1 ms', null], ['1MS', null], ["1ms\0", null], ['1e2ms', null]] as [$latency, $expected]) {
    $ok = (pmssDiskIostatReadIopingHomeMs() === $expected) && $ok;
}
// Every supported RAID activity pairs with zero, first-match and unavailable counters.
foreach (['resync', 'recovery', 'check', 'reshape', 'idle'] as $kind) {
    $records['mdstat'] = $kind === 'idle' ? "md0 : active raid1\n" : " [=>...] $kind = 2.5%\n";
    foreach ([["procs_blocked 0\n", 0], ["procs_blocked\t0007\r\n", 7],
        ["procs_blocked 2\nprocs_blocked 9\n", 2], ['procs_blocked bad', null], [null, null],
        ['procs_blocked '.PHP_INT_MAX.'0', null]] as [$records['stat'], $blocked]) {
        $expected = array_replace($baseline, ['procsBlocked' => $blocked, 'mdSyncActive' => $kind !== 'idle']);
        $ok = (pmssDiskIostatReadContention('/fixture/proc') === $expected) && $ok;
    }
}
$records['stat'] = "procs_blocked 7\n";
foreach ([null, "idle\0", "resync\0 = 2.5%\n"] as $records['mdstat']) {
    $ok = (pmssDiskIostatReadContention('/fixture/proc') === array_replace($baseline, ['mdSyncActive' => null])) && $ok;
}
echo json_encode([$ok]);
PHP));
    }

    public function testMatcherThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame([true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$ok = true;
// Failure identity survives each match boundary without a replacement fault.
foreach (['latency', 'blocked', 'raid'] as $phase) foreach ([new \RuntimeException('match fault'), new \Error('match fault')] as $failure) {
    $faults = [$phase => $failure];
    $function = $phase === 'latency' ? 'pmssDiskIostatReadIopingHomeMs' : 'pmssDiskIostatReadContention';
    [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\'.$function, $phase === 'latency' ? [] : ['/fixture/proc']);
    $ok = ($result === null && $caught === $failure) && $ok;
}
echo json_encode([$ok]);
PHP));
    }

    public function testValidProbeAndProjectionOrderStayStable(): void
    {
        $this->assertSame([true, true], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$latencyResult = operationObserve(__NAMESPACE__.'\\pmssDiskIostatReadIopingHomeMs');
$contention = operationObserve(__NAMESPACE__.'\\pmssDiskIostatReadContention', ['/fixture/proc']);
echo json_encode([
    $latencyResult === [0.25, [['latency', '/home'], ['match', 'latency', '0.25ms']]],
    $contention === [$baseline, [['read', '/fixture/proc/pressure/io'], ['read', '/fixture/proc/stat'],
        ['read', '/fixture/proc/mdstat'], ['memory', '/fixture/proc/meminfo'],
        ['match', 'blocked', "procs_blocked 7\n"], ['psi', 'some', 'avg300'], ['match', 'raid', "resync = 2.5%\n"]]],
]);
PHP));
    }

    /** Intercept scripts/lib/diskIostat/observe.php observations; numeric decoders stay real. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('DiskIostatMatcherFixture', 'scripts/lib/diskIostat/observe.php', <<<'PHP'
$statuses = $captures = $faults = [];
$latency = '0.25ms';
$records = ['io' => 'some avg300=2.5', 'stat' => "procs_blocked 7\n", 'mdstat' => "resync = 2.5%\n"];
$baseline = ['psiSomeAvg300' => 2.5, 'procsBlocked' => 7, 'dirtyKb' => 128, 'writebackKb' => 0, 'mdSyncActive' => true];
function pmssSystemStatsIopingMs($path) {
    if ($path !== '/home') throw new \Error('unexpected latency target');
    return observe(['latency', $path], $GLOBALS['latency'], 'latency-read');
}
function pmssReadRegularFileContents($path) {
    if (dirname($path) !== '/fixture/proc' && $path !== '/fixture/proc/pressure/io') throw new \Error('unexpected proc target');
    return observe(['read', $path], $GLOBALS['records'][basename($path)] ?? null, 'read');
}
function pmssProcMeminfoFieldsRead($path) {
    if ($path !== '/fixture/proc/meminfo') throw new \Error('unexpected memory target');
    return observe(['memory', $path], ['Dirty' => 128, 'Writeback' => 0], 'memory');
}
function pmssSystemStatsPsiMetricFromRaw($raw, $row, $name) {
    return observe(['psi', $row, $name], \pmssSystemStatsPsiMetricFromRaw($raw, $row, $name), 'psi');
}
PHP
            .\pmssTestingMatcherNativeSource(<<<'PHP'
if (array_key_exists($phase, $GLOBALS['captures'])) $matches = $GLOBALS['captures'][$phase];
return array_key_exists($phase, $GLOBALS['statuses']) ? $GLOBALS['statuses'][$phase] : $result;
PHP
                , <<<'PHP'
$phase = strpos($pattern, 'procs_blocked') !== false ? 'blocked' : (strpos($pattern, 'resync') !== false ? 'raid' : 'latency');
observe(['match', $phase, $subject], null, $phase);
PHP
            ), ['observe', 'operationObserve'], ['../runtime/values.php']);
    }
}
