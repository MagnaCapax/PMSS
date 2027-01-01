<?php
/** Verify timeout finalization releases its child after termination faults without real processes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class RuntimeCommandTimeoutCleanupSafetyTest extends CaseRowsTestCase
{
    public function testTimeoutFinalizationReapsBeforeLoggingAndPreservesFaultPrecedence(): void
    {
        $cases = $expected = [];
        foreach (['SIGTERM' => 124, 'SIGKILL' => 137] as $signal => $rc) {
            foreach ([-1, 0, 9, false] as $closeResult) {
                $cases[] = [$signal, $closeResult, []];
                $expected[] = [$rc, true, false, ['terminate', 'reap', 'clock', 'log'],
                    ['fixture-command', 5, 10.5, $signal, $rc]];
                foreach ([['terminate'], ['reap-1-before'], ['reap-1-after'], ['clock'], ['log'],
                    ['terminate', 'reap-1-before'], ['terminate', 'reap-1-after']] as $phases) {
                    $cases[] = [$signal, $closeResult, $phases];
                    $last = end($phases);
                    $trace = ['terminate', 'reap'];
                    if ($last === 'clock' || $last === 'log') $trace[] = 'clock';
                    if ($last === 'log') $trace[] = 'log';
                    array_push($expected, ...array_fill(0, 2, [null, true, $last === 'reap-1-before', $trace,
                        $last === 'log' ? ['fixture-command', 5, 10.5, $signal, $rc] : null]));
                }
            }
        }
        // Load the real finalizer and shared cleanup into the process interception namespace.
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture(
            $this->fixture(), $cases, <<<'PHP'
[$signal, $closeResult, $phases] = $case;
foreach (caseKinds($phases, $phases !== []) as $kind) {
    // Distinct families expose which failure wins when termination and reaping both throw.
    if (count($phases) > 1) {
        $otherKind = $kind === \Error::class ? \RuntimeException::class : \Error::class;
        $GLOBALS['faults'][$phases[1]] = new $otherKind($phases[1]);
    }
    $GLOBALS['log'] = null;
    $process = processOpen($pipes, []);
    [$result, $caught, $live] = operationCaptureAndClose(__NAMESPACE__.'\\pmssCommandTimeoutClose',
        [$process, 'fixture-command', 5, 2.0]);
    $expectedFault = $phases === [] ? null : $GLOBALS['faults'][end($phases)];
    $rows[] = [$result, $caught === $expectedFault, $live, $GLOBALS['events'], $GLOBALS['log']];
}
PHP));
    }

    /** Later diagnostics cannot replace a failed finalization; a fresh child still finalizes normally. */
    public function testPendingFaultsStopAtTheFailedBoundaryAndFreshCallsRecover(): void
    {
        $boundaries = [
            ['terminate', ['clock', 'log'], ['terminate', 'reap'], false],
            ['reap-1-before', ['reap-1-after', 'clock', 'log'], ['terminate', 'reap'], true],
            ['reap-1-after', ['clock', 'log'], ['terminate', 'reap'], false],
            ['clock', ['log'], ['terminate', 'reap', 'clock'], false],
        ];
        $cases = $expected = [];
        foreach (['SIGTERM' => 124, 'SIGKILL' => 137] as $signal => $rc) {
            foreach ([-1, 0, 9, false] as $closeResult) {
                foreach ($boundaries as [$phase, $later, $trace, $live]) {
                    // Visit each pending fault alone and all of them together, independently typed.
                    $pendingSets = array_map(static function ($key): array { return [$key]; }, $later);
                    if (count($later) > 1) $pendingSets[] = $later;
                    foreach ($pendingSets as $pending) {
                        foreach (['RuntimeException', 'Error'] as $firstKind) {
                            foreach (['RuntimeException', 'Error'] as $laterKind) {
                                $cases[] = [$signal, $closeResult, $phase, $pending, $firstKind, $laterKind];
                                $expected[] = [[null, true, $live, $trace, null],
                                    [$rc, true, false, ['terminate', 'reap', 'clock', 'log'],
                                        ['fixture-command', 5, 10.5, $signal, $rc]]];
                            }
                        }
                    }
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), $cases, <<<'PHP'
[$signal, $closeResult, $phase, $pending, $firstKind, $laterKind] = $case;
caseStart([$phase], $firstKind);
$primary = $GLOBALS['faults'][$phase];
foreach ($pending as $key) $GLOBALS['faults'][$key] = new $laterKind($key);
$GLOBALS['log'] = null;
$process = processOpen($pipes, []);
[$result, $caught, $live] = operationCaptureAndClose(__NAMESPACE__.'\\pmssCommandTimeoutClose',
    [$process, 'fixture-command', 5, 2.0]);
$failed = [$result, $caught === $primary, $live, $GLOBALS['events'], $GLOBALS['log']];
// Fixture-only cleanup above releases a child when the injected reap failed before closure.
caseStart([], null);
$GLOBALS['log'] = null;
$process = processOpen($pipes, []);
[$result, $caught, $live] = operationCaptureAndClose(__NAMESPACE__.'\\pmssCommandTimeoutClose',
    [$process, 'fixture-command', 5, 2.0]);
$rows[] = [$failed, [$result, $caught === null, $live, $GLOBALS['events'], $GLOBALS['log']]];
PHP));
    }

    /** Share memory-only process and clock interception across ordinary and pending-fault cases. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('CommandTimeoutCleanupFixture', 'scripts/lib/runtime/commandProcess.php', <<<'PHP'
function pmssCommandTimeoutTerminate($process) { return observe('terminate', $GLOBALS['signal']); }
function proc_close($process) { return release('reap', $process, $GLOBALS['closeResult']); }
function microtime($asFloat) { return observe('clock', 12.5); }
function pmssTimeoutFireLog(...$arguments) {
    $GLOBALS['log'] = $arguments;
    observe('log');
}
PHP
            , ['caseStart', 'caseKinds', 'operationCaptureAndClose', 'observe', 'processOpen', 'release'], ['commandTimeoutClose.php']);
    }
}
