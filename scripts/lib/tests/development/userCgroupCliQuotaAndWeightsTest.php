<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CgroupTestCase.php';

/** Quota and weight planning by the real manager against a simulated cgroup v2 system. */
class UserCgroupCliQuotaAndWeightsTest extends \PMSS\Testing\CgroupTestCase
{
    public function testCgroupCliPlansExpectedQuotaAndWeights(): void
    {
        $this->sys->findmnt['/home'] = '/dev/null';
        foreach ([
            [['testuser', '--apply', '--dry-run', '--memory-high=500', '--cpu-quota-percent=70'], ['CPUQuota=70%']],
            // 1600 MiB derives weight 320; derived IOWeight is capped at 200 for BFQ.
            [['testuser', '--apply', '--dry-run', '--memory-high=1600'], ['CPUWeight=320', 'IOWeight=200']],
            [['testuser', '--apply', '--dry-run', '--memory-high=1600', '--cpu-weight=50'], ['CPUWeight=50', 'IOWeight=200']],
            [['testuser', '--apply', '--dry-run', '--device=/home', '--io-profile=bulk'], ['IOWeight=500', 'CPUWeight=300', 'TasksMax=8192']],
        ] as [$argv, $expectedFragments]) {
            $this->assertStringContainsAllStrings($expectedFragments, $this->runMgr($argv)['out']);
        }
    }
}
