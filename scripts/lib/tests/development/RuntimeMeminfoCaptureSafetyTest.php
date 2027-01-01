<?php
/** Verify meminfo capture shapes and counter ordering without reading host files. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../testing/matcherFixture.php';

class RuntimeMeminfoCaptureSafetyTest extends TextContainerTestCase
{
    use TextContainerEvidenceTestTrait;
    public function testMalformedCapturesCannotSupplyOrOverwriteMemoryCounters(): void
    {
        $this->assertSame([true], $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$override = true;
$cases = [null, false, true, 0, 1, 0.5, '2048', [], [1 => 'MemTotal'], [2 => '2048']];
foreach (\pmssTestingFieldMutations([1 => 'MemTotal', 2 => '2048'], [1, 2],
    [null, false, true, 0, 1, 0.5, [], ['2048']]) as [, $capture]) $cases[] = $capture;
foreach ($cases as $captures) {
    foreach ([
        [['MemTotal: 2048 kB'], [], 0],
        [['MemTotal: 1024 kB', 'MemTotal: 2048 kB'], ['MemTotal' => 1024], 1],
        [['MemTotal: 2048 kB', 'MemTotal: 4096 kB'], ['MemTotal' => 4096], 4],
    ] as [$middle, $expected, $mib]) {
        $lines = array_merge(['MemFree: 512 kB'], $middle, ['HugePages_Total: 0']);
        $valid = $valid && pmssProcMeminfoFieldsRead('/fixture/meminfo')
            === ['MemFree' => 512] + $expected + ['HugePages_Total' => 0]
            && pmssProcMeminfoTotalMiBRead('/fixture/meminfo') === $mib;
    }
}
PHP, '[$valid]', '$valid = true;'));
    }

    public function testCaptureContainersNeverInvokeHooksOrConsumeStreams(): void
    {
        $this->pmssAssertTextContainerPredicate($this->fixture().'$override = true; $lines = [\'MemTotal: 2048 kB\'];', '2048', <<<'PHP'
    $containers[] = new \PmssTestingOffsetTrap(new \Error('unexpected offset probe'));
    foreach ($containers as $value) {
        foreach ([$value, [1 => $value, 2 => '2048'], [1 => 'MemTotal', 2 => $value]] as $GLOBALS['captures']) {
            if (pmssProcMeminfoFieldsRead('/fixture/meminfo') !== []
                || pmssProcMeminfoTotalMiBRead('/fixture/meminfo') !== 0) return false;
        }
    }
PHP);
    }

    public function testNativeCapturesKeepUnitsBoundsZeroesAndDuplicateOrdering(): void
    {
        $this->assertSame([true], $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach ([
    [[], [], 0],
    [['MemTotal: 0002048 kB', 'MemFree: 0 kB'], ['MemTotal' => 2048, 'MemFree' => 0], 2],
    [["MemTotal:\t4096 \t kB\r", 'HugePages_Total: 0002'], ['MemTotal' => 4096, 'HugePages_Total' => 2], 4],
    [['MemFree: 512', 'MemTotal: 2048', 'MemTotal: 4096 kB'], ['MemFree' => 512, 'MemTotal' => 4096], 4],
    [['MemTotal: 2048 kB', 'MemTotal: '.PHP_INT_MAX.'0 kB'], ['MemTotal' => 2048], 2],
    [['MemFree: '.PHP_INT_MAX.' kB'], ['MemFree' => PHP_INT_MAX], 0],
    [["MemTotal: 2048 kB\0", 'MemFree: 512 kB', 'MemTotal: nope'], ['MemFree' => 512], 0],
    [['MemTotal: 0 kB', 'HugePages_Total: 0'], ['MemTotal' => 0, 'HugePages_Total' => 0], 0],
] as [$lines, $expected, $mib]) {
    $valid = $valid && pmssProcMeminfoFieldsRead('/fixture/meminfo') === $expected
        && pmssProcMeminfoTotalMiBRead('/fixture/meminfo') === $mib;
}
PHP, '[$valid]', '$valid = true;'));
    }

    public function testObservationThrowablesRetainTheirIdentity(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
$lines = ['MemTotal: 2048 kB'];
$complete = [['read', '/fixture/meminfo'], ['match', 'MemTotal: 2048 kB']];
foreach (\pmssTestingPhaseFaults(['read', 'match'], 'meminfo fault', 'pending match fault') as [$phase, $failure, $injected]) {
    foreach (['pmssProcMeminfoFieldsRead' => ['MemTotal' => 2048], 'pmssProcMeminfoTotalMiBRead' => 2] as $function => $expected) {
        $GLOBALS['faults'] = $injected;
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\'.$function, ['/fixture/meminfo']);
        if ($result !== null || $caught !== $failure
            || $events !== array_slice($complete, 0, $phase === 'read' ? 1 : 2)) $rows[] = [$phase, $function];
        // Reset only the injected faults: the same decoder must work on its next invocation.
        $GLOBALS['faults'] = [];
        if (operationObserve(__NAMESPACE__.'\\'.$function, ['/fixture/meminfo']) !== [$expected, $complete]) $rows[] = $function;
    }
}
PHP);
    }

    public function testEmptyAndCorruptRowsSkipPendingMatcherFaultsAndRecover(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
$cases = [[]];
foreach (\pmssTestingNulInsertions('MemTotal: 2048 kB') as $line) $cases[] = [$line];
foreach (\pmssTestingFaults('pending match fault', true) as $pending) {
    foreach ($cases as $lines) {
        $GLOBALS['faults'] = ['match' => $pending];
        foreach (['pmssProcMeminfoFieldsRead' => [], 'pmssProcMeminfoTotalMiBRead' => 0] as $function => $expected) {
            if (operationObserve(__NAMESPACE__.'\\'.$function, ['/fixture/meminfo'])
                !== [$expected, [['read', '/fixture/meminfo']]]) $rows[] = [$function, $lines];
        }
        // An empty observation or corrupt counter must not poison later valid collection.
        $GLOBALS['faults'] = [];
        $lines = ['MemTotal: 4096 kB'];
        $complete = [['read', '/fixture/meminfo'], ['match', 'MemTotal: 4096 kB']];
        foreach (['pmssProcMeminfoFieldsRead' => ['MemTotal' => 4096], 'pmssProcMeminfoTotalMiBRead' => 4] as $function => $expected) {
            if (operationObserve(__NAMESPACE__.'\\'.$function, ['/fixture/meminfo']) !== [$expected, $complete]) $rows[] = $function;
        }
    }
}
PHP);
    }

    /** Intercept scripts/lib/runtime/filesystemHost.php reads and matching in the child namespace. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeMeminfoCaptureFixture', 'scripts/lib/runtime/filesystemHost.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
$override = false;
$captures = null;
$lines = $GLOBALS['faults'] = [];
function pmssReadRegularFileNonEmptyLines($path) {
    return observe(['read', $path], $GLOBALS['lines'], 'read');
}
PHP
            .\pmssTestingMatcherCaptureSource('$GLOBALS[\'override\'] && $subject === \'MemTotal: 2048 kB\'',
                'observe([\'match\', $subject], null, \'match\');')
            , ['observe', 'operationObserve', 'operationCaptureObserve'], ['values.php']);
    }
}
