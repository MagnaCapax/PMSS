<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/runtime/commandProcess.php';

/** Publication faults must release the acquired child before diagnostic capture. */
class RootStagePublishCleanupSafetyTest extends TestCase
{
    public function testReapingFaultsAttemptOwnedChildCleanupBeforeStderrInspection(): void
    {
        $cases = ['success', 'child-false', 'unlink-false', 'launch-false', 'metadata', 'unlink', 'launch',
            'reap', 'reaped', 'rewind', 'read', 'sanitize', 'capture-close', 'reap+terminate',
            'reap+terminate-false', 'reap+terminate-unavailable', 'reap+reaped', 'reap+rewind',
            'reap+read', 'reap+sanitize', 'reap+capture-close', 'reap+terminate+capture-close',
            'reap+reap-retry', 'reap+reap-retry+capture-close'];
        $script = \PMSS\Testing\ProcessFixture\source('RootStagePublishCleanupFixture').<<<'PHP'
// All process operations are intercepted; only memory streams are acquired.
function function_exists($name) { return $name !== 'proc_terminate' || $GLOBALS['case'] !== 'reap+terminate-unavailable'; }
function tmpfile() { return pipeOpen(0, 'capture'); }
function stream_get_meta_data($handle) { return observeFirst('metadata', ['uri' => '/fixture/stderr']); }
function unlink($path) { return observeFirst('unlink', $GLOBALS['case'] !== 'unlink-false'); }
function proc_open($command, $descriptors, &$pipes) {
    observeFirst('launch');
    $GLOBALS['launch'] = [$command, $descriptors[0], $descriptors[1], $descriptors[2] === $GLOBALS['handles'][0]];
    if ($GLOBALS['case'] === 'launch-false') return false;
    return processOpen($pipes, []);
}
function proc_terminate($process) {
    if ($process !== $GLOBALS['process']) throw new \LogicException('Unowned process');
    return observeFirst('terminate', $GLOBALS['case'] !== 'reap+terminate-false');
}
function proc_close($process) {
    if ($process !== $GLOBALS['process']) throw new \LogicException('Unowned process');
    observeFirst('reap');
    // A second reap failure must still allow the outer diagnostic cleanup.
    if ($GLOBALS['counts']['reap'] === 2 && isset($GLOBALS['faults']['reap-retry'])) throw $GLOBALS['faults']['reap-retry'];
    \fclose($process);
    return observeFirst('reaped', $GLOBALS['case'] === 'child-false' ? 23 : 0);
}
function rewind($handle) { return observeFirst('rewind', true); }
function fread($handle, $length) { $GLOBALS['readLength'] = $length; return observeFirst('read', ' diagnostic '); }
function pmssLogControlCharactersReplace($value) { return observeFirst('sanitize', $value); }
function fclose($handle) { observeFirst('capture-close'); return \fclose($handle); }
PHP;
        $script .= \pmssTestingFunctionExport('pmssProcessTerminateAndClose', 'RootStagePublishCleanupFixture');
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/rootStagePublish.php', 'RootStagePublishCleanupFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as $case) {
    foreach (caseKinds(caseFaultKeys($case, ['success', 'terminate-unavailable'])) as $kind) {
        // Distinct throwable objects expose which combined fault took precedence.
        $GLOBALS['case'] = $case; $GLOBALS['counts'] = [];
        $GLOBALS['launch'] = $GLOBALS['readLength'] = null; $failure = 'stale';
        [$ok, $caught] = operationCapture(__NAMESPACE__.'\\pmssRootStagePublishRun', ['fixture-command', &$failure]);
        $results[] = [$case, $ok, $caught === ($GLOBALS['faults'] === [] ? null : end($GLOBALS['faults'])),
            array_map('is_resource', [$GLOBALS['process'], $GLOBALS['handles'][0] ?? null]), $failure,
            $GLOBALS['events'], $GLOBALS['launch'], $GLOBALS['readLength']];
        // Even a failing implementation must not retain the fixture's memory streams.
        resourcesClose();
    }
}
echo json_encode($results);
PHP;
        $expected = [];
        foreach ($cases as $case) {
            $ordinary = in_array($case, ['success', 'child-false', 'unlink-false', 'launch-false'], true);
            // Persistent cleanup faults are bounded; every later cleanup is still attempted.
            $launched = !in_array($case, ['metadata', 'unlink', 'unlink-false', 'launch'], true);
            $cleanup = strpos($case, 'reap+') === 0 || $case === 'reap';
            $events = ['metadata'];
            if ($case !== 'metadata') $events[] = 'unlink';
            if (!in_array($case, ['metadata', 'unlink', 'unlink-false'], true)) $events[] = 'launch';
            if ($launched && $case !== 'launch-false') {
                $events[] = 'reap';
                if ($cleanup) {
                    if ($case !== 'reap+terminate-unavailable') $events[] = 'terminate';
                    $events[] = 'reap';
                }
                if (strpos($case, 'reap-retry') === false) $events[] = 'reaped';
            }
            $events[] = 'rewind';
            if ($case !== 'rewind' && $case !== 'reap+rewind') {
                $events[] = 'read';
                if ($case !== 'read' && $case !== 'reap+read') $events[] = 'sanitize';
            }
            $events[] = 'capture-close';
            // Preserve legacy stage text and the diagnostic byte budget on every path.
            $stage = in_array($case, ['metadata', 'unlink', 'unlink-false'], true) ? 'publish-stderr' : 'publish-launch';
            $reason = 'stage='.$stage.' rc=not-started';
            if ($case === 'success') $reason = '';
            elseif ($case === 'child-false') $reason = 'stage=publish rc=23';
            elseif (in_array($case, ['rewind', 'read', 'sanitize', 'capture-close'], true)) $reason = '';
            if ($reason !== '' && !array_intersect(explode('+', $case), ['rewind', 'read', 'sanitize', 'capture-close']))
                $reason .= ' stderr=diagnostic';
            $row = [$case, $ordinary ? $case === 'success' : null, true,
                [strpos($case, 'reap-retry') !== false,
                    $case === 'capture-close' || strpos($case, '+capture-close') !== false],
                $reason, $events, $launched ? ['fixture-command', ['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], true] : null,
                in_array($case, ['rewind', 'reap+rewind'], true) ? null : 300,
            ];
            array_push($expected, $row, $row);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
