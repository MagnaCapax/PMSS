<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/update/services/systemd/recovery.php';

/** Fault injection for scripts/lib/update/services/systemd/recovery.php; no host actions. */
class RequiredServicesLockCleanupSafetyTest extends TestCase
{
    public function testEnvironmentFaultsCannotSkipOwnedLockRelease(): void
    {
        $cases = ['success' => [], 'no-runtime' => [], 'busy' => [], 'unavailable' => [],
            'acquire' => ['acquire'], 'read' => ['read'], 'export' => ['export'],
            'manager' => ['manager'], 'state' => ['state'], 'step' => ['step'],
            'restore' => ['restore'], 'release' => ['release'], 'read-release' => ['read', 'release'],
            'export-restore' => ['export', 'restore'], 'step-restore' => ['step', 'restore'],
            'restore-release' => ['restore', 'release'], 'step-restore-release' => ['step', 'restore', 'release'],
            'shutdown' => [], 'restore-false' => []];
        $script = \PMSS\Testing\ProcessFixture\source('RequiredServicesCleanupFixture', ['caseKinds', 'observe', 'operationCaptureAndClose', 'pipeOpen', 'releaseThenObserve']).<<<'PHP'
function pmssSystemdRuntimeAvailable() { return observe('runtime', $GLOBALS['case'] !== 'no-runtime'); }
function pmssLockFileAcquire($path, $nonBlocking, $mode, $parents, $closeOnBusy, &$busy) {
    $GLOBALS['arguments'] = [$path, $nonBlocking, $mode, $parents, $closeOnBusy];
    observe('acquire');
    $busy = $GLOBALS['case'] === 'busy';
    if ($busy || $GLOBALS['case'] === 'unavailable') return false;
    return $GLOBALS['handle'] = pipeOpen(0, 'lock');
}
function logMessage($message) { $GLOBALS['logs'][] = $message; }
function getenv($key) { return observe('read', $GLOBALS['prior']); }
function putenv($assignment) {
    $GLOBALS['restores'][] = [$assignment, is_resource($GLOBALS['handle'])];
    return observe('restore', $GLOBALS['case'] !== 'restore-false');
}
function pmssLockHandleExportChildCloseFds($handle) { observe('export'); }
function shell_exec($command) {
    return observe('manager', $GLOBALS['case'] === 'shutdown' ? 'stopping' : 'running');
}
function pmssSystemdUnitState($action, $unit) { return observe('state', $action === 'is-enabled' ? 'enabled' : 'inactive'); }
function pmssNginxServiceCommand($action, $verify) { return 'fixture-nginx-start'; }
function runStep($description, $command) { return observe('step', 0); }
function pmssLockHandleRelease($handle) {
    $GLOBALS['releasedOwned'] = $handle === $GLOBALS['handle'] && is_resource($handle);
    releaseThenObserve('release', $handle);
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/services/systemd/recovery.php', 'RequiredServicesCleanupFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case => $stages) {
    foreach ([false, '', '7,9'] as $prior) {
        foreach (caseKinds($stages, true, ' fault') as $kind) {
            $GLOBALS['case'] = $case; $GLOBALS['prior'] = $prior;
            $GLOBALS['restores'] = $GLOBALS['logs'] = $GLOBALS['arguments'] = [];
            $GLOBALS['handle'] = null; $GLOBALS['releasedOwned'] = false;
            [$result, $caught, $live] = operationCaptureAndClose(__NAMESPACE__.'\\pmssRecoverRequiredSystemdServices', ['/fixture/update.lock']);
            if ($caught !== null) $result = 'not-returned';
            $failure = null;
            foreach ($GLOBALS['faults'] as $stage => $error) if ($caught === $error) $failure = $stage;
            // Record ownership before fixture cleanup can conceal a leaked handle.
            $rows[] = [$result, $failure, $caught !== null,
                $live, $GLOBALS['releasedOwned'], $GLOBALS['events'], $GLOBALS['restores'], $GLOBALS['logs'], $GLOBALS['arguments']];
        }
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as $case => $stages) {
            $acquired = !in_array($case, ['no-runtime', 'busy', 'unavailable', 'acquire'], true);
            $restored = $acquired && !in_array('read', $stages, true);
            $events = $case === 'no-runtime' ? ['runtime'] : ['runtime', 'acquire'];
            if ($acquired) {
                $body = ['read', 'export'];
                if ($case === 'shutdown') $body[] = 'manager';
                else for ($index = 0; $index < 4; $index++) $body = array_merge($body, ['manager', 'state', 'state', 'step']);
                $stop = array_search($stages[0] ?? null, $body, true);
                $events = array_merge($events, $stop === false ? $body : array_slice($body, 0, $stop + 1),
                    $restored ? ['restore', 'release'] : ['release']);
            }
            $logs = $case === 'busy' ? ['[SKIP] Required service recovery: update lock busy']
                : ($case === 'unavailable' ? ['[WARN] Required service recovery: update lock unavailable'] : []);
            // Restoration must run with the lock held, preserving absent versus empty values.
            foreach ([false, '', '7,9'] as $prior) {
                $row = [$stages === [] ? null : 'not-returned', $stages === [] ? null : end($stages), $stages !== [],
                    false, $acquired, $events,
                    $restored ? [[PMSS_UPDATE_LOCK_FDS_ENV.($prior === false ? '' : '='.$prior), true]] : [],
                    $logs, $case === 'no-runtime' ? [] : ['/fixture/update.lock', true, 'c', true, true]];
                array_push($expected, $row, $row);
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
