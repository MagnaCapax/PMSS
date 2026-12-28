<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/UserConfigCgroupCliTrait.php';

class UserCgroupCliExplicitIoFlagsTest extends TestCase
{
    use UserConfigCgroupCliTrait;

    public function testIoWriteBandwidthFlag(): void
    {
        $this->assertStringContainsString('IOWriteBandwidthMax=/dev/sda 12M',
            $this->pmssRunUserConfigCgroupCli(['root', '--apply', '--dry-run', '--io-write-bw=/dev/sda:12M']));
    }

    public function testIoReadIopsFlag(): void
    {
        $this->assertStringContainsString('IOReadIOPSMax=/dev/sda 77',
            $this->pmssRunUserConfigCgroupCli(['root', '--apply', '--dry-run', '--io-read-iops=/dev/sda:77']));
    }

    public function testIoWriteIopsFlag(): void
    {
        $this->assertStringContainsString('IOWriteIOPSMax=/dev/sda 88',
            $this->pmssRunUserConfigCgroupCli(['root', '--apply', '--dry-run', '--io-write-iops=/dev/sda:88']));
    }

    public function testCombinedIoFlags(): void
    {
        $this->assertStringContainsAllStrings(['IOReadBandwidthMax=/dev/sda 1M', 'IOWriteIOPSMax=/dev/sda 9'],
            $this->pmssRunUserConfigCgroupCli(['root', '--apply', '--dry-run', '--io-read-bw=/dev/sda:1M', '--io-write-iops=/dev/sda:9']));
    }

    public function testExplicitIoFlagsKeepCanonicalPropertyOrder(): void
    {
        $this->assertStringContainsString("[Planned IO properties]\nIOReadBandwidthMax=/dev/sda 1M\nIOWriteBandwidthMax=/dev/sda 2M\nIOReadIOPSMax=/dev/sdb 8\nIOWriteIOPSMax=/dev/sdb 9\n",
            $this->pmssRunUserConfigCgroupCli(['root', '--apply', '--dry-run', '--io-write-iops=/dev/sdb:9', '--io-read-bw=/dev/sda:1M', '--io-write-bw=/dev/sda:2M', '--io-read-iops=/dev/sdb:8']));
    }
}
