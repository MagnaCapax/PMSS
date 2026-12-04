<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/update/users/webRoot.php';

/** Owned-child cleanup for scripts/lib/update/users/webRoot.php; testing machines only. */
class WebRootMigrationCommandCleanupSafetyTest extends TestCase
{
    public function testFallbackReapsOwnedChildrenAfterFaultsAndRetainsItsGuards(): void
    {
        $ordinary = ['success', 'child-false', 'launch-false', 'account-success', 'root-refused',
            'input-refused', 'owner-refused', 'home-refused', 'segments-refused', 'containment-refused'];
        $cases = array_merge($ordinary, ['account', 'launch', 'reap', 'reaped', 'reap+terminate',
            'reap+terminate-false', 'reap+terminate-unavailable', 'reap+reaped', 'reap+reap-retry',
            'reap+terminate+reap-retry']);
        $script = \PMSS\Testing\ProcessFixture\source('WebRootMigrationCommandCleanupFixture').<<<'PHP'
// These probes never consult real accounts, homes or processes.
function function_exists($name) { return $name !== 'proc_terminate' || $GLOBALS['case'] !== 'reap+terminate-unavailable'; }
function posix_geteuid() { return $GLOBALS['case'] === 'root-refused' ? 0 : 2001; }
function posix_getpwnam($user) { return ['uid' => posix_geteuid()]; }
function pmssUserWebRootMigrationRootParentsSafe($home, $paths) { return false; }
function pmssAccountPathRun($user, $home, $paths, $command, $input) { return observeFirst('account', $GLOBALS['case'] === 'account-success'); }
function fileowner($home) { return $GLOBALS['case'] === 'owner-refused' ? 2002 : 2001; }
function pmssPathTargetIsSafe($home, $directory) { return $GLOBALS['case'] !== 'home-refused'; }
function pmssPathSegmentsAreSafe($path, $missing, $symlinks) { return $GLOBALS['case'] !== 'segments-refused'; }
function pmssPathWithinResolvedRoot($path, $home) { return $GLOBALS['case'] !== 'containment-refused'; }
function proc_open($command, $descriptors, &$pipes) {
    observeFirst('launch');
    $GLOBALS['launch'] = [$command, $descriptors];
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
    if ($GLOBALS['counts']['reap'] === 2 && isset($GLOBALS['faults']['reap-retry'])) throw $GLOBALS['faults']['reap-retry'];
    \fclose($process);
    return observeFirst('reaped', $GLOBALS['case'] === 'child-false' ? 23 : 0);
}
PHP;
        $script .= \pmssTestingFunctionExports(['pmssProcessTerminateAndClose', 'pmssUserWebRootMigrationRun'], 'WebRootMigrationCommandCleanupFixture');
        $script .= '$ordinary = '.var_export($ordinary, true).';$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as $case) {
    foreach (caseKinds(caseFaultKeys($case, array_merge($ordinary, ['terminate-unavailable']))) as $kind) {
        // Distinct faults prove both cleanup ordering and throwable precedence.
        $GLOBALS['case'] = $case; $GLOBALS['counts'] = []; $GLOBALS['launch'] = null;
        [$ok, $caught, $live] = operationCaptureAndClose(__NAMESPACE__.'\\pmssUserWebRootMigrationRun',
            ['fixtur01', '/fixture/home', ['/fixture/home/data'], 'fixture-command', $case === 'input-refused' ? 'fixture-input' : null]);
        $results[] = [$case, $ok, $caught === ($GLOBALS['faults'] === [] ? null : end($GLOBALS['faults'])),
            $live, $GLOBALS['events'], $GLOBALS['launch']];
    }
}
echo json_encode($results);
PHP;
        $expected = [];
        foreach ($cases as $case) {
            $fault = in_array($case, ['account', 'launch', 'reap', 'reaped'], true) || strpos($case, 'reap+') === 0;
            $events = $case === 'root-refused' ? [] : ['account'];
            $launched = in_array($case, ['success', 'child-false', 'launch-false', 'launch', 'reap', 'reaped'], true)
                || strpos($case, 'reap+') === 0;
            if ($launched) $events[] = 'launch';
            if ($launched && !in_array($case, ['launch', 'launch-false'], true)) {
                $events[] = 'reap';
                if ($case === 'reap' || strpos($case, 'reap+') === 0) {
                    if ($case !== 'reap+terminate-unavailable') $events[] = 'terminate';
                    $events[] = 'reap';
                }
                if (strpos($case, 'reap-retry') === false) $events[] = 'reaped';
            }
            $row = [$case, $fault ? null : in_array($case, ['success', 'account-success'], true),
                true, strpos($case, 'reap-retry') !== false, $events,
                $launched && $case !== 'launch' ? ["sh -c 'fixture-command'", [
                    0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'],
                ]] : null,
            ];
            array_push($expected, $row, $row);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
