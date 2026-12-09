<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/iopsLimit.php';
require_once dirname(__DIR__, 2).'/user/iopsLimitEnforcer.php';

/**
 * Monthly IOPS budget (#1307): judged on the last 7 days scaled to 30, an over-budget account is held at least
 * 3 days, and the held /home read cap is the budget's own rate with a floor of 30, only where the kernel can hold it.
 * Expected values come from the budget as published: 10M operations per 30 days for the storage series.
 */
class IopsBudgetHoldTest extends TestCase
{
    private const BUDGET = 10000000;

    private function stats(float $weekRead, float $weekWrite, float $month = 0.0): string
    {
        return $this->pmssWriteTempFile('iops-budget-stats-', serialize([
            'io_read_ops' => ['raw' => ['month' => $month, 'week' => $weekRead]],
            'io_write_ops' => ['raw' => ['month' => 0.0, 'week' => $weekWrite]],
        ]));
    }

    public function testBudgetUsageIsTheLastSevenDaysScaledToThirty(): void
    {
        // 400K ops/day for a week: 2.8M -> 12M per 30 days, over a 10M budget.
        $this->assertSame(12000000, \pmssIopsBudgetUsage($this->stats(2000000, 800000)));
        // 300K ops/day: 2.1M -> 9M, within budget, even with a heavy older month total.
        $this->assertSame(9000000, \pmssIopsBudgetUsage($this->stats(2100000, 0, 40000000)));
        // The month window stays readable for its other users.
        $this->assertSame(40000000, \pmssReadUserMonthlyIopsUsage($this->stats(2100000, 0, 40000000)));
    }

    public function testOverBudgetAccountIsHeldThreeDaysBeforeRelease(): void
    {
        $day = 86400;
        foreach ([
            [12000000, false, 0, 'enforce'],          // over budget, not yet marked
            [12000000, true, 5 * $day, 'none'],       // still over budget: stays held
            [9000000, true, 2 * $day, 'none'],        // back within budget after 2 days: still held
            [9000000, true, 3 * $day, 'restore'],     // within budget and 3 days held: released
            [9000000, false, 0, 'none'],              // within budget, never marked
        ] as $case) {
            $plan = \pmssIopsLimitEnforcementPlan(self::BUDGET, $case[0], $case[1], $case[2]);
            $this->assertSame($case[3], $plan['action'], json_encode($case));
        }
        // A budget removed (0) releases at once.
        $this->assertSame('restore', \pmssIopsLimitEnforcementPlan(0, 12000000, true, 60)['action']);
    }

    public function testHeldReadCapIsTheBudgetRateWithAFloorOf30(): void
    {
        $this->assertSame(30, \pmssIopsBudgetReadCap(self::BUDGET));      // ~4 IOPS average -> floor
        $this->assertSame(300, \pmssIopsBudgetReadCap(777000000));       // a large budget keeps its own rate
    }

    public function testHeldReadCapNeedsMarkerBudgetAndKernel(): void
    {
        $runtime = $this->pmssMakeTempDir('iops-budget-runtime-');
        $this->pmssEnsureDir($runtime.'/iopsLimitEnforced', 0700);
        $this->pmssWriteFiles($runtime, ['iopsLimits/acct1' => (string) self::BUDGET,
            'iopsLimits/acct2' => (string) self::BUDGET], 0700);

        // Budget set, no marker: no cap.
        $this->assertSame(null, \pmssIopsBudgetHeldReadCap('acct2', true, $runtime));
        $this->pmssWriteFile($runtime.'/iopsLimitEnforced/acct1', (string) (time() - 3600));
        $this->assertSame(30, \pmssIopsBudgetHeldReadCap('acct1', true, $runtime));
        // A kernel that cannot hold read caps gets none.
        $this->assertSame(null, \pmssIopsBudgetHeldReadCap('acct1', false, $runtime));
        // Marked but budget removed: no cap.
        $this->pmssWriteFile($runtime.'/iopsLimits/acct1', '0');
        $this->assertSame(null, \pmssIopsBudgetHeldReadCap('acct1', true, $runtime));
    }

    public function testMarkerTimeFallsBackToMtimeForAnOldMarker(): void
    {
        $runtime = $this->pmssMakeTempDir('iops-budget-marker-');
        $path = $runtime.'/m';
        $this->assertSame(null, \pmssIopsBudgetMarkerTime($path));
        $this->pmssWriteFile($path, '1700000000');
        $this->assertSame(1700000000, \pmssIopsBudgetMarkerTime($path));
        $this->pmssWriteFile($path, '');
        touch($path, 1600000000);
        $this->assertSame(1600000000, \pmssIopsBudgetMarkerTime($path));
    }

    public function testEnforceLogLineStatesTheCapOnlyWhereOneIsHeld(): void
    {
        $held = \pmssIopsLimitLogLine('enforce', false, self::BUDGET, 12000000, 100, 30, 1764000000);
        $this->assertTrue(strpos($held, '/home read cap 30 IOPS, held at least until 2025-11-24 16:00 UTC') !== false, $held);
        $none = \pmssIopsLimitLogLine('enforce', false, self::BUDGET, 12000000, 100);
        $this->assertTrue(strpos($none, 'no read cap on this kernel') !== false, $none);
        $this->assertFalse(strpos($none, 'cap 30') !== false);
    }

    public function testCapWriterAppliesTheBudgetCapBeforeTheClearBranch(): void
    {
        $source = $this->pmssReadRepoFile('scripts/lib/cgroup/directIopsCycle.php');
        $this->assertOrderedStrings(['pmssIopsBudgetHeldReadCap(', 'Off leaves no dynamic read cap behind'],
            $source, 'budget cap must be set before the clear branch: ', 'budget cap must be set before the clear branch: ');
        $this->assertStringContainsString("'monthly-iops-budget'", $source, 'budget cap writes carry their own audit reason');
    }

    public function testHeldCapRecordRoundTripsAndRejectsJunk(): void
    {
        $runtime = $this->pmssMakeTempDir('iops-budget-record-');
        $this->assertSame(null, \pmssIopsBudgetCapRecordRead('acct1', $runtime));
        $this->assertTrue(\pmssIopsBudgetCapRecordWrite('acct1', 30, $runtime));
        $this->assertSame(30, \pmssIopsBudgetCapRecordRead('acct1', $runtime));
        $this->assertSame(0600, fileperms($runtime.'/iopsBudgetCap/acct1') & 0777);
        $this->assertTrue(\pmssIopsBudgetCapRecordWrite('acct1', 300, $runtime));
        $this->assertSame(300, \pmssIopsBudgetCapRecordRead('acct1', $runtime));
        foreach (['', '0', '-30', 'thirty', '30 IOPS'] as $junk) {
            $this->pmssWriteFile($runtime.'/iopsBudgetCap/acct1', $junk);
            $this->assertSame(null, \pmssIopsBudgetCapRecordRead('acct1', $runtime), $junk);
        }
    }

    public function testReleaseClearsOnlyTheRecordedCapAndKeepsTheRecordUntilItIsGone(): void
    {
        // UC05: with no other cap to write, a released account keeps the held cap unless the writer takes it back.
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/lib/cgroup/directThrottleApply.php', [
            'if ($held !== $recordedCap) return true;', 'pmssIopsClearThrottle($path, $device, $dryRun)',
            "'monthly-iops-budget-release'",
        ]);
        $source = $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/lib/cgroup/directIopsCycle.php', [
            'pmssIopsBudgetCapRecordWrite((string) $user, $budgetCap)',
            'pmssCgroupIopsReadClear($user, $releaseUid, $majMin, $DRY_RUN, $written, $errors, $recordedCap)',
            'if ($released && !$DRY_RUN) pmssIntegerSettingFileRemove(',
        ]);
        $this->assertOrderedStrings(['pmssIopsBudgetHeldReadCap(', 'pmssIopsBudgetCapRecordRead(',
            'Off leaves no dynamic read cap behind'], $source,
            'release runs after the hold is read, before the clear branch: ',
            'release runs after the hold is read, before the clear branch: ');
    }
}
