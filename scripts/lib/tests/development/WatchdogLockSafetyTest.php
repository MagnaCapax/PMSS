<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

/** Verify scripts/lib/user/watchdogProcess.php lock ownership using memory streams only. */
class WatchdogLockSafetyTest extends TestCase
{
    public function testLockOwnershipTransfersOnlyAfterDescriptorExport(): void
    {
        $cases = ['success' => ['acquire', 'export'], 'busy' => ['acquire'],
            'acquire' => ['acquire'], 'export' => ['acquire', 'export', 'close']];
        $script = \PMSS\Testing\ProcessFixture\source('WatchdogLockFixture', ['caseKinds', 'observe']).<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingStreamLeaksClose;
function pmssLockFileAcquire($path, $nonBlocking) {
    $GLOBALS['arguments'] = [$path, $nonBlocking];
    observe('acquire');
    if ($GLOBALS['case'] === 'busy') return false;
    return $GLOBALS['handle'] = pmssTestingMemoryStreamCreate();
}
function pmssLockHandleExportChildCloseFds($handle) {
    // Export records handle identity before the selected boundary can fail.
    $GLOBALS['events'][] = 'export';
    $GLOBALS['exports'][] = is_resource($handle) && $handle === $GLOBALS['handle'];
    \PMSS\Testing\ProcessFixture\fault('export');
}
function fclose($handle) { return \pmssTestingMemoryStreamClose($handle, $GLOBALS['events'], null, true, 'close'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/watchdogProcess.php', 'WatchdogLockFixture');
        $script .= '$cases = '.var_export(array_keys($cases), true).';'.<<<'PHP'
$results = [];
foreach ($cases as $case)
foreach (caseKinds([$case], in_array($case, ['acquire', 'export'], true)) as $type) {
    $GLOBALS['case'] = $case;
    $GLOBALS['arguments'] = []; $GLOBALS['exports'] = [];
    $GLOBALS['handle'] = null;
    [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssUserWatchdogLockAcquire', ['/fixture/watchdog.lock']);
    // Check ownership before fixture cleanup can hide a leak or premature close.
    $live = is_resource($GLOBALS['handle']);
    $results[] = [$result === false, is_resource($result) && $result === $GLOBALS['handle'],
        $live, $caught === $GLOBALS['faults'][$case], $GLOBALS['events'], $GLOBALS['arguments'], $GLOBALS['exports']];
    pmssTestingStreamLeaksClose([$GLOBALS['handle']]);
}
echo json_encode($results);
PHP;
        $expected = [];
        foreach ($cases as $case => $events) {
            $success = $case === 'success';
            array_push($expected, ...array_fill(0, in_array($case, ['acquire', 'export'], true) ? 2 : 1,
                [$case === 'busy', $success, $success, true, $events, ['/fixture/watchdog.lock', true],
                    in_array('export', $events, true) ? [true] : []]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
