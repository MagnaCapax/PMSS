<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/runtime/commandProcess.php';

/** Heartbeat ownership faults use memory streams without spawning or signalling a child. */
final class StdoutHeartbeatCleanupSafetyTest extends TestCase
{
    public function testStartupAndStopFaultsStillReleaseTheChild(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('HeartbeatCleanupFixture', ['caseKinds', 'observe', 'operationCapture', 'processOpen', 'releaseThenObserve', 'resourcesClose']).<<<'PHP'
function getmypid() { return 1234; }
function proc_open($command, $descriptor, &$pipes) {
    observe('open');
    return processOpen($pipes, []);
}
function get_resource_type($handle) { return 'process'; }
function register_shutdown_function($callback) { observe('register'); }
function proc_get_status($process) { return observe('status', ['pid' => 42, 'running' => true]); }
function proc_terminate($process) {
    $GLOBALS['cleared'][] = !isset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']);
    return observe('terminate', true);
}
function proc_close($process) {
    $GLOBALS['cleared'][] = !isset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']);
    return releaseThenObserve('close', $process, 0);
}
PHP;
        $script .= \pmssTestingFunctionExport('pmssProcessTerminateAndClose', 'HeartbeatCleanupFixture');
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/stdoutHeartbeat.php', 'HeartbeatCleanupFixture');
        $script .= <<<'PHP'
$rows = [];
foreach (json_decode(getenv('PMSS_TEST_HEARTBEAT_CLEANUP'), true) as [$phase, $cleanupPhase, $cleanupType])
foreach (caseKinds($phase === '' ? [] : [$phase], $phase !== '', ' failure') as $type) {
    $GLOBALS['cleared'] = [];
    unset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']);
    if ($cleanupPhase !== '') $GLOBALS['faults'][$cleanupPhase] = new $cleanupType($cleanupPhase.' failure');
    $pid = $again = $published = null;
    [, $caught, $live] = operationCapture(static function () use (&$pid, &$again, &$published) {
        $pid = pmssStdoutHeartbeatStart();
        $published = isset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']);
        $again = pmssStdoutHeartbeatStart();
        pmssStdoutHeartbeatStop();
    });
    // Cleanup must clear the global even when its last stage throws.
    $remaining = isset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']);
    $events = $GLOBALS['events'];
    [, $repeatError] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssStdoutHeartbeatStop');
    $expected = $GLOBALS['faults'][$cleanupPhase] ?? $GLOBALS['faults'][$phase] ?? null;
    $rows[] = [$pid, $again, $published, $remaining, $live, $events, $GLOBALS['cleared'],
        $caught === $expected, $caught === null ? null : $caught->getMessage(),
        !$repeatError && $events === $GLOBALS['events']];
    // Release a regressed implementation's fake resource after recording the leak.
    resourcesClose();
    unset($GLOBALS['PMSS_STDOUT_HEARTBEAT_PROCESS']);
}
echo json_encode($rows);
PHP;
        $cases = [['', '', '']];
        foreach (['register', 'status', 'terminate', 'close'] as $phase) $cases[] = [$phase, '', ''];
        foreach (['RuntimeException', 'Error'] as $cleanupType) {
            foreach (['register', 'status'] as $phase) {
                foreach (['terminate', 'close'] as $cleanupPhase) {
                    $cases[] = [$phase, $cleanupPhase, $cleanupType];
                }
            }
            $cases[] = ['terminate', 'close', $cleanupType];
        }
        $expected = [];
        foreach ($cases as [$phase, $cleanupPhase]) {
            $started = $phase !== 'register' && $phase !== 'status';
            $events = ['open', 'register'];
            if ($phase !== 'register') $events[] = 'status';
            $events[] = 'terminate';
            $events[] = 'close';
            $failure = $cleanupPhase !== '' ? $cleanupPhase : $phase;
            array_push($expected, ...array_fill(0, $phase === '' ? 1 : 2,
                [$started ? 42 : null, null, $started ? true : null, false, false,
                    $events, [true, true], true, $failure === '' ? null : $failure.' failure', true]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_HEARTBEAT_CLEANUP' => json_encode($cases)]));
    }
}
