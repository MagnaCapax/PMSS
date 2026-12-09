<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../cgroup/directApply.php';
require_once __DIR__.'/../../cgroup/policy.php';

/**
 * Source-level guards for the direct cgroup-v1 IOPS writer.
 *
 * The cron cycle has root-only sysfs preflights, so these tests
 * verify the safety-critical ordering without executing the live entrypoint.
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
        foreach (['8:0', "8:0\n", "8:0\r\n", " 8:0\n", "\t8:0\n"] as $raw) {
            $this->assertSame('8:0', \pmssCgroupPolicyDeviceMajorMinorResolve('/dev/sda',
                self::pmssMakeCallbacks(['read' => $raw])['read']));
        }
        foreach (['', 'error', "8:0\n8:1", '8:', '8:0 100'] as $raw) {
            $this->assertSame(null, \pmssCgroupPolicyDeviceMajorMinorResolve('/dev/sda',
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

    public function testCronSourceSafetyContracts(): void
    {
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/lib/cgroup/directIopsCycle.php', [
            'foreach ($userConfigs as $user => $json) {',
            'if (($uid = pmssCgroupDirectUserUidOrError($user, $errors)) === null) {',
            '$sliceDir = pmssCgroupDirectUserSliceDir($uid);',
            "foreach (['read' => \$readIops, 'write' => \$writeIops] as \$dir => \$iops)",
        ], 'missing IOPS passwd UID guard: ', 'IOPS UID guard must run before sysfs path assembly: ');
        // The facade owns the shared write lifecycle; pure spec policy has its own module.
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/lib/cgroup/directApply.php', [
            'function pmssIopsThrottleApply(string $cgPath, string $majMin, ?int $iops, bool $dryRun): array',
            "pmssCgroupDirectUserBlkioPathAllowed(\$cgPath, ['blkio.throttle.read_iops_device', 'blkio.throttle.write_iops_device'])",
            "return ['ok' => false, 'reason' => 'invalid-target', 'cur' => null];",
            'if (($iops === null && !is_writable($cgPath)) || @file_put_contents($cgPath, $desired) === false)',
        ], 'missing IOPS direct-write guard: ', 'IOPS direct-write guard must run before file_put_contents: ');
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/lib/cgroup/directPolicy.php', [
            'function pmssIopsParseSpec($raw): ?int',
            'Do not let an arbitrary "label:number" string trigger a /home throttle.',
            "if (preg_match('#^(?:/home|/dev/[^:\\r\\n\\x00]+):([0-9]+)$#', \$raw, \$m) !== 1) {",
            '$n = (int) $m[1];',
        ], 'missing IOPS config spec guard: ', 'IOPS config spec guard must run before suffix parsing: ');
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
