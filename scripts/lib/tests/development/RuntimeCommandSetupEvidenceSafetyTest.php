<?php
/** Verify native command-pipe setup evidence with memory streams and intercepted process operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime/commandPipes.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeCommandSetupEvidenceSafetyTest extends TestCase
{
    /** Unknown setup results cannot authorize draining, even when truthy or returned after closing stdin. */
    public function testMalformedSetupResultsRetainFailureAndCleanupContracts(): void
    {
        $script = $this->fixture().<<<'PHP'
$observed = \pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    $values = array_merge([false, null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'true'],
        array_values($containers));
    $count = 0; $failures = [];
    foreach (['stdin', 'blocking-1', 'blocking-2'] as $stage) foreach ([false, true] as $stdinLive) {
        foreach ($values as $value) {
            $expected = ['open', 'close-0', ['blocking', 1, false]];
            if ($stage !== 'blocking-1') $expected[] = ['blocking', 2, false];
            if ($stdinLive) $expected[] = 'close-0';
            $expected = array_merge($expected, ['close-1', 'close-2', 'terminate', 'reap']);
            $result = ['rc' => 17, 'stdout' => '', 'stderr' => 'proc_open pipes unavailable',
                'timed_out' => false, 'launch_failed' => false, 'pipe_failed' => true];
            if (setupObserve($stage, $value, $stdinLive) !== [$result, true, false, $expected]
                || !is_resource($stream) || ftell($stream) !== 0) {
                $failures[] = [$stage, gettype($value), $stdinLive];
            }
            ++$count;
        }
    }
    return [$count, $failures];
});
echo json_encode($observed);
PHP;
        // Shared input capture also verifies conversion hooks and caller-owned resources remain untouched.
        $this->assertSame([[138, []], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    /** Native success preserves capture bytes, result fields, setup order and complete resource release. */
    public function testNativeSuccessPreservesCaptureAndReaping(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['stdin', 'blocking-1', 'blocking-2'] as $stage) $rows[] = setupObserve($stage, true, false);
echo json_encode($rows);
PHP;
        $result = ['rc' => 7, 'stdout' => "out\0bytes\n", 'stderr' => "err\0bytes\n",
            'timed_out' => false, 'launch_failed' => false, 'pipe_failed' => false];
        $events = ['open', 'close-0', ['blocking', 1, false], ['blocking', 2, false],
            'clock', 'drain', 'close-1', 'close-2', 'reap'];
        $this->assertSame(array_fill(0, 3, [$result, true, false, $events]), $this->pmssRunInlinePhpJson($script));
    }

    /** Inline scripts/lib/runtime/commandProcess.php beside fake OS operations and the real pipe cleanup. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('CommandSetupEvidenceFixture')
            .'require '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function pmssCommandProcessGroupWrap($command, $timeout) { return $command; }
function proc_open($command, $descriptor, &$pipes, $cwd = null, $env = null) {
    observe('open');
    return processOpen($pipes, array_keys($descriptor));
}
function get_resource_type($handle) {
    return $handle === $GLOBALS['process'] ? 'process' : \get_resource_type($handle);
}
function fclose($handle) {
    $phase = 'close-'.$GLOBALS['names'][(int) $handle];
    if ($phase === 'close-0' && !$GLOBALS['stdinObserved']) {
        $GLOBALS['stdinObserved'] = true;
        // Both failure outcomes must be safe: stdin can remain live or already be closed.
        if (!$GLOBALS['stdinLive']) \fclose($handle);
        return observe($phase, $GLOBALS['stage'] === 'stdin' ? $GLOBALS['value'] : true);
    }
    return releaseThenObserve($phase, $handle, true);
}
function stream_set_blocking($handle, $mode) {
    $index = $GLOBALS['names'][(int) $handle];
    return observe(['blocking', $index, $mode], $GLOBALS['stage'] === 'blocking-'.$index
        ? $GLOBALS['value'] : true, 'blocking-'.$index);
}
function microtime($asFloat) { return observe('clock', 100.0); }
function proc_terminate($process) { return observe('terminate', true); }
function proc_close($process) { return releaseThenObserve('reap', $process, 7); }
function pmssCommandOutputPipesDrain(...$unused) {
    return observe('drain', ['stdout' => "out\0bytes\n", 'stderr' => "err\0bytes\n", 'timed_out' => false]);
}
function setupObserve($stage, $value, $stdinLive) {
    caseStart([], null);
    $GLOBALS['stage'] = $stage; $GLOBALS['value'] = $value;
    $GLOBALS['stdinLive'] = $stdinLive; $GLOBALS['stdinObserved'] = false;
    [$result, $caught, $live] = operationCaptureAndClose(__NAMESPACE__.'\\pmssCommandPipedCapture',
        ['fixture-command', 'fixture-command', 0, 0, false, 'launch failure', 17]);
    return [$result, $caught === null, $live, $GLOBALS['events']];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        // Export only descriptor/cleanup functions so the drain shim cannot be redeclared.
        $script .= 'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime/commandPipes.php'), true).';';
        return $script.\pmssTestingFunctionExports(['pmssProcessPipeDescriptorSpec', 'pmssProcessPipesClose'],
            'CommandSetupEvidenceFixture')
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandProcess.php', 'CommandSetupEvidenceFixture');
    }
}
