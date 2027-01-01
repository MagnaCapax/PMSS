<?php
/** Verify command working-directory evidence without filesystem probes or child launches. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class RuntimeCommandCwdEvidenceSafetyTest extends CaseRowsTestCase
{
    private const FAILURE = ['rc' => 17, 'stdout' => '', 'stderr' => 'unsafe proc_open cwd',
        'timed_out' => false, 'launch_failed' => true, 'pipe_failed' => false];

    /** Both truthy and falsy corruption retain the existing launch-failure result. */
    public function testUnknownDirectoryEvidenceCannotAuthorizeEitherLaunchMode(): void
    {
        $this->assertSame([array_fill(0, 44, [self::FAILURE, [['directory', '/fixture/work']]]),
            true, false, 0, 0, 0], $this->pmssRunTextContainerRowsFixture($this->fixture(), '1', <<<'PHP'
    // Conversion hooks and caller-owned resources cannot establish directory availability.
    foreach ([false, true] as $inherited) {
        foreach (array_merge([null, false, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1', 'true'], $containers) as $value) {
            $GLOBALS['directory'] = $value;
            $rows[] = captureObserve('/fixture/work', $inherited);
        }
    }
PHP));
    }

    /** Positive probe stubs must not let malformed raw paths reach filesystem operations. */
    public function testMalformedPathBytesStopBeforeDirectoryProbes(): void
    {
        $this->assertSame(array_fill(0, 10, [self::FAILURE, []]),
            $this->pmssRunCaseRowsFixture($this->fixture(), [false, true], <<<'PHP'
    foreach (['', "\0", "\0/fixture/work", "/fixture/wo\0rk", "/fixture/work\0"] as $path) {
        $rows[] = captureObserve($path, $case);
    }
PHP));
    }

    /** Preserve literal paths and the inherited-terminal mode's existing omission of cwd. */
    public function testNativeSuccessAndOmittedDirectoriesPreserveLaunchArguments(): void
    {
        $paths = [null, '/fixture/work', 'relative/work', '/fixture/with spaces', "/fixture/tail\n", '0'];
        $expected = [];
        $failure = array_replace(self::FAILURE, ['stderr' => 'fixture launch failed']);
        foreach ([false, true] as $inherited) foreach ($paths as $path) {
            $events = $path === null ? [] : [['directory', $path]];
            if (!$inherited) $events = array_merge($events, [['wrap', 'fixture-command', 0], 'descriptor']);
            $events[] = ['open', 'fixture-command', $inherited ? [] : [0 => ['pipe', 'r']],
                $inherited ? null : $path, null];
            $expected[] = [$failure, $events];
        }
        $this->assertSame($expected, $this->pmssRunObservationCasesFixture($this->fixture(), $paths, <<<'PHP'
foreach ([false, true] as $inherited) foreach ($cases as $path) $rows[] = captureObserve($path, $inherited);
PHP));
    }

    /** Probe exceptions and errors keep their identity without process setup or retry. */
    public function testDirectoryProbeFaultsPropagateBeforeAnyLaunch(): void
    {
        $this->assertSame(array_fill(0, 4, [null, true, [['directory', '/fixture/work']]]),
            $this->pmssRunCaseRowsFixture($this->fixture(), [false, true], <<<'PHP'
    array_push($rows, ...operationFaultRows(['directory' => 'directory probe fault'],
        __NAMESPACE__.'\\captureObserve', ['/fixture/work', $case]));
PHP));
    }

    /** Invalid paths and refused probes skip armed launch faults; valid controls reach them without acquisition. */
    public function testRefusedDirectoriesSkipPendingLaunchFaultsAndFreshCallsRecover(): void
    {
        $cases = [];
        foreach (['', "\0", "/fixture/wo\0rk"] as $path) $cases[] = [$path, true, []];
        foreach ([null, false, 1, '1', []] as $value) $cases[] = ['/fixture/work', $value, [['directory', '/fixture/work']]];
        $this->assertSame([], $this->pmssRunObservationCasesFixture($this->fixture(), $cases, <<<'PHP'
foreach ([false, true] as $inherited) foreach ($cases as [$path, $evidence, $refusedTrace])
foreach (array_merge(['directory', 'open'], $inherited ? [] : ['wrap', 'descriptor']) as $phase)
foreach (['RuntimeException', 'Error'] as $kind) {
    // A directory fault is pending only when raw path validation skips the probe entirely.
    if ($phase === 'directory' && $refusedTrace !== []) continue;
    $pending = new $kind('pending launch boundary');
    $GLOBALS['directory'] = $evidence;
    $GLOBALS['faults'] = [$phase => $pending];
    [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\captureObserve', [$path, $inherited]);
    $failure = ['rc' => 17, 'stdout' => '', 'stderr' => 'unsafe proc_open cwd',
        'timed_out' => false, 'launch_failed' => true, 'pipe_failed' => false];
    $case = [$inherited, $path, $evidence, $phase, $kind];
    if ([$result, $caught, $GLOBALS['events']] !== [[$failure, $refusedTrace], null, $refusedTrace]) $rows[] = $case;
    // Correcting the evidence must expose the same armed boundary, including the inherited open path.
    $GLOBALS['directory'] = true;
    [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\captureObserve', ['/fixture/work', $inherited]);
    $trace = [['directory', '/fixture/work']];
    if ($phase !== 'directory' && !$inherited) $trace[] = ['wrap', 'fixture-command', 0];
    if (in_array($phase, ['descriptor', 'open'], true) && !$inherited) $trace[] = 'descriptor';
    if ($phase === 'open') $trace[] = ['open', 'fixture-command', $inherited ? [] : [0 => ['pipe', 'r']],
        $inherited ? null : '/fixture/work', null];
    if ([$result, $caught === $pending, $GLOBALS['events']] !== [null, true, $trace]) $rows[] = ['control', $case];
    // The acquisition stub still refuses launch; successful recovery preserves arguments and failure fields.
    $GLOBALS['faults'] = [];
    $trace = [['directory', '/fixture/work']];
    if (!$inherited) $trace = array_merge($trace, [['wrap', 'fixture-command', 0], 'descriptor']);
    $trace[] = ['open', 'fixture-command', $inherited ? [] : [0 => ['pipe', 'r']],
        $inherited ? null : '/fixture/work', null];
    $failure['stderr'] = 'fixture launch failed';
    if (captureObserve('/fixture/work', $inherited) !== [$failure, $trace]) $rows[] = ['recovery', $case];
}
PHP));
    }

    /** Intercept scripts/lib/runtime/commandProcess.php before any real process can be acquired. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('CommandCwdEvidenceFixture', 'scripts/lib/runtime/commandProcess.php',
            'require_once '.var_export(dirname(__DIR__, 2).'/runtime/filesystem.php', true).';'.<<<'PHP'
function is_dir($path) { return observe(['directory', $path], $GLOBALS['directory'], 'directory'); }
function pmssCommandProcessGroupWrap($command, $timeout) { return observe(['wrap', $command, $timeout], $command, 'wrap'); }
function pmssProcessPipeDescriptorSpec() { return observe('descriptor', [0 => ['pipe', 'r']]); }
function proc_open($command, $descriptor, &$pipes, $cwd = null, $env = null) {
    // Record forwarding while refusing acquisition; no child or host descriptor is created.
    return observe(['open', $command, $descriptor, $cwd, $env], false, 'open');
}
function captureObserve($cwd, $inherited) {
    return operationObserve(__NAMESPACE__.'\\pmssCommandProcessCapture',
        ['fixture-command', 'fixture-command', 0, 0, false, 'fixture launch failed', 17,
            false, 'fixture stream failure', $cwd, null, $inherited]);
}
$GLOBALS['directory'] = true;
// Suppressed warnings must fail the fixture too, rather than hide an invalid observation.
PHP
            , ['observe', 'operationObserve', 'operationFaultRows']);
    }
}
