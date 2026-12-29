<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/streamFixture.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/processFailureFixture.php';

/** Isolate metadata inspection and mutation; no account files or permissions change. */
class UserPermissionsStreamSafetyTest extends InputObservationTestCase
{
    public function testOpenedMetadataRepairsCloseStreamsAcrossEveryInspectionBoundary(): void
    {
        $script = $this->pmssObservationLibraryFixture('PermissionsStreamFixture', 'scripts/lib/user/permissionsApply.php', <<<'PHP'
// Only php://temp is opened; all filesystem observations and mutations are stubs.
function pmssUserFileOpenVerified($path, $mode) {
    $GLOBALS['events'][] = ['open', $path, $mode];
    return $GLOBALS['handles'][] = $GLOBALS['case'] === 'missing' ? null : \fopen('php://temp', 'w+');
}
function inspect($phase, $result) { return \PMSS\Testing\ProcessFixture\observe([$phase], $result, $phase); }
function pmssStreamHandleIsOpen($handle) { return is_resource($handle); }
function fstat($handle) { return inspect('stat', ['uid' => $GLOBALS['case'] === 'owner' ? 8 : 7]); }
function realpath($path) { return inspect('realpath', '/home/fixtur01'); }
function pmssUserFileHandleProcPath($handle) { return inspect('descriptor', '/proc/self/fd/123'); }
function pmssUserFileStatIsSingleRegular($stat) { return $GLOBALS['case'] !== 'invalid'; }
function readlink($path) {
    return inspect('readlink', $GLOBALS['case'] === 'outside' ? '/outside/state' : '/home/fixtur01/state');
}
function chmod($path, $mode) { return inspect('chmod', $GLOBALS['case'] !== 'failed'); }
function chgrp($path, $group) { return inspect('chgrp', $GLOBALS['case'] !== 'failed'); }
function pmssUserLog($user, $message) { $GLOBALS['events'][] = ['log']; }
function pmssUserPermissionsFailed($command) { $GLOBALS['events'][] = ['failed']; }
PHP
            .\pmssTestingMemoryStreamCloseSource()
            , ['caseFailures']);
        $observe = FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($inputs as $repair => $cases) {
    $operation = __NAMESPACE__.'\\'.($repair === 'mode' ? 'pmssUserPermissionsOpenedModeSet' : 'pmssUserPermissionsOpenedGroupSet');
    $arguments = ['fixtur01', '/home/fixtur01', '/fixture/state', $repair === 'mode' ? 0640 : 'fixture-group', 7];
PHP
            .\pmssTestingProcessFailuresSource('$cases', <<<'PHP'
            [$result, $caught, $live] = \pmssTestingStreamOperationCapture($operation, $GLOBALS['handles'], $arguments);
            $rows[] = [$phase === null ? $result : $caught === $failure, !$live, $GLOBALS['events']];
PHP
            )."\n}");
        $inputs = $expected = [];
        foreach (['mode', 'group'] as $repair) {
            $action = $repair === 'mode' ? 'chmod' : 'chgrp';
            $open = [['open', '/fixture/state', 'rbn']];
            $checks = [['stat'], ['realpath'], ['descriptor'], ['readlink'], [$action]];
            // Both throwable families share the same parent-owned phase order as the expected traces.
            foreach (array_column($checks, 0) as $position => $phase) {
                $inputs[$repair][$phase] = $phase;
                $trace = array_merge($open, array_slice($checks, 0, $position + 1), [['close']]);
                array_push($expected, ...array_fill(0, 2, [true, true, $trace]));
            }
            foreach (['missing', 'invalid', 'owner', 'outside', 'failed', 'success'] as $case) {
                $inputs[$repair][$case] = null;
                $trace = $open;
                if ($case !== 'missing') {
                    $trace = array_merge($trace, array_slice($checks, 0,
                        in_array($case, ['invalid', 'owner'], true) ? 3 : ($case === 'outside' ? 4 : 5)));
                }
                if (in_array($case, ['missing', 'invalid', 'owner', 'outside'], true)) $trace[] = ['log'];
                if ($case === 'failed') $trace[] = ['failed'];
                if ($case !== 'missing') $trace[] = ['close'];
                $expected[] = [$case === 'success', true, $trace];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script.'$inputs = '.var_export($inputs, true).';'.$observe));
    }
}
