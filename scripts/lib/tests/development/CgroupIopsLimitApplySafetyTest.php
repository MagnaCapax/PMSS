<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../cgroup/directApply.php';
require_once __DIR__.'/../../cgroup/policy.php';

/**
 * Guards for the direct cgroup-v1 IOPS writer.
 *
 * The cron cycle has root-only sysfs preflights, so these tests run the functions it
 * calls without executing the live entrypoint.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
final class CgroupIopsLimitApplySafetyTest extends TestCase
{
    public function testMajorMinorGuardConsumesTheEntireWriteToken(): void
    {
        foreach (['0:0', '8:0', '259:65535', '008:000', '4294967295:4294967295'] as $token) {
            $this->assertTrue(\pmssCgroupPolicyMajorMinorIsValid($token));
        }
        foreach (["8:0\n", "8:0\r\n", "8:0\r", "8:0\0", "\n8:0", '8:0 ',
            "8:0\n8:1", '8:0 100', '', '8:', ':0', '-8:0', '8:0.5'] as $token) {
            $this->assertFalse(\pmssCgroupPolicyMajorMinorIsValid($token), json_encode($token));
        }
    }

    public function testMajorMinorResolverPreservesSysfsLineNormalization(): void
    {
        // Sysfs returns a newline-terminated record; normalization belongs at the read boundary.
        foreach ([['8:0', ['8:0', "8:0\n", "8:0\r\n", " 8:0\n", "\t8:0\n"]],
            [null, ['', 'error', "8:0\n8:1", '8:', '8:0 100']]] as [$expected, $inputs]) foreach ($inputs as $raw) {
            $this->assertSame($expected, \pmssCgroupPolicyDeviceMajorMinorResolve('/dev/sda',
                self::pmssMakeCallbacks(['read' => $raw])['read']));
        }
    }

    public function testMajorMinorResolverMapsAPartitionToItsDisk(): void
    {
        // /home on a partition (/dev/nvme0n1p4) has no /sys/block/<partition>/dev; the throttle needs the disk's token.
        $read = static function (string $path): string { return ['/sys/block/nvme0n1/dev' => "259:0\n", '/sys/block/sda/dev' => "8:0\n"][$path] ?? ''; };
        $globbed = [];
        $glob = static function (string $pattern) use (&$globbed) { $globbed[] = $pattern;
            return $pattern === '/sys/block/*/nvme0n1p4/partition' ? ['/sys/block/nvme0n1/nvme0n1p4/partition'] : []; };
        $this->assertSame('259:0', \pmssCgroupPolicyDeviceMajorMinorResolve('/dev/nvme0n1p4', $read, $glob));
        $this->assertSame('8:0', \pmssCgroupPolicyDeviceMajorMinorResolve('/dev/sda', $read, $glob), 'a whole disk keeps its own token');
        $two = static function (string $pattern): array { return ['/sys/block/a/x/partition', '/sys/block/b/x/partition']; };
        $this->assertSame(null, \pmssCgroupPolicyDeviceMajorMinorResolve('/dev/x', $read, $two), 'an ambiguous parent is not guessed');
        $this->assertSame(null, \pmssCgroupPolicyDeviceMajorMinorResolve('/dev/sd*', $read, $glob), 'a glob character never reaches glob()');
        $this->assertSame(false, in_array('/sys/block/*/sd*/partition', $globbed, true));
    }

    /** Root writes into sysfs from per-account config: only a real account, an allowed per-user file and a plain spec reach it. */
    public function testCronSourceSafetyContracts(): void
    {
        $errors = 0;
        foreach (['root', 'fixtur-no-such-account', '../fixtur01'] as $user) {
            $this->assertSame(null, \pmssCgroupDirectUserUidOrError($user, $errors), $user.' never becomes a slice path');
        }
        $this->assertSame(3, $errors, 'each refused account is counted as an error');

        $outside = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-iops-outside-', 0700).'/blkio.throttle.read_iops_device', "keep\n");
        $slice = '/sys/fs/cgroup/blkio/user.slice/user-1000.slice';
        foreach ([$outside, $slice.'/blkio.bfq.weight', '/sys/fs/cgroup/blkio/user.slice/user-0.slice/blkio.throttle.read_iops_device',
            $slice.'/../user-0.slice/blkio.throttle.read_iops_device', $slice.'/blkio.throttle.read_iops_device/../x'] as $path) {
            $this->assertSame(['ok' => false, 'reason' => 'invalid-target', 'cur' => null], \pmssIopsThrottleApply($path, '8:0', 2000, false), $path);
        }
        foreach (['8:0;x', '', '8', 'a:b'] as $majMin) {
            $this->assertSame('invalid-target', \pmssIopsThrottleApply($slice.'/blkio.throttle.read_iops_device', $majMin, 2000, false)['reason'], $majMin);
        }
        foreach ([0, -5] as $iops) {
            $this->assertSame('invalid-target', \pmssIopsThrottleApply($slice.'/blkio.throttle.read_iops_device', '8:0', $iops, false)['reason']);
        }
        $this->assertSame("keep\n", (string) file_get_contents($outside), 'a refused target is never written');
        $this->assertSame('no-slice', \pmssIopsThrottleApply('/sys/fs/cgroup/blkio/user.slice/user-987654321.slice/blkio.throttle.read_iops_device', '8:0', null, false)['reason'],
            'an allowed per-user file that does not exist is a quiet no-op, not a refusal');

        foreach ([['/home:5', 5], ['/dev/md0:2000', 2000], ['label:123', null], ["/dev/x\n:5", null], ['/home:0', null], ['/home:-5', null],
            ['/dev/md0:2000:3', null], ['/etc:5', null], ['2000', null], ['', null], ['0', null], [['/home:5'], null], [null, null]] as [$spec, $expected]) {
            $this->assertSame($expected, \pmssIopsParseSpec($spec), json_encode($spec));
        }
    }

    public function testSharedDirectBlkioPathGuardLocksPerUserTargetShapes(): void
    {
        $allowed = ['blkio.throttle.read_iops_device', 'blkio.throttle.write_iops_device'];
        $this->assertSame('/sys/fs/cgroup/blkio/user.slice/user-1000.slice', \pmssCgroupDirectUserSliceDir(1000));
        $this->assertSame('/sys/fs/cgroup/blkio/user.slice/user-1000.slice/blkio.bfq.weight', \pmssCgroupDirectUserBlkioFilePath(1000, 'blkio.bfq.weight'));
        $this->assertTrue(\pmssCgroupDirectUserBlkioPathAllowed('/sys/fs/cgroup/blkio/user.slice/user-1000.slice/blkio.bfq.weight', ['blkio.bfq.weight']));
        foreach ([
            ['/sys/fs/cgroup/blkio/user.slice/user-1000.slice/blkio.throttle.read_iops_device', true],
            ['/sys/fs/cgroup/blkio/user.slice/user-1000.slice/blkio.throttle.write_iops_device', true],
            ['/sys/fs/cgroup/blkio/user.slice/user-1000.slice/blkio.bfq.weight', false],
            ['/sys/fs/cgroup/blkio/user.slice/user-0.slice/blkio.throttle.read_iops_device', false],
            ['/sys/fs/cgroup/blkio/user.slice/user-1000.slice/../blkio.throttle.read_iops_device', false],
        ] as [$path, $expected]) {
            $this->assertSame($expected, \pmssCgroupDirectUserBlkioPathAllowed($path, $allowed));
        }
    }

    public function testAbsentBlkioHierarchyIsCleanNoopForRootRuntime(): void
    {
        $missingRoot = $this->pmssMakeTempPath('pmss-missing-blkio-');
        $check = \pmssCgroupDirectRuntimeCheck('INFO: /sys/fs/cgroup/blkio absent (cgroup-v2 host); not applicable here', 0, $missingRoot);

        $this->pmssAssertArraySubsetSame([
            'exitCode' => 0, 'message' => 'INFO: /sys/fs/cgroup/blkio absent (cgroup-v2 host); not applicable here',
        ], $check);
    }

    public function testPlannedUsersPreserveCycleAccountingAndResolverFailures(): void
    {
        $usersDir = $this->pmssMakeTempDir('pmss-cgroup-users-', 0700);
        $this->pmssWriteFiles($usersDir, [
            'fixtur01.json' => '{"enabled":true}', 'fixtur02.json' => '{"enabled":true}',
            'skipme.json' => '{"enabled":false}', 'badjson.json' => '{', 'bad name.json' => '{"enabled":true}',
        ], 0700);

        $total = 0;
        $errors = 0;
        $seenResolvers = [];
        $planned = iterator_to_array(\pmssCgroupDirectPlannedUsers(
            $usersDir,
            $total,
            $errors,
            static function (string $user, array $json): ?array {
                return ($json['enabled'] ?? false) === true ? ['plan' => $user.'-work'] : null;
            },
            static function (string $user, int &$errors) use (&$seenResolvers): ?int {
                $seenResolvers[] = $user;
                if ($user === 'fixtur02') {
                    $errors++;
                    return null;
                }
                return 1000 + count($seenResolvers);
            }
        ), false);

        $this->assertSame(2, $total, 'only planned valid configs count toward total');
        $this->assertSame(3, $errors, 'bad json, invalid username, and failed UID resolution count as errors');
        $this->assertEquals(['fixtur01', 'fixtur02'], $seenResolvers, 'skipped plans must not resolve UIDs');
        $this->assertSame(1, count($planned));
        $this->pmssAssertArraySubsetSame([0 => 'fixtur01', 1 => 1001], $planned[0]);
        $this->assertEquals(['plan' => 'fixtur01-work'], $planned[0][2]);
    }

}
