<?php
/** Verify process-group identity and signal observations without launching or signaling processes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../runtime/commandTimeout.php';

final class RuntimeCommandGroupObservationSafetyTest extends TestCase
{
    /** Export the real gates beside intercepted OS calls and memory-stream process handles. */
    private function fixtureScript(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('CommandGroupObservationFixture', ['observe', 'processOpen', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function get_resource_type($handle) {
    return $handle === ($GLOBALS['process'] ?? null) ? 'process' : \get_resource_type($handle);
}
function function_exists($name) { return !in_array($name, $GLOBALS['missing'], true); }
function proc_get_status($process) { return observe('status', $GLOBALS['status']); }
function posix_getpgid($pid) { return observe(['pgid', $pid], $GLOBALS['pgid'], 'pgid'); }
function posix_kill($pid, $signal) { return observe(['group', $pid, $signal], $GLOBALS['kill'], 'group'); }
function proc_terminate($process, $signal) { return observe(['child', $signal], true, 'child'); }
function microtime($asFloat) { throw new \RuntimeException('Invalid handle reached timeout clock'); }
$missing = [];
PHP;
        return $script.\pmssTestingFunctionExports(
            ['pmssCommandProcessGroupLeaderPid', 'pmssCommandSignalChildOrGroup', 'pmssCommandTimeoutTerminate'],
            'CommandGroupObservationFixture');
    }

    public function testMalformedStatusCannotAuthorizeAGroupLookup(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$process = processOpen($pipes, []);
$stream = \pmssTestingMemoryStreamCreate();
$closed = \pmssTestingClosedMemoryStreamCreate();
$cases = [null, false, true, 41001, '41001', [], new \stdClass(), $stream,
    ['other' => 41001]];
foreach ([null, false, true, 0, 1, -1, '41001', '41001junk', 41001.0, INF, NAN,
    [], new \stdClass(), $stream, $closed] as $pid) $cases[] = ['pid' => $pid];
$checks = [];
foreach ($cases as $status) {
    $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandProcessGroupLeaderPid', [$process]) === [0, ['status']];
}
$checks[] = \ftell($stream) === 0;
\fclose($stream); \fclose($process);
echo json_encode($checks);
PHP;
        $this->assertSame(array_fill(0, 25, true), $this->pmssRunInlinePhpJson($script));
    }

    public function testInvalidHandlesAndUnavailableFunctionsSkipProcessObservation(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate();
$closed = \pmssTestingClosedMemoryStreamCreate();
$checks = [];
foreach ([null, false, true, 41001, '41001', [], new \stdClass(), $stream, $closed] as $handle) {
    $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandProcessGroupLeaderPid', [$handle]) === [0, []];
}
$process = processOpen($pipes, []);
foreach ([['posix_kill'], ['posix_getpgid'], ['posix_kill', 'posix_getpgid']] as $missing) {
    $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandProcessGroupLeaderPid', [$process]) === [0, []];
}
$checks[] = \is_resource($stream) && \ftell($stream) === 0;
\fclose($stream); \fclose($process);
echo json_encode($checks);
PHP;
        $this->assertSame(array_fill(0, 13, true), $this->pmssRunInlinePhpJson($script));
    }

    /** Invalid handles must not authorize group signals, child signals, polling or ownership transfer. */
    public function testSignalEntrypointsRejectNonProcessHandlesBeforeAnyOsOperation(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate();
$closed = \pmssTestingClosedMemoryStreamCreate();
$checks = [];
foreach ([null, false, true, 0, 41001, '41001', [], new \stdClass(),
    $stream, \stream_context_create(), $closed] as $handle) {
    foreach ([0, 1, 41001] as $pid) foreach ([15, 9] as $signal) {
        $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandSignalChildOrGroup', [$handle, $pid, $signal]) === [null, []];
    }
    $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandTimeoutTerminate', [$handle, 0]) === ['SIGTERM', []];
}
$checks[] = \is_resource($stream) && \ftell($stream) === 0;
\fclose($stream);
echo json_encode($checks);
PHP;
        $this->assertSame(array_fill(0, 78, true), $this->pmssRunInlinePhpJson($script));
    }

    public function testOnlyMatchingNativeGroupIdentityAuthorizesBothSignals(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$process = processOpen($pipes, []);
$kill = true;
$checks = [];
foreach ([2, 41001] as $childPid) {
    $status = ['pid' => $childPid];
    foreach ([$childPid, $childPid + 1, 0, 1, -1, false, null, true, (string) $childPid, (float) $childPid, [], new \stdClass()] as $pgid) {
        foreach ([15, 9] as $signal) {
            $events = [];
            $pid = pmssCommandProcessGroupLeaderPid($process);
            pmssCommandSignalChildOrGroup($process, $pid, $signal);
            $expected = ['status', ['pgid', $childPid], $pgid === $childPid
                ? ['group', -$childPid, $signal] : ['child', $signal]];
            $checks[] = [$pid, $events] === [$pgid === $childPid ? $childPid : 0, $expected];
        }
    }
}
\fclose($process);
echo json_encode($checks);
PHP;
        $this->assertSame(array_fill(0, 48, true), $this->pmssRunInlinePhpJson($script));
    }

    public function testOnlyNativeSignalSuccessSkipsDirectChildFallback(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$process = processOpen($pipes, []);
$checks = [];
foreach ([true, false, null, 0, 1, '1', 'true', [], new \stdClass(), $process] as $kill) {
    foreach ([15, 9] as $signal) {
        [, $events] = operationObserve(__NAMESPACE__.'\\pmssCommandSignalChildOrGroup', [$process, 41001, $signal]);
        $expected = [['group', -41001, $signal]];
        if ($kill !== true) $expected[] = ['child', $signal];
        $checks[] = $events === $expected;
    }
}
$kill = true;
foreach ([PHP_INT_MIN, -1, 0, 1] as $pid) foreach ([15, 9] as $signal) {
    [, $events] = operationObserve(__NAMESPACE__.'\\pmssCommandSignalChildOrGroup', [$process, $pid, $signal]);
    $checks[] = $events === [['child', $signal]];
}
\fclose($process);
echo json_encode($checks);
PHP;
        $this->assertSame(array_fill(0, 28, true), $this->pmssRunInlinePhpJson($script));
    }
}
