<?php
/** Verify owned-child recovery after reap faults in scripts/lib/cgroup/userSliceMemsw.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class UserSliceMemswProcessCleanupSafetyTest extends TestCase
{
    public function testReapFaultsRetainOwnershipCleanupAndThrowablePrecedence(): void
    {
        $script = 'namespace MemswProcessCleanupFixture; require '.var_export(dirname(__DIR__, 2).'/testing/processFixture.php', true).';'.<<<'PHP'
use function PMSS\Testing\ProcessFixture\{caseStart, observe, operationCapture, pipeOpen, processOpen, releaseThenObserve, resourcesClose};
// In-memory handles replace the pipe and child; no process or sysfs operation runs.
function function_exists($name) { return $name !== 'proc_terminate' || $GLOBALS['case'] !== 'unavailable'; }
function proc_open($command, $descriptor, &$pipes) {
    observe('open');
    $pipes = [$GLOBALS['pipe'] = pipeOpen(0, 'stdin')];
    return processOpen($pipes, []);
}
function fwrite($handle, $input) { return observe('write', strlen($input)); }
function fclose($handle) { return releaseThenObserve('close', $handle, true); }
function proc_terminate($handle) {
    if ($handle !== $GLOBALS['process']) throw new \LogicException('Unowned child');
    return observe('terminate', $GLOBALS['case'] !== 'terminate-false');
}
function proc_close($handle) {
    if ($handle !== $GLOBALS['process']) throw new \LogicException('Unowned child');
    $stage = ++$GLOBALS['reaps'] === 1 ? 'reap' : 'retry';
    // Model both a failure before reaping and a fault after the child is already gone.
    if ($GLOBALS['case'] === 'already-reaped' || $stage === 'retry' || $GLOBALS['case'] === 'success') {
        return releaseThenObserve($stage, $handle, 0);
    }
    return observe($stage, 0);
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandProcess.php', 'MemswProcessCleanupFixture');
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/cgroup/userSliceMemsw.php', 'MemswProcessCleanupFixture');
        $script .= <<<'PHP'
$rows = [];
$cases = ['success' => [], 'reap' => ['reap'], 'already-reaped' => ['reap'],
    'write-reap' => ['write', 'reap'], 'close-reap' => ['close', 'reap'],
    'all' => ['write', 'close', 'reap'], 'terminate' => ['reap', 'terminate'],
    'retry' => ['reap', 'retry'], 'combined' => ['reap', 'terminate', 'retry'],
    'terminate-false' => ['reap'], 'unavailable' => ['reap']];
foreach ([\RuntimeException::class, \Error::class] as $kind) {
    foreach ($cases as $case => $stages) {
        caseStart($stages, $kind);
        $GLOBALS['case'] = $case; $GLOBALS['reaps'] = 0; $GLOBALS['pipe'] = null;
        [$result, $caught] = operationCapture(__NAMESPACE__.'\\pmssUserSliceMemswWrite', ['/fixture/memory limit', '-1']);
        $expectedFault = $stages === [] ? null : $GLOBALS['faults'][end($stages)];
        $rows[] = [$case, $result, $caught === $expectedFault, $GLOBALS['events'],
            is_resource($GLOBALS['pipe']), is_resource($GLOBALS['process'])];
        // Inspect ownership first, then release any leaked fixture handles.
        resourcesClose();
    }
}
echo json_encode($rows);
PHP;
        $rows = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(22, count($rows));
        foreach ($rows as [$case, $result, $sameFault, $events, $pipeLive, $childLive]) {
            $expected = ['open', 'write', 'close', 'reap'];
            if (!in_array($case, ['success', 'already-reaped'], true)) {
                if ($case !== 'unavailable') $expected[] = 'terminate';
                $expected[] = 'retry';
            }
            $this->assertSame($case === 'success' ? true : null, $result, $case);
            $this->assertTrue($sameFault, $case);
            $this->assertSame($expected, $events, $case);
            $this->assertSame([false, false], [$pipeLive, $childLive], $case);
        }
    }
}
