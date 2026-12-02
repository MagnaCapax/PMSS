<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

/** Pipe setup faults use memory streams; no command or signal reaches the host. */
class RuntimeCommandFailureCleanupSafetyTest extends TestCase
{
    public function testFailedPipeSetupAttemptsEveryCleanupStage(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('CommandFailureCleanupFixture').<<<'PHP'
function pmssCommandProcessGroupWrap($command, $timeout) { return $command; }
function proc_open($command, $descriptor, &$pipes, $cwd, $env) {
    observe('open');
    $pipes = [];
    foreach ($descriptor as $index => $unused) {
        if ($GLOBALS['case'] === 'missing-'.$index) continue;
        if ($GLOBALS['case'] === 'invalid-'.$index) { $pipes[$index] = false; continue; }
        $pipes[$index] = pipeOpen($index, $index);
    }
    return processOpen($pipes, []);
}
function stream_set_blocking($stream, $mode) {
    $index = $GLOBALS['names'][(int) $stream];
    return observe('blocking-'.$index, $GLOBALS['case'] !== 'blocking-'.$index);
}
function fclose($handle) {
    $phase = 'close-'.$GLOBALS['names'][(int) $handle];
    // A false close may leave stdin open, or close it before reporting failure.
    if ($phase === 'close-0' && $GLOBALS['case'] === 'stdin-live' && !$GLOBALS['stdinFailed']) {
        $GLOBALS['stdinFailed'] = true;
        return observe($phase, false);
    }
    return releaseThenObserve($phase, $handle, !$GLOBALS['returnFalse']);
}
function proc_terminate($process) { return observe('terminate', !$GLOBALS['returnFalse']); }
function proc_close($process) { return releaseThenObserve('reap', $process, -1); }
PHP;
        // Keep the real all-pipe cleanup traversal inside the process fixture.
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandPipes.php', 'CommandFailureCleanupFixture');
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandProcess.php', 'CommandFailureCleanupFixture');
        $script .= <<<'PHP'
$rows = [];
foreach (json_decode(getenv('PMSS_TEST_COMMAND_FAILURE_CLEANUP'), true) as [$case, $phases, $type, $returnFalse]) {
    $GLOBALS['case'] = $case;
    $GLOBALS['returnFalse'] = $returnFalse;
    $GLOBALS['stdinFailed'] = false;
    caseStart($phases, $type, ' failure');
    [$result, $caught, $live] = operationCapture(__NAMESPACE__.'\\pmssCommandPipedCapture',
        ['fixture-command', 'fixture-command', 0, 0, false, 'launch failure', 17]);
    // Cleanup faults supersede setup faults; within pipe cleanup, the first fault wins.
    $expected = null;
    if ($case === 'setup') {
        foreach (['close-0', 'blocking-1', 'blocking-2'] as $phase) {
            if (isset($GLOBALS['faults'][$phase])) { $expected = $GLOBALS['faults'][$phase]; break; }
        }
    }
    foreach (['close-0', 'close-1', 'close-2'] as $phase) {
        if ($case === 'setup' && $phase === 'close-0') continue;
        if (isset($GLOBALS['faults'][$phase])) { $expected = $GLOBALS['faults'][$phase]; break; }
    }
    $expected = $GLOBALS['faults']['reap'] ?? $GLOBALS['faults']['terminate'] ?? $expected;
    $rows[] = [$result, $caught === $expected, $live, $GLOBALS['events']];
    // Release fake resources only after observing any regression's leaked handles.
    resourcesClose();
}
echo json_encode($rows);
PHP;
        $cases = [];
        foreach (['missing-0', 'missing-1', 'missing-2', 'invalid-0', 'invalid-1', 'invalid-2',
            'blocking-1', 'blocking-2'] as $case) {
            foreach ([false, true] as $returnFalse) $cases[] = [$case, [], '', $returnFalse];
        }
        $cases[] = ['setup', [], '', true];
        $cases[] = ['stdin-live', [], '', false];
        foreach (['RuntimeException', 'Error'] as $type) {
            // Both false-close outcomes retain cleanup ordering and throwable precedence.
            foreach ([['close-1'], ['close-2'], ['terminate'], ['reap'],
                ['close-1', 'close-2', 'terminate', 'reap']] as $phases) {
                $cases[] = ['setup', $phases, $type, true];
                $cases[] = ['stdin-live', $phases, $type, false];
            }
            foreach ([['close-0'], ['close-1'], ['close-2'], ['terminate'], ['reap'],
                ['close-0', 'close-1'], ['close-1', 'terminate'], ['terminate', 'reap'],
                ['close-0', 'terminate', 'reap']] as $phases) {
                $cases[] = [in_array('close-2', $phases, true) ? 'missing-0' : 'missing-2', $phases, $type, false];
            }
            // Nonblocking setup fails after stdin has already closed normally.
            $cases[] = ['blocking-2', ['close-1'], $type, false];
            // A thrown setup operation must reach the same cleanup as a false result.
            foreach (['close-0', 'blocking-1', 'blocking-2'] as $phase) {
                $cases[] = ['setup', [$phase], $type, false];
                foreach (['close-1', 'close-2', 'terminate', 'reap'] as $cleanupPhase) {
                    $cases[] = ['setup', [$phase, $cleanupPhase], $type, false];
                }
                $cases[] = ['setup', [$phase, 'close-1', 'close-2', 'terminate', 'reap'], $type, false];
            }
        }
        $rows = $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_COMMAND_FAILURE_CLEANUP' => json_encode($cases)]);
        $this->assertSame(count($cases), count($rows));
        foreach ($cases as $index => [$case, $phases, $type, $returnFalse]) {
            $events = ['open'];
            if ($case === 'setup' || $case === 'stdin-live' || strpos($case, 'blocking-') === 0) {
                $events[] = 'close-0';
                if (!in_array('close-0', $phases, true)) {
                    $events[] = 'blocking-1';
                    if ($case !== 'blocking-1' && !in_array('blocking-1', $phases, true)) $events[] = 'blocking-2';
                }
            }
            if ($case === 'stdin-live') $events[] = 'close-0';
            foreach (range(0, 2) as $pipe) {
                if ($case !== 'missing-'.$pipe && $case !== 'invalid-'.$pipe
                    && !in_array('close-'.$pipe, $events, true)) $events[] = 'close-'.$pipe;
            }
            $events[] = 'terminate';
            $events[] = 'reap';
            $result = $phases === [] ? ['rc' => 17, 'stdout' => '', 'stderr' => 'proc_open pipes unavailable',
                'timed_out' => false, 'launch_failed' => false, 'pipe_failed' => true] : null;
            $this->assertSame([$result, true, false, $events], $rows[$index], json_encode($cases[$index]));
        }
    }
}
