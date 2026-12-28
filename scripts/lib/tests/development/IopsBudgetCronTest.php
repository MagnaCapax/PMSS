<?php
/** Verify monthly IOPS holds survive cgroupIopsLimitApply.php cycles using memory-only host boundaries. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

final class IopsBudgetCronTest extends EntrypointFixtureTestCase
{
    private const READ_PATH = '/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.throttle.read_iops_device';
    private const MARKER = '/fixture/runtime/iopsLimitEnforced/fixtur01';
    private const RECORD = '/fixture/runtime/iopsBudgetCap/fixtur01';

    /** Run the real cron, held-cap policy and guarded throttle writer; carry kernel and marker state between runs. */
    private function cycle(array $options = [], array $args = []): array
    {
        $options += ['mode' => 'enforce', 'ready' => true, 'normal' => 2000, 'budget' => 10000000,
            'kernel' => [self::READ_PATH => '8:0 2000'], 'files' => [self::MARKER => '1700000000']];
        // Inline helpers in order so their file operations resolve to the intercepted namespace below.
        return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('IopsBudgetCronFixture',
            ['scripts/lib/cgroup/directApply.php', 'scripts/lib/user/iopsLimit.php', 'scripts/lib/cgroup/readLimitStatus.php',
                'scripts/lib/cgroup/dynamicIopsContention.php', 'scripts/lib/cgroup/dynamicIopsShadow.php'],
            ' require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';require_once '.var_export(dirname(__DIR__, 2).'/testing/streamFixture.php', true).';'.<<<'PHP'
function openlog(...$args) {}
function syslog(...$args) {}
function closelog() {}
function posix_geteuid() { return 0; }
function posix_getpwnam($user) { return ['uid' => 1001]; }
function glob($pattern) { return ['/etc/seedbox/config/users/fixtur01.json']; }
// Sysfs exists only in this map; no writer reaches the testing host's controllers.
function is_dir($path) { return true; }
function is_file($path) { return isset($GLOBALS['state']['kernel'][$path]); }
function is_writable($path) { return true; }
function file_get_contents($path) { return $GLOBALS['state']['kernel'][$path] ?? ''; }
function file_put_contents($path, $value) {
    if (!empty($GLOBALS['options']['failedWrite'])) return false;
    $GLOBALS['state']['writes'][] = [$path, $value]; $GLOBALS['state']['kernel'][$path] = $value; return strlen($value);
}
function time() { return 1800000000; }
function pmssJsonFileReadAssoc($path, ...$args) {
    if ($path === PMSS_DYNAMIC_IOPS_CONTENTION_STATE_DEFAULT) return ['time' => time() - 300, 'counts' => [1001 => 0]];
    return ['IOReadIOPS' => '/home:'.$GLOBALS['options']['normal']];
}
function pmssPathTargetIsSafe(...$args) { return false; }
function pmssEnsureSafeDir(...$args) { return false; }
function pmssCgroupPolicyLoad() { return ['cgroup' => ['dynamicIops' => ['mode' => $GLOBALS['options']['mode']]]]; }
function pmssCgroupPolicyMountSourceResolve($mount) { return '/dev/fixture'; }
function pmssCgroupPolicyDeviceMajorMinorResolve($device) { return '8:0'; }
function pmssCgroupPolicyHomeDeviceIsMdBacked($device) { return true; }
function pmssCgroupPolicyHomeStorageClassResolve($device) { return 'ssd'; }
function pmssIoCeilingPublishedReadIops($path) { return null; }
function pmssCgroupPolicyDerivedReadIopsCap(...$args) { return null; }
function pmssDynamicIopsKernelReady() { return $GLOBALS['options']['ready']; }
function pmssDynamicIopsSettings($policy) { return ['mode' => $GLOBALS['options']['mode']]; }
// Drive the actual observer and cycle with a chosen allocation, including the keep-kernel path.
function pmssDynamicIopsAllocate(...$args) { return ['fallback' => null]; }
function pmssDynamicIopsReadCaps(...$args) {
    $cap = $GLOBALS['options']['normal']; return $cap === null ? null : ['fixtur01' => $cap];
}
// Keep the real held-cap and record policy, replacing only its persistence boundary.
function pmssIntegerSettingRuntimeUserPath($bucket, $user, $runtime) { return '/fixture/runtime/'.$bucket.'/'.$user; }
function pmssIntegerSettingFileRead(...$args) { return $GLOBALS['options']['budget']; }
function pmssIntegerSettingFileParse($path, $parser) { return isset($GLOBALS['state']['files'][$path]) ? $parser($GLOBALS['state']['files'][$path]) : null; }
function pmssRegularFilePathIsReadable($path) { return isset($GLOBALS['state']['files'][$path]); }
function pmssReadRegularFileContents($path) { return $GLOBALS['state']['files'][$path] ?? null; }
function pmssIntegerSettingStorageDirEnsure(...$args) { return true; }
function pmssAtomicWriteFile($path, $value, $mode) { $GLOBALS['state']['files'][$path] = $value; return true; }
function pmssIntegerSettingFileRemove($path) { unset($GLOBALS['state']['files'][$path]); return true; }
function pmssRootStageFileWrite($path, $raw, $account, $mode) {
    $GLOBALS['state']['notices'][] = json_decode($raw, true);
    return true;
}
function pmssCgroupIopsCensusPrint(...$args) {}
function pmssRunSnapshotLogTask($script, $env, $path, $callback) {
    if ($env === 'PMSS_DYNAMIC_IOPS_LOG') return (int) !empty($GLOBALS['options']['failedLog']);
    [$rc, $bytes] = \pmssTestingMemoryStreamCapture($callback);
    $GLOBALS['state']['audits'][] = json_decode($bytes, true); return $rc;
}
PHP, ['directThrottleApply.php'])
            .'$GLOBALS["options"] = '.var_export($options, true).'; $argv = '.var_export($args, true).';'.<<<'PHP'
$GLOBALS['state'] = ['kernel' => $GLOBALS['options']['kernel'], 'files' => $GLOBALS['options']['files'],
    'writes' => [], 'audits' => [], 'notices' => []];
$GLOBALS['state']['kernel'][pmssCgroupDirectUserSliceDir(1001).'/blkio.throttle.io_serviced'] = '8:0 Read 5340';
\pmssTestingStdoutShutdownCapture(static function () { return json_encode($GLOBALS['state']); });
PHP
            .$this->pmssEntrypointFileSource('scripts/lib/cgroup/directIopsCycle.php',
                ['declare(strict_types=1);' => '', '__DIR__' => var_export($this->pmssRepoPath('scripts/lib/cgroup'), true)])
            .'exit(pmssCgroupIopsCycle(in_array("--dry-run", $argv ?? [], true), in_array("--census", $argv ?? [], true)));',
            ['PMSS_DRY_RUN' => '0']);
    }

    public function testHeldCapSurvivesRepeatedCronRunsAndNormalCapChanges(): void
    {
        $first = $this->cycle();
        $this->assertSame([[[self::READ_PATH, '8:0 30']], 'monthly-iops-budget', '30'],
            [$first['writes'], $first['audits'][0]['source'], $first['files'][self::RECORD]]);
        foreach ([['enforce', 5000], ['enforce', null], ['off', null]] as [$mode, $normal]) {
            $next = $this->cycle(['kernel' => $first['kernel'], 'files' => $first['files'], 'mode' => $mode, 'normal' => $normal]);
            $this->assertSame(['8:0 30', [], []], [$next['kernel'][self::READ_PATH], $next['writes'], $next['audits']]);
        }
    }

    public function testHoldNeverRaisesATighterNormalReadCap(): void
    {
        $row = $this->cycle(['normal' => 20]);
        $this->assertSame([[self::READ_PATH, '8:0 20']], $row['writes']);
        $this->assertSame([], array_column($row['notices'], 'reason'));
        $this->assertFalse(isset($row['files'][self::RECORD]));
    }

    public function testOnlyTheFinalSuccessfulReadCapIsPublishedOnce(): void
    {
        foreach ([['normal' => 3200, 'files' => []], ['normal' => 3200], ['normal' => null]] as $i => $options) {
            $row = $this->cycle($options + ['kernel' => [self::READ_PATH => '8:0 20']]);
            $this->assertSame(1, count($row['notices']));
            $doc = $row['notices'][0];
            $this->assertSame($i === 0 ? null : 'monthly-budget', $doc['reason'] ?? null);
            $this->assertSame([$i === 0 ? 3200 : 30, false], [$doc['read_limit'], $doc['held']]);
            $this->assertSame(['limit' => 20, 'rate' => 17.8, 'seconds' => 300, 'held' => true], $doc['sample']);
            $again = $this->cycle($options + ['kernel' => $row['kernel']]);
            $this->assertSame([], $again['writes']);
            $this->assertSame([$doc['read_limit']], array_column($again['notices'], 'read_limit'));
        }
        foreach ([['normal' => null], ['failedLog' => true], ['failedWrite' => true], ['kernel' => []]] as $failure) {
            $row = $this->cycle($failure + ['normal' => 3200, 'files' => []]);
            $this->assertSame([], $row['notices']);
            $this->assertSame([], $row['writes']);
        }
    }

    public function testMarkerRemovalRestoresNormalCapOrClearsHoldDuringFallback(): void
    {
        $held = $this->cycle();
        unset($held['files'][self::MARKER]);
        foreach ([2000 => '8:0 2000', 0 => '8:0 0'] as $normal => $expected) {
            $row = $this->cycle(['kernel' => $held['kernel'], 'files' => $held['files'], 'normal' => $normal ?: null]);
            $this->assertSame([[[self::READ_PATH, $expected]], false], [$row['writes'], isset($row['files'][self::RECORD])]);
            if ($normal === 0) $this->assertSame('monthly-iops-budget-release', $row['audits'][0]['source']);
        }
    }

    public function testUnsafeKernelNeverAcquiresABudgetCap(): void
    {
        $row = $this->cycle(['mode' => 'off', 'ready' => false, 'normal' => null]);
        $this->pmssAssertArraySubsetSame(['writes' => [[self::READ_PATH, '8:0 0']], 'notices' => []], $row);
        $this->assertFalse(isset($row['files'][self::RECORD]));
    }

    public function testReleaseDuringFallbackLeavesAnUnrelatedKernelCapAlone(): void
    {
        $row = $this->cycle(['normal' => null, 'kernel' => [self::READ_PATH => '8:0 20'], 'files' => [self::RECORD => '30']]);
        $this->assertSame(['8:0 20', [], false],
            [$row['kernel'][self::READ_PATH], $row['writes'], isset($row['files'][self::RECORD])]);
    }

    public function testRemovedBudgetReleasesTheCapEvenBeforeTheMarkerIsRemoved(): void
    {
        $held = $this->cycle();
        $row = $this->cycle(['normal' => null, 'budget' => 0, 'kernel' => $held['kernel'], 'files' => $held['files']]);
        $this->assertSame([[[self::READ_PATH, '8:0 0']], false], [$row['writes'], isset($row['files'][self::RECORD])]);
    }

    public function testPreviewLeavesKernelRecordsAndNoticesUntouched(): void
    {
        foreach ([['--dry-run'], ['--census'], ['--census', '--dry-run']] as $args) {
            $row = $this->cycle([], $args);
            $this->assertSame('8:0 2000', $row['kernel'][self::READ_PATH]);
            $this->pmssAssertArraySubsetSame(['files' => [self::MARKER => '1700000000'],
                'writes' => [], 'audits' => [], 'notices' => []], $row);
        }
    }
}
