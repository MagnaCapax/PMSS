<?php
/** Verify executable evidence for timeout wrapping without host probes or child processes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

final class RuntimeTimeoutExecutableEvidenceSafetyTest extends TextContainerTestCase
{
    /** Load scripts/lib/runtime/commandTimeout.php beside intercepted probes and loggers. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('TimeoutExecutableEvidenceFixture', 'scripts/lib/runtime/commandTimeout.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'.<<<'PHP'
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
PHP
        );
    }

    public function testMalformedEvidenceCannotSelectEitherExecutable(): void
    {
        // All malformed scalars and containers retain fallback without conversion or stream consumption.
        $this->assertSame([[array_fill(0, 66, true), 0], true, false, 0, 0, 0], $this->pmssRunTextContainerFixture($this->fixture(), '1', <<<'PHP'
    $checks = [];
    foreach (array_merge([null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'true'], $containers) as $value) {
        $checks[] = wrapObserve($value, true) === [
            'exec /bin/timeout --kill-after=5s 32s printf fixture-command', ['/usr/bin/timeout', '/bin/timeout']];
        $fallback = ['printf fixture-command', ['/usr/bin/timeout', '/bin/timeout', ['logmsg', $warning]]];
        $checks[] = wrapObserve(false, $value) === $fallback;
        $checks[] = wrapObserve($value, $value) === $fallback;
    }
    return [$checks, ftell($stream)];
PHP, ['$warning']));
    }

    public function testNativeBooleansPreserveCandidateOrderCommandBytesAndWarningChannel(): void
    {
        $this->assertSame(array_fill(0, 8, true), $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([true, false] as $logger) foreach ([true, false] as $first) foreach ([true, false] as $second) {
    $events = ['/usr/bin/timeout'];
    if (!$first) $events[] = '/bin/timeout';
    if (!$first && !$second) $events[] = [$logger ? 'logmsg' : 'error_log', $warning];
    $expected = $first || $second ? 'exec '.($first ? '/usr/bin/timeout' : '/bin/timeout')
        .' --kill-after=5s 32s printf fixture-command' : 'printf fixture-command';
    $rows[] = wrapObserve($first, $second, 2, $logger) === [$expected, $events];
}
PHP)));
    }

    public function testUnboundedCommandsSkipProbesAndWarnings(): void
    {
        $this->assertSame(array_fill(0, 12, true), $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([0, -1, PHP_INT_MIN] as $seconds) foreach ([true, false] as $logger) {
    $rows[] = wrapObserve(true, true, $seconds, $logger) === ['printf fixture-command', []];
    $rows[] = wrapObserve(false, false, $seconds, $logger) === ['printf fixture-command', []];
}
PHP)));
    }

    public function testProbeFaultsRetainOriginalThrowableWithoutFurtherProbesOrWarnings(): void
    {
        $this->assertSame(array_fill(0, 4, true), $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['RuntimeException', 'Error'] as $class) foreach (['/usr/bin/timeout', '/bin/timeout'] as $phase) {
    $failure = new $class('fixture probe failure');
    $GLOBALS['faults'] = [$phase => $failure];
    [, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\wrapObserve', [false, true]);
    $rows[] = $caught === $failure && $GLOBALS['events'] === ($phase === '/usr/bin/timeout'
        ? ['/usr/bin/timeout'] : ['/usr/bin/timeout', '/bin/timeout']);
}
PHP)));
    }
}
