<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../cgroup/policy.php';
require_once __DIR__.'/../../cgroup/ioCeilingHistory.php';

/**
 * Hermetic coverage for transient per-user read-IOPS derivation.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
class CgroupReadIopsDerivationTest extends LibraryFixtureTestCase
{
    private function policy(array $extra = []): array
    {
        return array_replace_recursive([
            'ioWeight' => 100,
            'cgroup' => [
                'assignMax' => ['iops' => 2.0],
                'readIopsClassFloors' => ['default' => 200, 'hdd' => 200, 'ssd' => 500, 'nvme' => 750],
            ],
        ], $extra);
    }

    public function testClampBoundaryCases(): void
    {
        $this->assertSame(200, \pmssCgroupPolicyReadIopsClamp(50, 200, 1000));
        $this->assertSame(600, \pmssCgroupPolicyReadIopsClamp(600, 200, 1000));
        $this->assertSame(1000, \pmssCgroupPolicyReadIopsClamp(1500, 200, 1000));
        $this->assertSame(150, \pmssCgroupPolicyReadIopsClamp(50, 200, 150), 'absolute tier ceiling wins over the floor');
    }

    /** Characterize the legacy coercions and precedence; refactoring must not tighten them. */
    public function testAccountPolicyResolutionCharacterization(): void
    {
        foreach ([
            [[], [], 100], [['IOWeight' => '007'], ['ioWeight' => 500], 7],
            // PHP 8 broadened is_numeric() to accept trailing whitespace.
            [['IOWeight' => ' 007 '], ['ioWeight' => 500], PHP_VERSION_ID >= 80000 ? 7 : 500],
            [['IOWeight' => '3.9'], [], 3], [['IOWeight' => 0], ['ioWeight' => '250'], 250],
            [['IOWeight' => []], ['ioWeight' => false], 100],
            [['IOWeight' => -1], ['ioWeight' => null], 100],
        ] as [$source, $policy, $expected]) {
            $this->assertSame($expected, \pmssCgroupPolicyUserIoWeight($source, $policy));
        }
        $policy = ['serviceTypes' => ['plan' => ['resourceIOPSReadMax' => '900'], 'bad' => 'invalid']];
        foreach ([
            [[], null], [['resourceIOPSReadMax' => '50', 'serviceType' => 'plan'], 50],
            [['resourceIOPSReadMax' => 0, 'serviceType' => ' plan '], 900],
            [['serviceType' => ['resourceIOPSReadMax' => '75.9']], 75],
            [['serviceType' => ['resourceIOPSReadMax' => -1]], null],
            [['serviceType' => []], null], [['serviceType' => 'bad'], null],
            [['serviceType' => 'missing'], null], [['serviceType' => null], null],
        ] as [$source, $expected]) {
            $this->assertSame($expected, \pmssCgroupPolicyReadIopsTierCeiling($source, $policy));
        }
        $this->assertSame(['default' => 200, 'storage' => 200, 'hdd' => 200, 'ssd' => 900, 'nvme' => 900],
            \pmssCgroupPolicyReadIopsClassFloors(['cgroup' => ['readIopsClassFloors' =>
                ['SSD' => 900, 'nvme' => 400, 'hdd' => 0, '' => 5, 0 => 5]]]));
    }

    public function testExplicitReadIopsIsNeverOverwrittenByDerivation(): void
    {
        $payload = ['IOReadIOPS' => '/home:777', 'IOWeight' => 300, 'resourceIOPSReadMax' => 2000];

        $this->assertSame(null, \pmssCgroupPolicyDerivedReadIopsCap(
            $payload,
            $this->policy(),
            3000.0,
            300,
            1,
            'hdd',
            true
        ));
        $this->assertSame(200, \pmssCgroupPolicyDerivedReadIopsCap(['IOReadIOPS' => []], $this->policy(), null, 100, 1, 'hdd'));
    }

    public function testMissingOrInsufficientTrackerFallsBackToClassFloorOnly(): void
    {
        $missing = $this->pmssMakeTempPath('pmss-missing-io-ceiling-', '.json');
        $payload = ['IOWeight' => 100, 'resourceIOPSReadMax' => 2000];

        $this->assertSame(null, \pmssIoCeilingPublishedReadIops($missing));
        $this->assertSame(500, \pmssCgroupPolicyDerivedReadIopsCap(
            $payload,
            $this->policy(),
            \pmssIoCeilingPublishedReadIops($missing),
            100,
            1,
            'ssd',
            true
        ));

        $thin = $this->pmssWriteTempFile('pmss-thin-io-ceiling-', json_encode([
            'min_days' => 2,
            'min_samples_per_day' => 144,
            'days' => ['2026-09-20' => ['samples' => 144]],
            'published' => ['read_iops' => 9000],
        ]));
        $this->assertSame(null, \pmssIoCeilingPublishedReadIops($thin));
    }

    public function testDerivedCapUsesWeightShareOversellFloorAndTierCeiling(): void
    {
        $policy = $this->policy();
        $payload = ['IOWeight' => 100, 'resourceIOPSReadMax' => 900];

        $this->assertSame(500, \pmssCgroupPolicyDerivedReadIopsCap($payload, $policy, 1000.0, 400, 4, 'ssd', true));
        $this->assertSame(900, \pmssCgroupPolicyDerivedReadIopsCap($payload, $policy, 5000.0, 400, 4, 'ssd', true));
        $this->assertSame(500, \pmssCgroupPolicyDerivedReadIopsCap($payload, $this->policy(['cgroup' => ['assignMax' => ['iops' => 1.0]]]), 1000.0, 400, 4, 'ssd'));
        $this->assertSame(900, \pmssCgroupPolicyDerivedReadIopsCap($payload, $this->policy(['cgroup' => ['assignMax' => ['iops' => 0]]]), 2000.0, 400, 4, 'ssd'));
    }

    public function testFloorSumAboveMeasuredHostMaxLogsAndSkipsDerivation(): void
    {
        $messages = [];
        $allowed = \pmssCgroupPolicyReadIopsDerivationAllowed(
            300.0,
            200,
            2,
            $this->pmssMakeArrayLogger($messages)
        );

        $this->assertFalse($allowed);
        $this->assertSame(1, count($messages));
        $this->assertStringContainsString('class floor sum 400 exceeds host max 300', $messages[0]);
        $this->assertSame(null, \pmssCgroupPolicyDerivedReadIopsCap(
            ['IOWeight' => 100, 'resourceIOPSReadMax' => 2000],
            $this->policy(),
            300.0,
            200,
            2,
            'hdd',
            $allowed
        ));
    }

    public function testMdBackedHomeIsDetectedSoCallersCanLeaveDerivedCapsUnset(): void
    {
        $root = $this->pmssMakeTempDir('pmss-read-iops-class-', 0700);
        $this->pmssEnsureDir($root.'/md1/md', 0700);
        $this->pmssWriteFile($root.'/sda/queue/rotational', "1\n", 0700);

        $this->assertTrue(\pmssCgroupPolicyHomeDeviceIsMdBacked('/dev/md1', $root));
        $this->assertSame('hdd', \pmssCgroupPolicyHomeStorageClassResolve('/dev/sda', $root));
    }

    /** Lock storage-class precedence across direct disks and stacked devices. */
    public function testHomeStorageClassPreservesDirectAndStackedPrecedence(): void
    {
        $root = $this->pmssMakeTempDir('pmss-read-iops-topology-', 0700);
        foreach (['md0', 'md1', 'sda', 'sdb', 'nvme0n1', 'dm0'] as $device) {
            $this->pmssEnsureDir($root.'/'.$device.'/queue', 0700);
            $this->pmssEnsureDir($root.'/'.$device.'/slaves', 0700);
        }
        $this->pmssWriteFiles($root, [
            'sda/queue/rotational' => "1\n", 'sdb/queue/rotational' => "0\n",
            'dm0/queue/rotational' => "0\n", 'md1/queue/rotational' => "1\n",
        ], 0700);
        $this->pmssWriteSymlinks($root, [
            'md0/slaves/sdb' => $root.'/sdb', 'md0/slaves/sda' => $root.'/sda',
            'dm0/slaves/nvme0n1' => $root.'/nvme0n1', 'md1/slaves/sdb' => $root.'/sdb',
        ], 0700);

        foreach (['sda' => 'hdd', 'sdb' => 'ssd', 'nvme0n1' => 'nvme',
            'md0' => 'hdd', 'md1' => 'hdd', 'dm0' => 'nvme', 'missing' => null] as $device => $class) {
            $this->assertSame($class, \pmssCgroupPolicyHomeStorageClassResolve('/dev/'.$device, $root), $device);
        }
        $this->assertSame(null, \pmssCgroupPolicyHomeStorageClassResolve('/dev/bad name', $root));
    }

    /** Malformed source bytes cannot be normalized into a device observation. */
    public function testStorageObservationRejectsMalformedDevicePaths(): void
    {
        $root = $this->pmssMakeTempDir('pmss-read-iops-paths-', 0700);
        // A root queue would otherwise let dot components masquerade as a disk.
        $this->pmssWriteFile($root.'/queue/rotational', "1\n", 0700);
        $this->pmssEnsureDir($root.'/md', 0700);
        foreach (["\0/dev/sda", "/dev/sda\0", "/bad\0/dev/sda", "/dev/md0\0",
            "/dev/nvme0n1\0", '/dev/.', '/dev/..', '', '/dev/bad name'] as $path) {
            $this->assertSame(null, \pmssCgroupPolicyBlockDeviceName($path));
            $this->assertFalse(\pmssCgroupPolicyHomeDeviceIsMdBacked($path, $root));
            $this->assertSame(null, \pmssCgroupPolicyHomeStorageClassResolve($path, $root));
        }
    }

    /** Reject corrupted sysfs roots even when a device name alone implies its class. */
    public function testStorageObservationRejectsNulSysfsRoots(): void
    {
        foreach (["\0", "/sys/class/block\0", "\0/sys/class/block", "/sys/\0/class/block"] as $root) {
            foreach (['/dev/sda', '/dev/md0', '/dev/nvme0n1', '/dev/dm-0', '/dev/missing'] as $path) {
                $this->assertFalse(\pmssCgroupPolicyHomeDeviceIsMdBacked($path, $root));
                $this->assertSame(null, \pmssCgroupPolicyHomeStorageClassResolve($path, $root));
            }
        }
    }

    /** Preserve valid basename extraction, surrounding whitespace and device punctuation. */
    public function testStorageObservationPreservesValidDeviceNames(): void
    {
        foreach (['/dev/sda' => 'sda', " \t/dev/md0\n" => 'md0', '/dev/nvme0n1p2' => 'nvme0n1p2',
            'sda' => 'sda', '/dev/dm-0' => 'dm-0', '/dev/disk.name' => 'disk.name',
            '/dev/cciss!c0d0' => 'cciss!c0d0', '/dev/device+1' => 'device+1'] as $path => $name) {
            $this->assertSame($name, \pmssCgroupPolicyBlockDeviceName($path));
        }
    }

    public function testDirectCycleDerivesOnlyTheReadLimitAndLeavesAccountConfigsAlone(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-iops-cycle-configs-');
        // fixtur01 has a write limit and no read limit; fixtur02 has an explicit read limit and no write limit.
        $this->pmssWriteFile($dir.'/fixtur01.json', json_encode(['IOWriteIOPS' => '/home:300', 'resourceIOPSReadMax' => 5000]));
        $this->pmssWriteFile($dir.'/fixtur02.json', json_encode(['IOReadIOPS' => '/home:77', 'resourceIOPSReadMax' => 5000]));
        $before = [md5_file($dir.'/fixtur01.json'), md5_file($dir.'/fixtur02.json')];

        $row = $this->directCycle($dir);

        $base = '/sys/fs/cgroup/blkio/user.slice/user-';
        $this->assertSame([
            [$base.'1001.slice/blkio.throttle.read_iops_device', '8:0 3000'],  // derived: 3000 host reads x 2.0 oversell x half the weight
            [$base.'1001.slice/blkio.throttle.write_iops_device', '8:0 300'],  // the write limit is the configured one, nothing derived
            [$base.'1002.slice/blkio.throttle.read_iops_device', '8:0 77'],    // the explicit read limit is kept
        ], $row['writes']);
        $this->assertSame([], $row['files'], 'nothing was persisted through the account store');
        $this->assertSame($before, [md5_file($dir.'/fixtur01.json'), md5_file($dir.'/fixtur02.json')]);
        $this->assertSame(['fixtur01.json', 'fixtur02.json'], array_map('basename', glob($dir.'/*')));
    }

    /** @return array<string,mixed> one run of the direct cron cycle, on in-memory kernel files and the given account configs, with the real derivation policy */
    private function directCycle(string $configDir): array
    {
        $paths = [];
        foreach ([1001, 1002] as $uid) {
            foreach (['read', 'write'] as $direction) {
                $paths['/sys/fs/cgroup/blkio/user.slice/user-'.$uid.'.slice/blkio.throttle.'.$direction.'_iops_device'] = '';
            }
        }
        $options = ['kernel' => $paths, 'uids' => ['fixtur01' => 1001, 'fixtur02' => 1002], 'hostReads' => 3000.0,
            'policy' => ['ioWeight' => 100, 'cgroup' => ['dynamicIops' => ['mode' => 'off'], 'assignMax' => ['iops' => 2.0],
                'readIopsClassFloors' => ['default' => 200, 'hdd' => 200]]]];
        $source = $this->pmssReadRepoFile('scripts/lib/cgroup/directIopsCycle.php');
        return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('DirectIopsCycleFixture',
            ['scripts/lib/cgroup/directApply.php', 'scripts/lib/user/iopsLimit.php'],
            ' require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function openlog(...$args) {}
function syslog(...$args) {}
function closelog() {}
function posix_geteuid() { return 0; }
function posix_getpwnam($user) { return isset($GLOBALS['options']['uids'][$user]) ? ['uid' => $GLOBALS['options']['uids'][$user]] : false; }
// Sysfs exists only in this map; no writer reaches the testing host's controllers.
function is_dir($path) { return strpos($path, '/sys/') === 0 || \is_dir($path); }
function is_file($path) { return isset($GLOBALS['state']['kernel'][$path]); }
function is_writable($path) { return true; }
function file_get_contents($path) { return $GLOBALS['state']['kernel'][$path] ?? \file_get_contents($path); }
function file_put_contents($path, $value) {
    $GLOBALS['state']['writes'][] = [$path, $value]; $GLOBALS['state']['kernel'][$path] = $value; return strlen($value);
}
// The derivation itself stays the real policy; only the host measurements it reads are fixed.
function pmssCgroupPolicyLoad() { return $GLOBALS['options']['policy']; }
function pmssCgroupPolicyMountSourceResolve($mount) { return '/dev/fixture'; }
function pmssCgroupPolicyDeviceMajorMinorResolve($device) { return '8:0'; }
function pmssCgroupPolicyHomeDeviceIsMdBacked($device) { return false; }
function pmssCgroupPolicyHomeStorageClassResolve($device) { return 'hdd'; }
function pmssIoCeilingPublishedReadIops($path) { return $GLOBALS['options']['hostReads']; }
function pmssDynamicIopsKernelReady() { return false; }
function pmssDynamicIopsSettings($policy) { return ['mode' => 'off']; }
// Persistence boundary: anything the cycle tries to keep lands in the recorded files, never on disk.
function pmssIntegerSettingRuntimeUserPath($bucket, $user, $runtime) { return '/fixture/runtime/'.$bucket.'/'.$user; }
function pmssIntegerSettingFileRead(...$args) { return 0; }
function pmssIntegerSettingFileParse($path, $parser) { return isset($GLOBALS['state']['files'][$path]) ? $parser($GLOBALS['state']['files'][$path]) : null; }
function pmssRegularFilePathIsReadable($path) { return isset($GLOBALS['state']['files'][$path]); }
function pmssReadRegularFileContents($path) { return $GLOBALS['state']['files'][$path] ?? null; }
function pmssIntegerSettingStorageDirEnsure(...$args) { return true; }
function pmssAtomicWriteFile($path, $value, $mode) { $GLOBALS['state']['files'][$path] = $value; return true; }
function pmssIntegerSettingFileRemove($path) { unset($GLOBALS['state']['files'][$path]); return true; }
function pmssReadLimitStatusPublish(...$args) { return true; }
function pmssCgroupIopsCensusPrint(...$args) {}
function pmssRunSnapshotLogTask($script, $env, $path, $callback) {
    $handle = fopen('php://memory', 'w+'); $rc = $callback($handle); fclose($handle); return $rc;
}
PHP, ['directThrottleApply.php'])
            .'$GLOBALS["options"] = '.var_export($options, true).';'.<<<'PHP'
$GLOBALS['state'] = ['kernel' => $GLOBALS['options']['kernel'], 'files' => [], 'writes' => []];
\pmssTestingStdoutShutdownCapture(static function () { return json_encode($GLOBALS['state']); });
PHP
            // The cycle reads the account configs from the fixture directory, so any write that reaches one is real and shows in its hash.
            .str_replace(["declare(strict_types=1);", '__DIR__', "'/etc/seedbox/config/users'"],
                ['', var_export($this->pmssRepoPath('scripts/lib/cgroup'), true), var_export($configDir, true)], substr($source, strpos($source, '<?php') + 5))
            .'exit(pmssCgroupIopsCycle(false, false));', ['PMSS_DRY_RUN' => '0']);
    }

    public function testUnknownClassUsesProfileDefaultFloor(): void
    {
        $this->assertSame(200, \pmssCgroupPolicyDerivedReadIopsCap(
            ['IOWeight' => 100, 'resourceIOPSReadMax' => 2000],
            $this->policy(),
            null,
            100,
            1,
            null,
            true
        ));
    }
}
