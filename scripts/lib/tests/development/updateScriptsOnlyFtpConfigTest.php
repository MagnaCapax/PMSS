<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UpdateBootstrapMainTrait.php';

class UpdateScriptsOnlyFtpConfigTest extends TestCase
{
    use UpdateBootstrapMainTrait;

    /** A scripts-only run refreshes the FTP configuration when its helper exists, skips phase two, and does nothing on a dry run. */
    public function testScriptsOnlyRefreshesFtpConfigWhenAvailable(): void
    {
        $ftp = function (array $events): array {
            return array_values(array_filter($events, static function (string $event): bool { return strpos($event, 'run: ') === 0 && strpos($event, 'ftpConfig.php') !== false; }));
        };
        $fetched = ['fetched' => 'git/main@2026-07-20 09:00'];
        $run = $this->pmssRunBootstrapMain(['git/main', '--scripts-only'], $fetched + ['ftp' => '1']);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertSame(1, count($ftp($run['events'])), 'the FTP helper runs once');
        $this->assertFalse(in_array('step2', $run['events'], true), 'phase two is skipped');
        $this->assertSame(['permissions: --scripts-only run', 'root-cron: scripts-only'], array_values(array_filter($run['events'], static function (string $event): bool {
            return strpos($event, 'permissions: --') === 0 || strpos($event, 'root-cron: ') === 0;
        })));

        $without = $this->pmssRunBootstrapMain(['git/main', '--scripts-only'], $fetched);
        $this->assertSame([0, []], [$without['rc'], $ftp($without['events'])], 'no FTP helper on the host, nothing to run');

        $dry = $this->pmssRunBootstrapMain(['git/main', '--scripts-only', '--dry-run'], $fetched + ['ftp' => '1']);
        $this->assertSame([0, []], [$dry['rc'], $ftp($dry['events'])], 'a dry run changes nothing');
    }
}
