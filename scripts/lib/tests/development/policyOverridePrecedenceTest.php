<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CgroupTestCase.php';

/** Policy defaults and explicit flags, planned by the real manager against a simulated cgroup v2 system. */
class PolicyOverridePrecedenceTest extends \PMSS\Testing\CgroupTestCase
{
    public function testDefaultsApplyWhenExplicitMissing(): void
    {
        foreach ([
            [
                ['cpuWeight' => 123, 'ioWeight' => 321, 'tasksMax' => 777],
                ['testuser', '--apply', '--dry-run', '--defaults'],
                ['CPUWeight=123', 'IOWeight=321', 'TasksMax=777'],
            ],
            [
                ['cpuWeight' => 111],
                ['testuser', '--apply', '--dry-run', '--defaults', '--cpu-weight=999'],
                ['CPUWeight=999'],
            ],
        ] as [$policy, $argv, $expected]) {
            $this->pmssWriteCgroupPolicyFixture($this->configDir, $policy, 0700);
            $this->assertStringContainsAllStrings($expected, $this->runMgr($argv)['out']);
        }
    }

    public function testDefaultsExpandPolicyMountIoPairs(): void
    {
        $this->pmssWriteCgroupPolicyFixture($this->configDir,
            ['mounts' => ['/home' => ['ioWeight' => 320, 'readBw' => '25M', 'writeBw' => '10M', 'readIops' => 150, 'writeIops' => 90]]], 0700);
        $this->sys->findmnt['/home'] = '/dev/testhome';

        $out = $this->runMgr(['testuser', '--apply', '--dry-run', '--defaults'])['out'];
        $this->assertStringContainsAllStrings(['IODeviceWeight=/dev/testhome 320', 'IOReadBandwidthMax=/dev/testhome 25M', 'IOWriteBandwidthMax=/dev/testhome 10M', 'IOReadIOPSMax=/dev/testhome 150', 'IOWriteIOPSMax=/dev/testhome 90'], $out);
    }

    public function testExplicitIoInputsOverridePolicyMountIoPairs(): void
    {
        $this->sys->findmnt['/home'] = '/dev/testhome';
        $this->sys->findmnt['/dev/manual'] = '/dev/manual';
        foreach ([
            'explicit read bandwidth' => [
                ['testuser', '--apply', '--dry-run', '--defaults', '--io-read-bw=/dev/manual:9M'],
                'IOReadBandwidthMax=/dev/manual 9M',
            ],
            'IO profile' => [
                ['testuser', '--apply', '--dry-run', '--defaults', '--device=/dev/manual', '--io-profile=hdd'],
                'IOReadBandwidthMax=/dev/manual 5M',
            ],
        ] as $label => [$argv, $expected]) {
            $this->pmssWriteCgroupPolicyFixture($this->configDir, ['mounts' => ['/home' => ['readBw' => '25M']]], 0700);
            $out = $this->runMgr($argv)['out'];

            $this->assertStringContainsAndOmitsStrings([$expected => $label], ['IOReadBandwidthMax=/dev/testhome 25M' => $label], $out);
        }
    }
}
