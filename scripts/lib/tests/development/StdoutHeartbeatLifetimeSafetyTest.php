<?php
/** Verify process-handle lifetimes in scripts/lib/runtime/stdoutHeartbeat.php without real children. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../runtime/commandProcess.php';

final class StdoutHeartbeatLifetimeSafetyTest extends TestCase
{
    /** Retired children cannot be polled, retained or cleaned up twice. */
    public function testRetirementStopsBeforePollingOrOwnershipTransfer(): void
    {
        $script = <<<'PHP'
$rows = [];
foreach (['register', 'status'] as $phase) foreach ([true, false] as $running) {
    $rows[] = check($phase, true, $running);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([['open', 'register'], ['open', 'register', 'status']] as $events) {
            foreach ([true, false] as $running) {
                $expected[] = [null, true, false, false, $events, $events, true];
            }
        }
        $this->assertSame($expected, $this->observe($script));
    }

    /** Preserve original faults and clean up only a surviving child. */
    public function testObservationFaultsKeepIdentityAndClearPublishedState(): void
    {
        $script = <<<'PHP'
$rows = [];
foreach (['register', 'status'] as $phase) foreach ([true, false] as $retire) {
    foreach ([\RuntimeException::class, \Error::class] as $kind) {
        $rows[] = check($phase, $retire, true, new $kind('observation failure'));
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([['open', 'register'], ['open', 'register', 'status']] as $events) {
            foreach ([true, false] as $retire) {
                $completed = $retire ? $events : array_merge($events, ['terminate', 'close']);
                foreach ([0, 1] as $kind) {
                    $expected[] = [null, true, false, false, $completed, $completed, true];
                }
            }
        }
        $this->assertSame($expected, $this->observe($script));
    }

    /** Native running and stopped observations retain their existing ownership policies. */
    public function testLiveChildrenRetainStartupAndRepeatedStopContracts(): void
    {
        $events = ['open', 'register', 'status'];
        $completed = array_merge($events, ['terminate', 'close']);
        $this->assertSame([
            [42, true, true, true, $events, $completed, true],
            [null, true, false, false, $completed, $completed, true],
        ], $this->observe('echo json_encode([check("none", false, true), check("none", false, false)]);'));
    }

    /** Memory streams stand in for children; native stream probes expose stale-handle use. */
    private function observe(string $script): array
    {
        $fixture = \PMSS\Testing\ProcessFixture\source('HeartbeatLifetimeFixture',
            ['observe', 'processOpen', 'warningsThrow']).<<<'PHP'
function getmypid() { return 1234; }
function proc_open($command, $descriptor, &$pipes) {
    observe('open');
    return processOpen($pipes, []);
}
function get_resource_type($handle) { return 'process'; }
function probe($phase, $result = null) {
    \stream_get_meta_data($GLOBALS['process']);
    if ($GLOBALS['retire'] && $GLOBALS['phase'] === $phase) \fclose($GLOBALS['process']);
    return observe($phase, $result);
}
function register_shutdown_function($callback) { probe('register'); }
function proc_get_status($process) { return probe('status', ['pid' => 42, 'running' => $GLOBALS['running']]); }
function proc_terminate($process) { return probe('terminate', true); }
function proc_close($process) {
    observe('close');
    return \fclose($process);
}
function check($phase, $retire, $running, $failure = null) {
    $GLOBALS['events'] = [];
    $GLOBALS['faults'] = [$phase => $failure];
    $GLOBALS['phase'] = $phase; $GLOBALS['retire'] = $retire; $GLOBALS['running'] = $running;
    try {
        [$pid, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssStdoutHeartbeatStart');
        $live = is_resource($GLOBALS['process']);
        $published = isset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']);
        $before = $GLOBALS['events'];
        pmssStdoutHeartbeatStop();
        $after = $GLOBALS['events'];
        pmssStdoutHeartbeatStop();
        return [$pid, $caught === $failure, $live, $published, $before, $after,
            !is_resource($GLOBALS['process']) && !isset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS'])
                && $after === $GLOBALS['events']];
    } finally {
        // Record leaks before releasing any resource left by a regressed implementation.
        if (is_resource($GLOBALS['process'])) \fclose($GLOBALS['process']);
        unset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']);
    }
}
warningsThrow();
PHP;
        return $this->pmssRunInlinePhpJson($fixture
            .\pmssTestingFunctionExport('pmssProcessTerminateAndClose', 'HeartbeatLifetimeFixture')
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/stdoutHeartbeat.php', 'HeartbeatLifetimeFixture')
            .$script);
    }
}
