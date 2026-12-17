<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RootCronSystemdServicesGuardTest extends TestCase
{
    public function testRootCronIncludesSystemdServicesGuard(): void
    {
        $path = 'etc/seedbox/config/root.cron';
        $this->pmssAssertRepoFileContainsAllStrings(
            $path,
            ['MAILTO=""', '/scripts/cron/systemdServicesGuard.php', '/var/log/pmss/systemdServicesGuard.log'],
            'root.cron should include: '
        );
        // The guard runs once at boot and on a schedule.
        preg_match_all('~^(\S.*)/scripts/cron/systemdServicesGuard\.php~m', $this->pmssReadRepoFile($path), $entries);
        $boot = array_filter($entries[1], static function (string $prefix): bool { return strpos($prefix, '@reboot') === 0; });
        $this->assertSame(1, count($boot), 'one @reboot entry');
        $this->assertSame(1, count($entries[1]) - count($boot), 'one scheduled entry');
    }
}
