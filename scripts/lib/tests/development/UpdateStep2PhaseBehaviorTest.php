<?php
/** Lock phase-2 result reporting, installer selection and shutdown recovery outcomes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';

/**
 * Execute update-step2.php through step2Lock.php, step2Preflight.php, step2System.php,
 * step2Services.php, step2Apps.php, step2Users.php and step2Finalize.php, with host effects recorded.
 */
class UpdateStep2PhaseBehaviorTest extends TestCase
{
    use UpdateStep2FlowTrait;

    public function testCompletionResultsKeepExactSoftFailurePayloadsAndContinue(): void
    {
        foreach ([
            [[], []],
            [['permissionsRc' => 7], [['Refreshing system permissions', 7, 'setupPermissions_exit']]],
            [['ownership' => false], [['Checking top-level root ownership invariant', 1, 'top_level_ownership_invariant']]],
            [['ownership' => 1], [['Checking top-level root ownership invariant', 1, 'top_level_ownership_invariant']]],
            [['benchmarkRc' => '9'], [['Running post-install storage benchmark', 9, 'storage_benchmark_exit']]],
            [['benchmarkRc' => null], []],
            [['permissionsRc' => 3, 'ownership' => 0, 'benchmarkRc' => -2], [
                ['Refreshing system permissions', 3, 'setupPermissions_exit'],
                ['Checking top-level root ownership invariant', 1, 'top_level_ownership_invariant'],
                ['Running post-install storage benchmark', -2, 'storage_benchmark_exit'],
            ]],
        ] as [$scenario, $expected]) {
            $flow = $this->pmssRunUpdateStep2Flow($scenario);
            $failures = array_values(array_filter($flow['events'], static function (array $event): bool { return $event[0] === 'failure'; }));
            $this->assertSame(array_map(static function (array $row): array { return array_merge(['failure'], $row, ['soft']); }, $expected), $failures);
            $this->assertSame([true, null], [$flow['completed'], $flow['stopped']], 'Soft failures must reach completion');
        }
    }

    /** Refs #1428: a package baseline that still fails after recovery must not end as a normal, completed run. */
    public function testPackageStepFailingAfterRecoveryEndsTheRunFailedWithoutCompletionStamps(): void
    {
        $endStatuses = static function (array $flow): array {
            $statuses = [];
            foreach ($flow['events'] as $event) {
                if ($event[0] === 'phase' && $event[1] === 'update-step2') $statuses[] = $event[2];
            }
            return $statuses;
        };
        $healthy = $this->pmssRunUpdateStep2Flow([]);
        $this->assertSame([0, ['start', 'end']], [$healthy['rc'], $endStatuses($healthy)]);
        $this->assertTrue($this->updateStep2Position($healthy, 'marker', '/var/run/pmss/updated') > -1);
        $this->assertTrue($this->updateStep2Position($healthy, 'marker', '/etc/seedbox/config/version') > -1);

        $failed = $this->pmssRunUpdateStep2Flow(['baselineOk' => false]);
        $this->assertSame([1, ['start', 'error']], [$failed['rc'], $endStatuses($failed)], 'Failed package step: the run must end with a failure status');
        $this->assertSame(-1, $this->updateStep2Position($failed, 'marker', '/var/run/pmss/updated'), 'No update completion stamp for a run whose packages were not applied');
        $this->assertSame(-1, $this->updateStep2Position($failed, 'marker', '/etc/seedbox/config/version'), 'No completed-version stamp for a run whose packages were not applied');
        // Fail soft stays: every later step still ran before the run reported its failure.
        $this->assertSame([true, null], [$failed['completed'], $failed['stopped']]);
        $this->assertTrue($this->updateStep2Position($failed, 'step', 'Refreshing root cron configuration') > -1);
        $this->assertTrue($this->updateStep2Position($failed, 'callable', 'Refreshing MOTD') > -1);
    }

    /** ADR 0423: a bus access rule that is not in effect ends the run as failed, after every later step has run. */
    public function testAccessRuleNotInEffectFailsTheRunWithoutCompletionStamps(): void
    {
        $flow = $this->pmssRunUpdateStep2Flow(['rulesLoaded' => false]);
        $statuses = [];
        foreach ($flow['events'] as $event) {
            if ($event[0] === 'phase' && $event[1] === 'update-step2') $statuses[] = $event[2];
        }
        $this->assertSame([1, ['start', 'error'], [true, null]], [$flow['rc'], $statuses, [$flow['completed'], $flow['stopped']]]);
        $this->assertSame(-1, $this->updateStep2Position($flow, 'marker', '/var/run/pmss/updated'));
        $this->assertSame(-1, $this->updateStep2Position($flow, 'marker', '/etc/seedbox/config/version'));
        $this->assertTrue($this->updateStep2Position($flow, 'step', 'Refreshing root cron configuration') > -1);
    }

    /** ADR 0388: a package step that succeeded with one failing source left out (ADR 0386) is a completed run: stamps, exit 0, a closing warning. */
    public function testExcludedSourceStillCompletesTheRunWithStampsAndAWarning(): void
    {
        $flow = $this->pmssRunUpdateStep2Flow(['excluded' => 'mediaarea.net']);
        $statuses = [];
        foreach ($flow['events'] as $event) {
            if ($event[0] === 'phase' && $event[1] === 'update-step2') $statuses[] = $event[2];
        }
        $this->assertSame([0, ['start', 'end'], [true, null]], [$flow['rc'], $statuses, [$flow['completed'], $flow['stopped']]]);
        $this->assertTrue($this->updateStep2Position($flow, 'marker', '/var/run/pmss/updated') > -1, 'The update completion stamp is written');
        $this->assertTrue($this->updateStep2Position($flow, 'marker', '/etc/seedbox/config/version') > -1, 'The completed-version stamp is written');
        $warnings = array_values(array_filter($flow['events'], static function (array $event): bool {
            return $event[0] === 'log' && strpos($event[1], '[WARN] Completion recorded with the mediaarea.net source left out') === 0;
        }));
        $this->assertSame(1, count($warnings), 'The run names the excluded source once');
        $healthy = $this->pmssRunUpdateStep2Flow([]);
        $this->assertSame(0, count(array_filter($healthy['events'], static function (array $event): bool {
            return $event[0] === 'log' && strpos($event[1], 'Completion recorded with') !== false;
        })), 'A run with no excluded source carries no such warning');
        $failed = $this->pmssRunUpdateStep2Flow(['excluded' => 'mediaarea.net', 'baselineOk' => false]);
        $this->assertSame([1, -1], [$failed['rc'], $this->updateStep2Position($failed, 'marker', '/etc/seedbox/config/version')], 'An excluded source never hides a baseline that still failed');
    }

    public function testInstallerSelectionStaysSortedAndSkipsOnlyHelperModules(): void
    {
        $flow = $this->pmssRunUpdateStep2Flow(['apps' => array_map(static function (string $file): string {
            return '/scripts/lib/update/apps/'.$file;
        }, ['fixtureZ.php', 'servarr.php', 'remoteBinary.php', 'pythonVenv.php', 'openvpn.php', 'arr.php', 'fixtureA.php'])]);
        $loaded = array_values(array_filter($flow['events'], static function (array $event): bool {
            return $event[0] === 'profiled' && strpos($event[1], 'Loading app installer ') === 0;
        }));
        $this->assertSame(['Loading app installer fixtureA.php', 'Loading app installer fixtureZ.php'], array_column($loaded, 1));
        $this->assertSame(true, $flow['completed']);
    }

    public function testCronShutdownRestoreKeepsCompletionDryRunAndMissingHelperGates(): void
    {
        foreach ([
            [[], 0],
            [['stopAt' => 'Ensuring root user slice TasksMax is unlimited (preflight)'], 1],
            [['stopAt' => 'Updating all user environments'], 1],
            [['stopAt' => 'Updating all user environments', 'dry' => true], 0],
            [['stopAt' => 'Updating all user environments', 'missingCron' => true], 0],
        ] as [$scenario, $expected]) {
            $flow = $this->pmssRunUpdateStep2Flow($scenario + ['runShutdown' => true]);
            $restores = array_values(array_filter($flow['events'], static function (array $event): bool {
                return $event[0] === 'step' && $event[1] === 'Restoring root cron configuration (shutdown)';
            }));
            $this->assertSame($expected, count($restores), json_encode($scenario));
            if ($expected === 1) $this->assertSame('/scripts/util/setupRootCron.php', $restores[0][2]);
        }
    }
}
