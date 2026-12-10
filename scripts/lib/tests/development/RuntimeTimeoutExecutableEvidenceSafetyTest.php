<?php
/** Verify executable evidence for timeout wrapping without host probes or child processes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class RuntimeTimeoutExecutableEvidenceSafetyTest extends TestCase
{
    /** Export scripts/lib/runtime/commandTimeout.php's wrapper beside intercepted probes and loggers. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('TimeoutExecutableEvidenceFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function is_executable($path) { return observe($path, $GLOBALS['probes'][$path]); }
function function_exists($name) { return $name === 'logmsg' && $GLOBALS['logger']; }
function logmsg($message) { observe(['logmsg', $message], null, 'log'); }
function error_log($message) { observe(['error_log', $message], true, 'log'); }
function wrapObserve($first, $second, $seconds = 2, $logger = true) {
    $GLOBALS['probes'] = ['/usr/bin/timeout' => $first, '/bin/timeout' => $second];
    $GLOBALS['logger'] = $logger;
    return operationObserve(__NAMESPACE__.'\\pmssCommandProcessGroupWrap', ['printf fixture-command', $seconds]);
}
$warning = 'WARNING: coreutils timeout not found -- command runs WITHOUT process-group '
    .'containment; a daemonizing grandchild can survive its timeout (ADR 0035)';
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.\pmssTestingFunctionExports(['pmssCommandProcessGroupWrap'], 'TimeoutExecutableEvidenceFixture');
    }

    public function testMalformedEvidenceCannotSelectEitherExecutable(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1', static function ($containers, $stream) use ($warning) {
    $checks = [];
    $values = array_merge([null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'true'], array_values($containers));
    foreach ($values as $value) {
        $checks[] = wrapObserve($value, true) === [
            'exec /bin/timeout --kill-after=5s 32s printf fixture-command', ['/usr/bin/timeout', '/bin/timeout']];
        $fallback = ['printf fixture-command', ['/usr/bin/timeout', '/bin/timeout', ['logmsg', $warning]]];
        $checks[] = wrapObserve(false, $value) === $fallback;
        $checks[] = wrapObserve($value, $value) === $fallback;
    }
    return [$checks, ftell($stream)];
}));
PHP;
        // All malformed scalars and containers retain fallback without conversion or stream consumption.
        $this->assertSame([[array_fill(0, 66, true), 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeBooleansPreserveCandidateOrderCommandBytesAndWarningChannel(): void
    {
        $script = $this->fixture().<<<'PHP'
$checks = [];
foreach ([true, false] as $logger) foreach ([true, false] as $first) foreach ([true, false] as $second) {
    $events = ['/usr/bin/timeout'];
    if (!$first) $events[] = '/bin/timeout';
    if (!$first && !$second) $events[] = [$logger ? 'logmsg' : 'error_log', $warning];
    $expected = $first || $second ? 'exec '.($first ? '/usr/bin/timeout' : '/bin/timeout')
        .' --kill-after=5s 32s printf fixture-command' : 'printf fixture-command';
    $checks[] = wrapObserve($first, $second, 2, $logger) === [$expected, $events];
}
echo json_encode($checks);
PHP;
        $this->assertSame(array_fill(0, 8, true), $this->pmssRunInlinePhpJson($script));
    }

    public function testUnboundedCommandsSkipProbesAndWarnings(): void
    {
        $script = $this->fixture().<<<'PHP'
$checks = [];
foreach ([0, -1, PHP_INT_MIN] as $seconds) foreach ([true, false] as $logger) {
    $checks[] = wrapObserve(true, true, $seconds, $logger) === ['printf fixture-command', []];
    $checks[] = wrapObserve(false, false, $seconds, $logger) === ['printf fixture-command', []];
}
echo json_encode($checks);
PHP;
        $this->assertSame(array_fill(0, 12, true), $this->pmssRunInlinePhpJson($script));
    }

    public function testProbeFaultsRetainOriginalThrowableWithoutFurtherProbesOrWarnings(): void
    {
        $script = $this->fixture().<<<'PHP'
$checks = [];
foreach (['RuntimeException', 'Error'] as $class) foreach (['/usr/bin/timeout', '/bin/timeout'] as $phase) {
    $failure = new $class('fixture probe failure');
    $GLOBALS['faults'] = [$phase => $failure];
    try { wrapObserve(false, true); $checks[] = false; }
    catch (\Throwable $caught) {
        $checks[] = $caught === $failure && $GLOBALS['events'] === ($phase === '/usr/bin/timeout'
            ? ['/usr/bin/timeout'] : ['/usr/bin/timeout', '/bin/timeout']);
    }
}
echo json_encode($checks);
PHP;
        $this->assertSame(array_fill(0, 4, true), $this->pmssRunInlinePhpJson($script));
    }
}
