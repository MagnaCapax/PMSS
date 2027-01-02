<?php
/** Lock account-integrity ranking, rejection accounting and text bytes through the legacy report include. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/accountIntegrity/report.php';

final class AccountIntegrityFindingsCharacterizationTest extends TestCase
{
    /** scripts/lib/accountIntegrity/findings.php must preserve the original public ranking helpers. */
    public function testAccountTotalsDefaultsExtraCountersAndLexicalTies(): void
    {
        $accounts = ['fixtur03' => ['home_unsafe' => 2], 'fixtur02' => ['extra' => 3],
            'fixtur01' => ['restart_failed' => 1, 'rtorrent_missing' => 1],
            2 => ['restart_failed' => 2], 10 => ['uid_unresolved' => 2],
            'bad name' => null, '' => ['restart_failed' => 99]];
        $zero = ['restart_failed' => 0, 'rtorrent_missing' => 0, 'uid_unresolved' => 0, 'home_unsafe' => 0];
        $rejected = 7;
        $this->assertSame([
            'fixtur02' => $zero + ['extra' => 3],
            10 => array_replace($zero, ['uid_unresolved' => 2]),
            2 => array_replace($zero, ['restart_failed' => 2]),
            'fixtur01' => array_replace($zero, ['restart_failed' => 1, 'rtorrent_missing' => 1]),
            'fixtur03' => array_replace($zero, ['home_unsafe' => 2]),
        ], \pmssAccountIntegrityLimitAccounts($accounts, $rejected));
        $this->assertSame(9, $rejected);
        $this->assertSame(null, $accounts['bad name']);
    }

    public function testTargetValuesKeysAndRejectedNamesStayUncoerced(): void
    {
        $targets = ['fixtur03' => 0, 'fixtur02' => 2, 'fixtur01' => 2, 2 => 2, 10 => 2];
        foreach (['', 'bad name', "bad\nname", "bad\0name", 'é', str_repeat('x', 65)] as $name) $targets[$name] = 999;
        $rejected = 3;
        $this->assertSame([10 => 2, 2 => 2, 'fixtur01' => 2, 'fixtur02' => 2, 'fixtur03' => 0],
            \pmssAccountIntegrityLimitTargets($targets, $rejected));
        $this->assertSame(9, $rejected);
        foreach ([[], ['fixtur01' => 0], ['fixtur01' => -1], ['fixtur01' => '2']] as $counts) {
            $this->assertSame($counts, \pmssAccountIntegrityLimitTargets($counts, $rejected));
            $this->assertSame(9, $rejected);
        }
    }

    public function testCapsApplyAfterFilteringAndRankingAllFindings(): void
    {
        $accounts = $targets = [];
        for ($i = 240; $i >= 0; $i--) {
            $name = sprintf('fixtur%03d', $i);
            $accounts[$name] = ['restart_failed' => $i];
            $targets[$name] = $i;
        }
        $accounts['bad name'] = $targets['bad name'] = null;
        $rejected = 0;
        $a = \pmssAccountIntegrityLimitAccounts($accounts, $rejected);
        $t = \pmssAccountIntegrityLimitTargets($targets, $rejected);
        $this->assertSame([200, 'fixtur240', 'fixtur041'], [count($a), key($a), array_keys($a)[199]]);
        $this->assertSame([50, 'fixtur240', 'fixtur191'], [count($t), key($t), array_keys($t)[49]]);
        $this->assertSame(2, $rejected);
    }

    public function testTextSnapshotDistinguishesUnavailableEmptyAndPresentFindings(): void
    {
        $report = ['window_seconds' => 90000, 'uid0_nonroot' => null, 'low_uid_home' => [],
            'passwd_only' => ['fixtur01', 'fixtur02'], 'home_only' => [],
            'start_failures' => (object) ['fixtur01' => []], 'failed_su' => (object) [],
            'ownership_scan' => ['summary' => []], 'partial' => ['passwd', 'time-budget']];
        $this->assertSame("== Account Integrity (last 25 h) ==\n"
            ."uid 0 besides root: unreadable\nuid below 1000 with a /home home: none\n"
            ."only in /etc/passwd: fixtur01, fixtur02\nonly in /home: none\n"
            ."accounts with repeated start failures: 1\ntargets with failed su: 0\nownership scan: present\nfile watch: none\n"
            ."partial: passwd, time-budget\n", \pmssAccountIntegrityRenderText($report));
        $report['partial'] = [];
        $report['ownership_scan'] = null;
        $report['file_watch'] = ['summary' => []];
        $tail = "ownership scan: none\nfile watch: present\n";
        $this->assertSame($tail, substr(\pmssAccountIntegrityRenderText($report), -strlen($tail)));
    }
}
