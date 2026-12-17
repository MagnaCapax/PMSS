<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class userConfigCommandContractsTest extends TestCase
{
    /** Two rules that no single run shows: account config is written through the managed writer, and rootless Docker setup needs no per-user manager. */
    public function testUserConfigSourceContractsRemainStable(): void
    {
        $source = $this->pmssReadRepoFile('scripts/util/userConfig.php')
            .$this->pmssReadRepoFile('scripts/lib/user/userConfigPrepare.php');
        $this->assertStringNotContainsString('file_put_contents($qbittorrentConfigFile', $source, 'Account config writes must use the managed writer');
        $services = $this->pmssReadRepoFile('scripts/lib/user/userConfigServices.php');
        // ADR 0027: rootless-Docker setup must be manager-independent (a per-user systemd manager fails under cgroup v2 + hidepid=2).
        $this->assertStringNotContainsString('machinectl shell', $services);
    }

    public function testUsageTextSeparatesNamedOptionsFromPositionals(): void
    {
        $usage = $this->pmssRunRepoPhpScript('scripts/util/userConfig.php');

        $this->assertStringContainsAllStrings([
            'Usage',
            './userConfig.php USERNAME RAM_MiB DISK_QUOTA_GiB',
            './userConfig.php USERNAME [RESOURCE_OPTIONS]',
            './userConfig.php USERNAME --welcome-message=HTML',
            'Positional Parameters',
            'Named Options',
            '--cpu-weight=WEIGHT',
            '--upload-throttle-kib=KIB',
            '--iops-limit=OPS',
            '--docker-enabled=true|false',
            'Examples',
        ], $usage);
    }

}
