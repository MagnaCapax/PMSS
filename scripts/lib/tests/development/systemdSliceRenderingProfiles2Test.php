<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/systemPrep.php';

class SystemdSliceRenderingProfiles2Test extends TestCase
{
    public function testCpuQuotaRenderedFromPolicyDefault(): void
    {
        $this->assertStringContainsString('CPUQuota=85%', $this->pmssSystemdSliceRender([
            'v2Template' => "[Slice]\nCPUQuota=%%USER_CGROUP_CPU_QUOTA%%\n",
            'policy' => ['cpuQuotaPercent' => 85],
            'totalMemMiB' => 4096,
        ]), 'CPUQuota percent not expanded');
    }

    public function testCpuQuotaInfinityPreserved(): void
    {
        $this->assertStringContainsString('CPUQuota=infinity', $this->pmssSystemdSliceRender([
            'v2Template' => "[Slice]\nCPUQuota=%%USER_CGROUP_CPU_QUOTA%%\n",
            'policy' => ['cpuQuotaPercent' => 'infinity'],
            'totalMemMiB' => 2048,
        ]), 'CPUQuota infinity not rendered');
    }

    public function testMountPolicyAppendsIoLinesWhenResolvable(): void
    {
        // findmnt is a stub, so the device the mount resolves to is fixed and does not depend on this host's root filesystem.
        $findmntPath = $this->pmssMakeLineOutputStub('findmnt', ['/dev/md1'], 'pmss-findmnt-mount-policy-');
        $this->assertStringContainsString("\nIOReadBandwidthMax=/dev/md1 1M\nIOWriteBandwidthMax=/dev/md1 2M\n", $this->pmssSystemdSliceRender([
            'v2Template' => $this->pmssSystemdSliceTasksTemplate(),
            'policy' => [
                'tasksMax' => 512,
                'mounts' => ['/'=> ['readBw' => '1M', 'writeBw' => '2M']],
            ],
            'env' => $this->pmssPathPrefixedEnvironment($findmntPath),
            'totalMemMiB' => 2048,
        ]));
    }
}
