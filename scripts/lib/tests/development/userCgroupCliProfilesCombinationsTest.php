<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/UserConfigCgroupCliTrait.php';

class UserCgroupCliProfilesCombinationsTest extends TestCase
{
    use UserConfigCgroupCliTrait;

    public function testNvmeProfileNoIoLimits(): void
    {
        $this->assertStringContainsAndOmitsStrings(['IOWeight=200'], ['IOReadBandwidthMax='],
            $this->pmssRunUserConfigCgroupCli(['root', '--apply', '--dry-run', '--device=/home', '--io-profile=nvme'], [
                'PMSS_HOME_DEVICE' => '/dev/pmssNVME',
            ]));
    }

    public function testBulkProfileRaisesWeights(): void
    {
        $this->assertStringContainsAllStrings(['IOWeight=500', 'CPUWeight=300', 'TasksMax=8192'],
            $this->pmssRunUserConfigCgroupCli(['root', '--apply', '--dry-run', '--device=/home', '--io-profile=bulk'], [
                'PMSS_HOME_DEVICE' => '/dev/pmssBULK',
            ]));
    }

    public function testCombinedNumericProfilesMatchSnapshot(): void
    {
        $this->assertStringContainsString("MemoryHigh=1024M\nMemoryMax=1280M\nCPUWeight=50\nIOWeight=200\nTasksMax=8192",
            $this->pmssRunUserConfigCgroupCli(['root', '--apply', '--dry-run', '--cpu-profile=low', '--tasks-profile=high', '--mem-profile=heavy']));
    }

    public function testExplicitIoWeightOverridesProfile(): void
    {
        $this->assertStringContainsString('IOWeight=777',
            $this->pmssRunUserConfigCgroupCli(['root', '--apply', '--dry-run', '--device=/home', '--io-profile=bulk', '--io-weight=777'], [
                'PMSS_HOME_DEVICE' => '/dev/pmssBULK',
            ]));
    }

    public function testInvalidDevicePathSkipsIoLines(): void
    {
        $this->assertStringNotContainsString('IOReadBandwidthMax=',
            $this->pmssRunUserConfigCgroupCli(['root', '--apply', '--dry-run', '--device=/nope', '--io-profile=hdd']));
    }

    public function testExplicitIoReadBwFlagProducesIoLine(): void
    {
        $this->assertStringContainsString('IOReadBandwidthMax=/dev/sda 3M',
            $this->pmssRunUserConfigCgroupCli(['root', '--apply', '--dry-run', '--io-read-bw=/dev/sda:3M']));
    }
}
