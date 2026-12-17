<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UserConfigFlowTrait.php';

class userConfigCommandContractsTest extends TestCase
{
    use UserConfigFlowTrait;

    /** A new account's qBittorrent config is written through the managed writer only, never by a raw write that could follow a link. */
    public function testUserConfigSourceContractsRemainStable(): void
    {
        $writes = static function (array $events, string $kind): array {
            return array_values(array_filter($events, static function (array $event) use ($kind): bool { return $event[0] === $kind; }));
        };
        $events = $this->pmssRunUserConfigFlow();
        $this->assertSame([['managed-write', '/home/fixtur01/.config/qBittorrent/qBittorrent.conf', 0600]], $writes($events, 'managed-write'));
        $this->assertSame([], $writes($events, 'raw-write'));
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
