<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

/** Hermetic service observations and starts; only private fixture locks are real. */
class RequiredSystemServicesRecoveryTest extends LibraryFixtureTestCase
{
    public function testGuardRecoversRequiredServicesOnlyAfterTheStopDisableAndMaskSteps(): void
    {
        $run = $this->guardRun(true);

        // Unwanted units that exist are stopped, disabled and masked; one that is masked and idle, and one that is absent, are left alone.
        $this->assertSame(['stop:active-unwanted.service', 'stop:idle-unmasked.service', 'stop:masked-but-running.service', 'recover'],
            array_values(array_filter($run, static function ($call) { return $call === 'recover' || strpos($call, 'stop:') === 0; })));
        // Recovery is the last thing the guard does, so no start can be undone by a later disable step.
        $this->assertSame('recover', end($run));
    }

    public function testGuardDoesNothingToUnitsWithoutASystemdRuntime(): void
    {
        $this->assertSame(['isolation', 'lock'], $this->guardRun(false));
    }

    /** @return array<int,string> the calls the cron guard's own source made, in order, with its collaborators recorded instead of run */
    private function guardRun(bool $runtime): array
    {
        $source = EntrypointFixtureTestCase::pmssEntrypointSource($this->pmssReadRepoFile('scripts/cron/systemdServicesGuard.php'));
        $script = <<<'PHP'
$GLOBALS['calls'] = [];
register_shutdown_function(static function () { echo json_encode($GLOBALS['calls']); });
function pmssTestModeEnabled() { return true; }
function pmssIsolationStateRecheck() { $GLOBALS['calls'][] = 'isolation'; }
function pmssCronLockAcquire($name) { $GLOBALS['calls'][] = 'lock'; return true; }
function pmssSeedboxSystemServiceSpecs() {
    return ['active-unwanted.service' => 'one', 'masked-idle.service' => 'two', 'absent.service' => 'three',
        'idle-unmasked.service' => 'four', 'masked-but-running.service' => 'five'];
}
function pmssSystemdUnitExists($unit) { return $unit !== 'absent.service'; }
function pmssSystemdUnitState($action, $unit) {
    $states = ['active-unwanted.service' => ['active', 'enabled'], 'masked-idle.service' => ['inactive', 'masked'],
        'idle-unmasked.service' => ['inactive', 'enabled'], 'masked-but-running.service' => ['active', 'masked']];
    return $states[$unit][$action === 'is-active' ? 0 : 1];
}
function pmssStopDisableMaskSystemdUnit($unit, $label, $quiet) { $GLOBALS['calls'][] = 'stop:'.$unit; }
function pmssRecoverRequiredSystemdServices() { $GLOBALS['calls'][] = 'recover'; }
PHP;
        return $this->pmssRunInlinePhpJson($script.'function pmssSystemdRuntimeAvailable() { return '.var_export($runtime, true).'; }'.$source);
    }

    public function testOnlyRequiredUnitsStartAndNginxKeepsItsValidation(): void
    {
        foreach (['inactive', 'failed'] as $active) {
            foreach (['enabled', 'enabled-runtime'] as $enabled) {
                $row = $this->observe(['active' => $active, 'enabled' => $enabled]);
                $this->assertSame(['nginx', 'ssh', 'cron', 'proftpd'], array_column($row['steps'], 0));
                $this->assertStringContainsAllStrings(['nginx -t && systemctl start nginx',
                    'systemctl is-active --quiet nginx', '--property=MainPID', '"$pmssNginxMainPid" -gt 0'], $row['steps'][0][1]);
                foreach (array_slice($row['steps'], 1) as [$unit, $command]) {
                    $this->assertSame("systemctl start '".$unit."' && systemctl is-active --quiet '".$unit."'", $command);
                }
                $this->assertTrue($row['released']);
            }
        }
    }

    public function testDisabledMaskedMissingAndUnknownEnablementNeverStarts(): void
    {
        foreach (['disabled', 'masked', 'masked-runtime', 'static', 'indirect', 'not-found', '', null] as $enabled) {
            $this->assertSame([], $this->observe(['enabled' => $enabled])['steps']);
        }
    }

    public function testActiveTransitionalAndUnknownActivityNeverStarts(): void
    {
        foreach (['active', 'activating', 'deactivating', 'reloading', 'maintenance', 'unknown', '', null] as $active) {
            $this->assertSame([], $this->observe(['active' => $active])['steps']);
        }
    }

    public function testBootShutdownAndUnavailableManagerNeverStart(): void
    {
        foreach (['initializing', 'starting', 'stopping', 'offline', 'maintenance', 'unknown', ''] as $manager) {
            $row = $this->observe(['manager' => [$manager]]);
            $this->pmssAssertArraySubsetSame(['steps' => [], 'released' => true], $row);
        }
        $this->assertSame([], $this->observe(['runtime' => false])['steps']);
        $this->assertSame(4, count($this->observe(['manager' => ['degraded']])['steps']));
        $this->assertSame(1, count($this->observe(['manager' => ['running', 'stopping']])['steps']));
    }

    public function testBusyOrUnavailableUpdateLockSkipsRecovery(): void
    {
        foreach (['busy' => 'update lock busy', 'unavailable' => 'update lock unavailable'] as $lock => $message) {
            $row = $this->observe(['lock' => $lock]);
            $this->assertSame([], $row['steps']);
            $this->pmssAssertMessagesContain($row['logs'], $message);
        }
    }

    public function testLockExcludesUpdatesThroughoutActionsAndRestoresDescriptorEnvironment(): void
    {
        $row = $this->observe([]);
        $this->assertSame([true, true, true, true], array_column($row['steps'], 2));
        $this->assertSame([true, true, true, true], array_column($row['steps'], 3));
        $this->assertSame('fixture-prior', $row['fds']);
        foreach (['export', 'step'] as $fault) {
            $row = $this->observe(['fault' => $fault]);
            $this->pmssAssertArraySubsetSame(['error' => 'fixture fault', 'released' => true, 'fds' => 'fixture-prior'], $row);
        }
    }

    public function testFailedStartDoesNotPreventOtherRequiredServices(): void
    {
        $this->assertSame(4, count($this->observe(['rc' => 1])['steps']));
    }

    /** Run real recovery code with namespaced observations, keeping all commands inert. */
    private function observe(array $options): array
    {
        $root = $this->pmssMakeTempDir('pmss-required-services-');
        return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('RequiredServicesFixture', 'scripts/lib/update/services/systemd/recovery.php',
            ' require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
function pmssSystemdRuntimeAvailable() { return $GLOBALS['options']['runtime']; }
function shell_exec($command) {
    if ($command !== 'systemctl is-system-running 2>/dev/null') throw new \RuntimeException('unexpected probe');
    $states = &$GLOBALS['options']['manager'];
    return count($states) > 1 ? array_shift($states) : $states[0];
}
function pmssSystemdUnitState($action, $unit) {
    return $GLOBALS['options'][$action === 'is-enabled' ? 'enabled' : 'active'];
}
function logMessage($message) { $GLOBALS['logs'][] = $message; }
function pmssLockHandleExportChildCloseFds($handle) {
    \pmssLockHandleExportChildCloseFds($handle);
    if ($GLOBALS['options']['fault'] === 'export') throw new \RuntimeException('fixture fault');
}
function runStep($description, $command) {
    $other = \pmssLockFileAcquire($GLOBALS['path'], true, 'c', false, true, $busy);
    \pmssLockHandleRelease($other);
    $GLOBALS['steps'][] = [substr($description, strlen('Recovering required system service ')), $command,
        $other === false && $busy, \pmssLockChildClosePrefix() !== ''];
    if ($GLOBALS['options']['fault'] === 'step') throw new \RuntimeException('fixture fault');
    return $GLOBALS['options']['rc'];
}
PHP
        ).'$GLOBALS["options"] = '.var_export($options + ['active' => 'inactive', 'enabled' => 'enabled',
            'runtime' => true, 'manager' => ['running'], 'lock' => '', 'fault' => '', 'rc' => 0], true).';'
            .'$GLOBALS["path"] = '.var_export($root.'/update.lock', true).';'.<<<'PHP'
$GLOBALS['steps'] = $GLOBALS['logs'] = []; $held = false;
if ($GLOBALS['options']['lock'] === 'busy') $held = \pmssLockFileAcquire($GLOBALS['path'], true);
if ($GLOBALS['options']['lock'] === 'unavailable') $GLOBALS['path'] = dirname($GLOBALS['path']);
putenv(PMSS_UPDATE_LOCK_FDS_ENV.'=fixture-prior');
[, $failure] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssRecoverRequiredSystemdServices', [$GLOBALS['path']]);
\pmssLockHandleRelease($held);
$after = \pmssLockFileAcquire($GLOBALS['path'], true);
$released = $after !== false;
\pmssLockHandleRelease($after);
echo json_encode(['steps' => $GLOBALS['steps'], 'logs' => $GLOBALS['logs'], 'released' => $released,
    'fds' => getenv(PMSS_UPDATE_LOCK_FDS_ENV), 'error' => $failure === null ? null : $failure->getMessage()]);
PHP);
    }
}
