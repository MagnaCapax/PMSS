<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/userSystemdWatchdog.php';
require_once __DIR__.'/../common/TestCase.php';

class UserSystemdWatchdogTest extends TestCase
{
    public function testUnitNamesOnlyReturnsAccountAuthoredServices(): void
    {
        $home = $this->pmssMakeTempDir('user-systemd-watchdog-units-');
        $this->pmssWriteFiles($home.'/.config/systemd/user', [
            'custom.service' => '[Unit]', 'docker.service' => '[Unit]', 'custom.timer' => '[Unit]',
        ]);

        $this->assertSame(['custom.service'], \pmssUserSystemdWatchdogUnitNames($home));
    }

    public function testUnitNamesRejectsMissingAndSymlinkedDirectories(): void
    {
        $home = $this->pmssMakeTempDir('user-systemd-watchdog-unsafe-');
        $target = $this->pmssMakeTempDir('user-systemd-watchdog-target-');
        $this->pmssWriteRelativeFile($target, 'user/custom.service', '[Unit]');
        $this->assertSame([], \pmssUserSystemdWatchdogUnitNames($home));

        $this->pmssWriteSymlinks($home, ['.config/systemd' => $target]);
        $this->assertSame([], \pmssUserSystemdWatchdogUnitNames($home));
    }

    public function testObservationRequiresLingerUnitsAndProductionCgroupMode(): void
    {
        $units = ['custom.service'];
        $this->assertTrue(\pmssUserSystemdWatchdogShouldObserve(true, $units, 'v1'));
        $this->assertFalse(\pmssUserSystemdWatchdogShouldObserve(false, $units, 'v1'));
        $this->assertFalse(\pmssUserSystemdWatchdogShouldObserve(true, [], 'v1'));
        $this->assertFalse(\pmssUserSystemdWatchdogShouldObserve(true, $units, 'v2'));
        $this->assertFalse(\pmssUserSystemdWatchdogShouldObserve(true, $units, 'unknown'));
    }

    public function testManagerStateNormalizesExpectedSystemctlResults(): void
    {
        foreach ([
            [['rc' => 0, 'stdout' => "active\n"], 'active'],
            [['rc' => 3, 'stdout' => "inactive\n"], 'inactive'],
            [['rc' => 3, 'stdout' => "failed\n"], 'inactive'],
            [['rc' => 0, 'stdout' => "activating\n"], 'unknown'],
            [['rc' => 4, 'stdout' => "unknown\n"], 'unknown'],
        ] as $case) {
            $actual = \pmssUserSystemdWatchdogManagerState(1001, self::pmssMakeCallbacks(['probe' => $case[0]])['probe']);
            $this->assertSame($case[1], $actual);
        }
        $this->assertSame('unknown', \pmssUserSystemdWatchdogManagerState(0));
    }

    public function testSnapshotDebouncesInactiveManagerAcrossTwoObservations(): void
    {
        $first = \pmssUserSystemdWatchdogSnapshot('fixtur01', 1, 'inactive');
        $second = \pmssUserSystemdWatchdogSnapshot('fixtur01', 1, 'inactive', $first);

        $this->assertSame('pending', $first['state']);
        $this->pmssAssertArraySubsetSame(['state' => 'degraded', 'restartPolicy' => 'observe-only', 'accountUnitCount' => 1], $second);
    }

    public function testSnapshotResetsDebounceAndFailsSoftOnUnknown(): void
    {
        $previous = \pmssUserSystemdWatchdogSnapshot('fixtur01', 1, 'inactive');
        $healthy = \pmssUserSystemdWatchdogSnapshot('fixtur01', 1, 'active', $previous);
        $unknown = \pmssUserSystemdWatchdogSnapshot('fixtur01', 1, 'unknown', $previous);

        $this->assertSame('healthy', $healthy['state']);
        $this->assertSame('unknown', $unknown['state']);
    }

    public function testPendingObservationAndUnannouncedRecoveryStayQuiet(): void
    {
        [, $output] = $this->pmssCaptureStdout(static function (): void {
            \pmssUserSystemdWatchdogLogTransition('fixtur01', ['state' => 'pending'], []);
            \pmssUserSystemdWatchdogLogTransition('fixtur01', ['state' => 'healthy'], ['state' => 'pending']);
        });

        $this->assertSame('', $output);
    }

    public function testStatusWriteIsAtomicReadableAndCustomerReadable(): void
    {
        $home = $this->pmssMakeTempDir('user-systemd-watchdog-status-');
        $path = \pmssUserSystemdWatchdogStatusPath($home);
        $status = \pmssUserSystemdWatchdogSnapshot('fixtur01', 1, 'active');

        $this->assertTrue(\pmssUserSystemdWatchdogStatusWrite($home, $path, $status));
        $this->assertEquals($status, \pmssJsonFileReadAssoc($path, true));
        $this->assertSame(0644, fileperms($path) & 0777);
        $this->assertFalse(\pmssUserSystemdWatchdogStatusWrite($home, '/tmp/outside.json', $status));
    }

    public function testRunUserPublishesOnlyForEligibleAccounts(): void
    {
        $homeRoot = $this->pmssMakeTempDir('user-systemd-watchdog-homes-');
        $lingerRoot = $this->pmssMakeTempDir('user-systemd-watchdog-linger-');
        $this->pmssWriteRelativeFile($homeRoot.'/fixtur01', '.config/systemd/user/custom.service', '[Unit]');
        $this->pmssWriteRelativeFile($lingerRoot, 'fixtur01', '');
        $ops = self::pmssMakeCallbacks(['lookup' => ['uid' => 1001], 'probe' => ['rc' => 0, 'stdout' => "active\n"]]);
        $status = null;

        $this->pmssWithEnv(['PMSS_CGROUP_MODE' => 'v1'], static function () use (&$status, $homeRoot, $lingerRoot, $ops): void {
            $status = \pmssUserSystemdWatchdogRunUser('fixtur01', $homeRoot, $lingerRoot, $ops['probe'], $ops['lookup']);
        });

        $this->assertSame('healthy', $status['state']);
        $this->assertTrue(is_file($homeRoot.'/fixtur01/.systemd-user-status.json'));
        $this->assertSame(null, \pmssUserSystemdWatchdogRunUser('bad-name', $homeRoot, $lingerRoot, $ops['probe'], $ops['lookup']));
    }

    public function testRunUserSkipsAccountsWithoutIntentAndCgroupV2(): void
    {
        $homeRoot = $this->pmssMakeTempDir('user-systemd-watchdog-skip-homes-');
        $lingerRoot = $this->pmssMakeTempDir('user-systemd-watchdog-skip-linger-');
        $this->pmssWriteRelativeFile($homeRoot.'/fixtur01', '.config/systemd/user/docker.service', '[Unit]');
        $this->pmssWriteRelativeFile($lingerRoot, 'fixtur01', '');
        $probe = static function (): array { throw new \RuntimeException('probe must not run'); };
        $lookup = self::pmssMakeCallbacks(['lookup' => ['uid' => 1001]])['lookup'];

        $this->pmssWithEnv(['PMSS_CGROUP_MODE' => 'v1'], function () use ($homeRoot, $lingerRoot, $probe, $lookup): void {
            $this->assertSame(null, \pmssUserSystemdWatchdogRunUser('fixtur01', $homeRoot, $lingerRoot, $probe, $lookup));
        });
        $this->pmssWriteRelativeFile($homeRoot.'/fixtur01', '.config/systemd/user/custom.service', '[Unit]');
        $this->pmssWithEnv(['PMSS_CGROUP_MODE' => 'v2'], function () use ($homeRoot, $lingerRoot, $probe, $lookup): void {
            $this->assertSame(null, \pmssUserSystemdWatchdogRunUser('fixtur01', $homeRoot, $lingerRoot, $probe, $lookup));
        });
    }

    /** The root cron runs the media-stack watchdog and then the per-user systemd watchdog for every managed user. */
    public function testCronRunsBothWatchdogsForEveryManagedUser(): void
    {
        $source = $this->pmssReadRepoFile('scripts/cron/mediaStackInstancesCheck.php');
        $source = preg_replace('/^require_once .*;\n/m', '', substr($source, strpos($source, '<?php') + 5));
        $stubs = 'namespace MediaStackCronFixture; '
            .'function pmssRootGuardAuditAndKill($log) { return (int) \getenv("FIXTURE_FINDINGS"); } '
            .'function pmssCronLockAcquire($name, $onBusy, $acquire) { return true; } function pmssCronLockSkipLog($message) {} '
            .'function pmssListManagedUsersResult($command) { return ["exitCode" => (int) \getenv("FIXTURE_LIST_RC"), "users" => ["fixtur01", "fixtur02"]]; } '
            .'function pmssResolvePathFromEnv($key, $default) { return "/fixture/home"; } '
            .'function pmssCliReturnWithStderr($message, $rc) { return $rc; } '
            .'function pmssMediaStackWatchdogRunUser($user, $home) { $GLOBALS["calls"][] = ["media-stack", $user, $home]; } '
            .'function pmssUserSystemdWatchdogRunUser($user, $home) { $GLOBALS["calls"][] = ["user-systemd", $user, $home]; } ';
        $script = '$GLOBALS["calls"] = []; \register_shutdown_function(static function () { echo "\n".json_encode($GLOBALS["calls"]); }); '
            .'eval('.var_export($stubs.$source, true).');';
        $run = function (array $environment) use ($script): array {
            $result = $this->pmssExecInlinePhp($script, $environment + ['FIXTURE_FINDINGS' => '0', 'FIXTURE_LIST_RC' => '0'], '2>/dev/null');
            $lines = explode("\n", trim($result['output']));
            return [$result['rc'], json_decode((string) end($lines), true)];
        };

        $both = [['media-stack', 'fixtur01', '/fixture/home'], ['user-systemd', 'fixtur01', '/fixture/home'],
            ['media-stack', 'fixtur02', '/fixture/home'], ['user-systemd', 'fixtur02', '/fixture/home']];
        $this->assertSame([0, $both], $run([]));
        // A root-owned ARR process found by the guard fails the run but does not skip the watchdogs.
        $this->assertSame([1, $both], $run(['FIXTURE_FINDINGS' => '2']));
        // A failed account listing runs nothing and fails the run.
        $this->assertSame([3, []], $run(['FIXTURE_LIST_RC' => '3']));
    }
}
