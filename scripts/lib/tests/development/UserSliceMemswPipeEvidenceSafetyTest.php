<?php
/** Verify stdin and close evidence in scripts/lib/cgroup/userSliceMemsw.php without processes or sysfs writes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class UserSliceMemswPipeEvidenceSafetyTest extends TestCase
{
    public function testInvalidStdinIsNeverUsedAndTheOwnedChildIsReaped(): void
    {
        $script = $this->fixture().<<<'PHP'
$values = \pmssTestingInvalidStreamValues($context, [null, false, true, 0, 1, -1, 0.0, 1.0, '', '1']);
$rows = [];
// Include a missing descriptor as well as closed streams and other resource types.
foreach (array_merge(['missing'], array_keys($values)) as $case) {
    caseStart([], null);
    $GLOBALS['stage'] = 'stdin'; $GLOBALS['missing'] = $case === 'missing';
    $GLOBALS['value'] = $case === 'missing' ? null : $values[$case];
    [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssUserSliceMemswWrite', ['/fixture/limit', '4096']);
    $rows[] = [$result, $caught === null, $GLOBALS['events'], resourcesLive()];
    resourcesClose();
}
// The rejected context remains caller-owned; it cannot be passed to fclose().
echo json_encode([$rows, is_resource($context)]);
PHP;
        $this->assertSame([array_fill(0, 15, [false, true, ['open', 'terminate', 'reap'], false]), true],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testMissingStdinCleanupFaultsStillReapAndPreserveThrowablePrecedence(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([['terminate'], ['reap'], ['terminate', 'reap']] as $stages) {
    foreach (caseKinds($stages) as $kind) {
        $GLOBALS['stage'] = 'stdin'; $GLOBALS['missing'] = true;
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssUserSliceMemswWrite', ['/fixture/limit', '4096']);
        $rows[] = [$result, $caught === $GLOBALS['faults'][end($stages)], $GLOBALS['events'], resourcesLive()];
        resourcesClose();
    }
}
echo json_encode($rows);
PHP;
        // Even a termination fault must attempt reaping; the later fault keeps finally precedence.
        $this->assertSame(array_fill(0, 6, [null, true, ['open', 'terminate', 'reap'], false]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testOnlyNativeCloseSuccessCanCertifyAWrite(): void
    {
        $script = $this->fixture().<<<'PHP'
$observed = \pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    $values = array_merge([true, false, null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'true'],
        array_values($containers));
    $rows = [];
    foreach ($values as $value) {
        caseStart([], null);
        $GLOBALS['stage'] = 'close'; $GLOBALS['value'] = $value;
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssUserSliceMemswWrite', ['/fixture/limit', '4096']);
        $rows[] = [$result === ($value === true), $caught === null, $GLOBALS['events'], resourcesLive(), ftell($stream)];
        resourcesClose();
    }
    return $rows;
});
echo json_encode($observed);
PHP;
        $expected = array_fill(0, 24, [true, true, ['open', ['write', "4096\n"], 'close', 'reap'], false, 0]);
        // Text conversion hooks and caller-owned streams must stay untouched.
        $this->assertSame([$expected, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    /** Keep native stream identity checks while intercepting every process operation. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('MemswPipeEvidenceFixture',
            ['caseStart', 'caseKinds', 'observe', 'processOpen', 'releaseThenObserve', 'resourcesLive', 'resourcesClose'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function proc_open($command, $descriptor, &$pipes) {
    observe('open');
    $process = processOpen($pipes, ['stdin']);
    if ($GLOBALS['stage'] === 'stdin') {
        \fclose($pipes[0]);
        if ($GLOBALS['missing']) unset($pipes[0]);
        else $pipes[0] = $GLOBALS['value'];
    }
    return $process;
}
function fwrite($handle, $input) { return observe(['write', $input], strlen($input), 'write'); }
function fclose($handle) {
    return releaseThenObserve('close', $handle, $GLOBALS['stage'] === 'close' ? $GLOBALS['value'] : true);
}
function proc_terminate($handle) {
    if ($handle !== $GLOBALS['process']) throw new \LogicException('Unowned child');
    return observe('terminate', true);
}
function proc_close($handle) {
    if ($handle !== $GLOBALS['process']) throw new \LogicException('Unowned child');
    return releaseThenObserve('reap', $handle, 0);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandProcess.php', 'MemswPipeEvidenceFixture')
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/cgroup/userSliceMemsw.php', 'MemswPipeEvidenceFixture');
    }
}
