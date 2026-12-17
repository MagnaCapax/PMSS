<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UpdateBootstrapFixtureTrait.php';
require_once __DIR__.'/../fixtures/UpdateBootstrapMainTrait.php';

class UpdateBootstrapStep2FailureRecoveryTest extends TestCase
{
    use UpdateBootstrapFixtureTrait;
    use UpdateBootstrapMainTrait;

    /** After staging, the permissions the snapshot tightened are reopened before an upgrade or phase two starts, never on a dry run. */
    public function testSnapshotPermissionsRestoreAfterSelfUpdateBeforeUpgradeAndPhase2(): void
    {
        $steps = ['fetch', 'stage', 'self-update', 'permissions: snapshot staging', 'dist-upgrade', 'step2'];
        $order = function (array $events) use ($steps): array {
            return array_values(array_filter($events, static function (string $event) use ($steps): bool { return in_array($event, $steps, true); }));
        };

        $run = $this->pmssRunBootstrapMain(['git/main', '--dist-upgrade=12'], ['fetched' => 'git/main@2026-07-20 09:00']);
        $this->assertSame(0, $run['rc'], $run['output']);
        $this->assertSame($steps, $order($run['events']), 'the restore comes after staging and before the upgrade and phase two');

        // An update that restarts itself leaves the restore and phase two to the refreshed copy.
        $restart = $this->pmssRunBootstrapMain(['git/main'], ['fetched' => 'git/main@2026-07-20 09:00', 'selfUpdate' => '1']);
        $this->assertSame(0, $restart['rc'], $restart['output']);
        $this->assertSame(['fetch', 'stage', 'self-update'], $order($restart['events']));

        // The refreshed copy does not fetch again, and still restores before phase two.
        $child = $this->pmssRunBootstrapMain(['git/main', '--skip-self-update']);
        $this->assertSame(0, $child['rc'], $child['output']);
        $this->assertSame(['permissions: snapshot staging', 'step2'], $order($child['events']));

        $dry = $this->pmssRunBootstrapMain(['git/main', '--dry-run'], ['fetched' => 'git/main@2026-07-20 09:00']);
        $this->assertSame(0, $dry['rc'], $dry['output']);
        $this->assertSame(['fetch', 'self-update'], $order($dry['events']), 'a dry run never restores permissions');
        $this->assertSame(['stage dry-run', 'step2 dry-run'], array_values(array_intersect($dry['events'], ['stage dry-run', 'step2 dry-run'])));
    }

    /** A dry run reads and reports: it changes neither the package sources nor the Debian release, whichever flags come with it. */
    public function testDryRunLeavesPackageSourcesAndReleaseAlone(): void
    {
        $reads = ['root', 'lock', 'fetch', 'commit', 'version-line', 'stage dry-run', 'record', 'self-update', 'step2 dry-run'];
        $fetched = ['fetched' => 'git/main@2026-07-20 09:00'];
        foreach ([[], ['--dist-upgrade=12']] as $flags) {
            $dry = $this->pmssRunBootstrapMain(array_merge(['git/main', '--dry-run'], $flags), $fetched);
            $this->assertSame(0, $dry['rc'], $dry['output']);
            $this->assertTrue(in_array('step2 dry-run', $dry['events'], true), 'the dry run reaches its end');
            $this->assertSame([], array_values(array_diff($dry['events'], $reads)), implode(' ', $flags));
        }
        $real = $this->pmssRunBootstrapMain(['git/main', '--dist-upgrade=12'], $fetched);
        $this->assertSame(['apt-sources', 'dist-upgrade'], array_values(array_intersect($real['events'], ['apt-sources', 'dist-upgrade'])));
    }

    /** A failed phase two refreshes the permissions the staged snapshot tightened, then the update stops with phase two's status. */
    public function testPhase2FailureRefreshesPermissionsBeforeFatal(): void
    {
        foreach ([1, 255] as $status) {
            $result = $this->pmssRunUpdateBootstrapScenario('runUpdateStep2(false);', ['FIXTURE_STEP2_RC' => (string) $status]);
            $this->assertSame($status, $result['rc'], $result['output']);
            $this->assertSame(['step2 cron=absent hold=yes', 'root-cron-setup', 'permissions'], $result['events'], 'status '.$status);
        }

        // A phase two that succeeds leaves the permissions alone, and a dry run never starts phase two.
        $ok = $this->pmssRunUpdateBootstrapScenario('runUpdateStep2(false);');
        $this->assertSame([0, ['step2 cron=absent hold=yes', 'root-cron-setup']], [$ok['rc'], $ok['events']], $ok['output']);
        $dry = $this->pmssRunUpdateBootstrapScenario('runUpdateStep2(true);', ['FIXTURE_STEP2_RC' => '1']);
        $this->assertSame([0, []], [$dry['rc'], $dry['events']], $dry['output']);
    }
}
