<?php
/** Verify timeout finalization releases its child after termination faults without real processes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../runtime/commandTimeout.php';

class RuntimeCommandTimeoutCleanupSafetyTest extends TestCase
{
    public function testTimeoutFinalizationReapsBeforeLoggingAndPreservesFaultPrecedence(): void
    {
        // Export the real finalizer and shared cleanup into the process interception namespace.
        $script = \PMSS\Testing\ProcessFixture\source('CommandTimeoutCleanupFixture').<<<'PHP'
function pmssCommandTimeoutTerminate($process) { return observe('terminate', $GLOBALS['signal']); }
function proc_close($process) { return release('reap', $process, $GLOBALS['closeResult']); }
function microtime($asFloat) { return observe('clock', 12.5); }
function pmssTimeoutFireLog(...$arguments) {
    $GLOBALS['log'] = $arguments;
    observe('log');
}
PHP;
        $script .= \pmssTestingFunctionExports(['pmssProcessTerminateAndClose', 'pmssCommandTimeoutClose'],
            'CommandTimeoutCleanupFixture');
        $script .= <<<'PHP'
$rows = [];
foreach (json_decode(getenv('PMSS_TEST_TIMEOUT_CLEANUP'), true) as [$signal, $closeResult, $phases, $kind]) {
    caseStart($phases, $kind);
    // Distinct families expose which failure wins when termination and reaping both throw.
    if (count($phases) > 1) {
        $otherKind = $kind === 'Error' ? 'RuntimeException' : 'Error';
        $GLOBALS['faults'][$phases[1]] = new $otherKind($phases[1]);
    }
    $GLOBALS['signal'] = $signal; $GLOBALS['closeResult'] = $closeResult; $GLOBALS['log'] = null;
    $process = processOpen($pipes, []);
    [$result, $caught, $live] = operationCapture(__NAMESPACE__.'\\pmssCommandTimeoutClose',
        [$process, 'fixture-command', 5, 2.0]);
    $expectedFault = $phases === [] ? null : $GLOBALS['faults'][end($phases)];
    $rows[] = [$result, $caught === $expectedFault, $live, $GLOBALS['events'], $GLOBALS['log']];
    // Inspect ownership before fixture cleanup, including a reap fault before actual closure.
    resourcesClose();
}
echo json_encode($rows);
PHP;
        $cases = $expected = [];
        foreach (['SIGTERM' => 124, 'SIGKILL' => 137] as $signal => $rc) {
            foreach ([-1, 0, 9, false] as $closeResult) {
                $cases[] = [$signal, $closeResult, [], null];
                $expected[] = [$rc, true, false, ['terminate', 'reap', 'clock', 'log'],
                    ['fixture-command', 5, 10.5, $signal, $rc]];
                foreach (['RuntimeException', 'Error'] as $kind) {
                    foreach ([['terminate'], ['reap-1-before'], ['reap-1-after'], ['clock'], ['log'],
                        ['terminate', 'reap-1-before'], ['terminate', 'reap-1-after']] as $phases) {
                        $cases[] = [$signal, $closeResult, $phases, $kind];
                        $last = end($phases);
                        $trace = ['terminate', 'reap'];
                        if ($last === 'clock' || $last === 'log') $trace[] = 'clock';
                        if ($last === 'log') $trace[] = 'log';
                        $expected[] = [null, true, $last === 'reap-1-before', $trace,
                            $last === 'log' ? ['fixture-command', 5, 10.5, $signal, $rc] : null];
                    }
                }
            }
        }
        $rows = $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_TIMEOUT_CLEANUP' => json_encode($cases)]);
        $this->assertSame(count($cases), count($rows));
        foreach ($cases as $index => $case) $this->assertSame($expected[$index], $rows[$index], json_encode($case));
    }
}
