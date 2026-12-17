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
