<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/UserConfigCgroupCliTrait.php';

class UserCgroupCliProfilesTest extends TestCase
{
    use UserConfigCgroupCliTrait;

    public function testCpuProfileLowSetsWeight50(): void
    {
        $this->assertStringContainsString('CPUWeight=50',
            (string)$this->pmssRunUserConfigCgroupCliWithPolicy([], ['root', '--dry-run', '--cpu-profile=low']));
    }

    public function testTasksProfileHighSets8192(): void
    {
        $this->assertStringContainsString('TasksMax=8192',
            (string)$this->pmssRunUserConfigCgroupCliWithPolicy([], ['root', '--dry-run', '--tasks-profile=high']));
    }

    public function testMemProfileHeavyDerivesMax(): void
    {
        $this->assertStringContainsAllStrings(['MemoryHigh=', 'MemoryMax='],
            $this->pmssRunUserConfigCgroupCliWithPolicy([], ['root', '--dry-run', '--mem-profile=heavy']));
    }

    public function testDeviceHomeResolveUsesEnv(): void
    {
        $this->assertStringContainsString('IOReadBandwidthMax=/dev/testhome 5M', $this->pmssRunUserConfigCgroupCliWithPolicy([],
            ['root', '--dry-run', '--device=/home', '--io-profile=hdd'],
            ['PMSS_HOME_DEVICE' => '/dev/testhome']
        ), 'device resolution failed');
    }

    public function testAdditiveSingleChangeOnlyCpuWeight(): void
    {
        $this->assertStringContainsAndOmitsStrings(['CPUWeight=333'], ['IOWeight=', 'TasksMax='],
            $this->pmssRunUserConfigCgroupCli(['root', '--dry-run', '--cpu-weight=333']));
    }

    public function testWipeDryRunDoesNotApply(): void
    {
        $this->assertStringContainsString('dry-run',
            $this->pmssRunUserConfigCgroupCli(['root', '--dry-run', '--wipe']));
    }
}
