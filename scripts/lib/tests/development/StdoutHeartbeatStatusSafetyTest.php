<?php
/** Verify native running evidence in scripts/lib/runtime/stdoutHeartbeat.php without real children. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';
require_once dirname(__DIR__, 2).'/runtime/commandProcess.php';

final class StdoutHeartbeatStatusSafetyTest extends TestCase
{
    /** Malformed acquisition cannot publish a child or transfer ownership of a foreign resource. */
    public function testNonProcessAcquisitionSkipsRegistrationPollingAndCleanup(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('HeartbeatAcquisitionFixture', ['warningsThrow'])
            .'require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function getmypid() { return 1234; }
function proc_open($command, $descriptor, &$pipes) {
    $GLOBALS['events'][] = 'open';
    return $GLOBALS['acquired'];
}
function register_shutdown_function($callback) { throw new \RuntimeException('Unexpected registration'); }
function proc_get_status($process) { throw new \RuntimeException('Unexpected polling'); }
function proc_terminate($process) { throw new \RuntimeException('Unexpected termination'); }
function proc_close($process) { throw new \RuntimeException('Unexpected reaping'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/stdoutHeartbeat.php', 'HeartbeatAcquisitionFixture');
        $script .= <<<'PHP'
warningsThrow();
$observed = \pmssTestingTextContainerCapture('process', static function ($containers, $stream) {
    $context = \stream_context_create();
    $values = array_merge([null, false, true, 0, 1, -1, 42.0, '', 'process', [true], $context],
        array_values($containers));
    $failures = [];
    foreach ($values as $index => $value) {
        $GLOBALS['acquired'] = $value;
        $GLOBALS['events'] = [];
        $pid = pmssStdoutHeartbeatStart();
        $published = isset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']);
        // A later stop must stay a no-op, leaving both kinds of caller-owned resource untouched.
        pmssStdoutHeartbeatStop();
        if ($pid !== null || $published || $GLOBALS['events'] !== ['open']
            || !\is_resource($context) || !\is_resource($stream) || \ftell($stream) !== 0) {
            $failures[] = $index;
        }
    }
    return [count($values), $failures];
});
echo json_encode($observed);
PHP;
        // Shared capture also checks closed handles, conversion hooks and retained stream ownership.
        $this->assertSame([[20, []], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testOnlyBooleanTrueRetainsTheChildAndOtherValuesReapIt(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('HeartbeatRunningFixture',
            ['caseStart', 'observe', 'processOpen', 'releaseThenObserve', 'resourcesLive', 'resourcesClose', 'warningsThrow']);
        $script .= 'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function getmypid() { return 1234; }
function proc_open($command, $descriptor, &$pipes) {
    observe(['open', $command, $descriptor], null, 'open');
    return processOpen($pipes, []);
}
function get_resource_type($handle) { return 'process'; }
function register_shutdown_function($callback) { observe(['register', $callback], null, 'register'); }
function proc_get_status($process) { return observe('status', $GLOBALS['status']); }
function proc_terminate($process) { return observe('terminate', true); }
function proc_close($process) { return releaseThenObserve('close', $process, 0); }
PHP;
        $script .= \pmssTestingFunctionExport('pmssProcessTerminateAndClose', 'HeartbeatRunningFixture');
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/stdoutHeartbeat.php', 'HeartbeatRunningFixture');
        $script .= <<<'PHP'
warningsThrow();
$object = \pmssTestingStringableValue('1', new \RuntimeException('Unexpected conversion'));
$stream = \pmssTestingMemoryStreamCreate('fixture bytes');
// Every non-boolean value is unobservable, including truthy strings, containers and resources.
$values = [null, false, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1', 'true', 'false',
    [], [true], $object, $stream, true];
$rows = [];
try {
    foreach ($values as $running) {
        caseStart([], null);
        $GLOBALS['status'] = ['pid' => 42, 'running' => $running];
        $pid = pmssStdoutHeartbeatStart();
        $published = isset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']);
        $live = resourcesLive();
        // Successful startup remains single-instance; rejected startup already completed cleanup.
        $again = $running === true ? pmssStdoutHeartbeatStart() : null;
        pmssStdoutHeartbeatStop();
        pmssStdoutHeartbeatStop();
        $rows[] = [$pid, $published, $live, $again,
            isset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']), resourcesLive(), $GLOBALS['events']];
        resourcesClose();
    }
    echo json_encode([$rows, $object->calls, is_resource($stream), ftell($stream)]);
} finally {
    resourcesClose();
    unset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']);
    fclose($stream);
    restore_error_handler();
}
PHP;
        // Pin launch bytes, inherited stdout, registration and one termination/reap per owned child.
        $events = [
            ['open', 'exec /bin/sh -c '.escapeshellarg('while kill -0 1234 2>/dev/null; do printf "\\n"; sleep 5 1>/dev/null; done'), [
                0 => ['file', '/dev/null', 'r'], 2 => ['file', '/dev/null', 'w'],
            ]],
            ['register', 'pmssStdoutHeartbeatStop'], 'status', 'terminate', 'close',
        ];
        $rows = array_fill(0, 18, [null, false, false, null, false, false, $events]);
        $rows[] = [42, true, true, null, false, false, $events];
        $this->assertSame([$rows, 0, true, 0], $this->pmssRunInlinePhpJson($script));
    }
}
