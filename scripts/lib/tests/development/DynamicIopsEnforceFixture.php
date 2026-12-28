<?php
namespace PMSS\Tests;

/** Run the real cron, allocator, guarded writer and audit against memory-only I/O. */
trait DynamicIopsEnforceFixture
{
    /** Keep the extracted cycle and control operations beside the fixture's intercepted host calls. */
    protected function pmssInlinePhpLibraryInNamespace(string $relativePath, string $namespace, array $modules = []): string
    {
        $script = parent::pmssInlinePhpLibraryInNamespace($relativePath, $namespace, $modules);
        if ($relativePath !== 'scripts/lib/cgroup/directApply.php') return $script;
        $script .= parent::pmssInlinePhpLibraryInNamespace('scripts/lib/cgroup/directThrottleApply.php', $namespace);
        $cycle = str_replace(['<?php', 'declare(strict_types=1);', '__DIR__'],
            ['', '', var_export($this->pmssRepoPath('scripts/lib/cgroup'), true)], $this->pmssReadRepoFile('scripts/lib/cgroup/directIopsCycle.php'));
        return $script.'eval('.var_export('namespace '.$namespace.';'.$cycle, true).');';
    }

    private function enforceCycle(array $options = [], array $args = []): array
    {
        $script = 'namespace DynamicIopsEnforceFixture; require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/streamFixture.php'), true).';'.<<<'PHP'
use \Throwable;
function time() { return $GLOBALS['options']['now'] ?? 1800000000; }
function php_uname($mode) { return $GLOBALS['options']['release'] ?? '7.3.4'; }
function pmssCronLockAcquire($name) {
    $GLOBALS['lock'] = $name;
    if (!empty($GLOBALS['options']['busy'])) exit(0);
    return fopen('php://memory', 'w+');
}
function openlog(...$args) { return true; }
function syslog($level, $message) { $GLOBALS['messages'][] = $message; return true; }
function closelog() {}
\pmssTestingStdoutShutdownCapture(static function ($output) {
    return json_encode(['kernel' => $GLOBALS['kernel'], 'writes' => $GLOBALS['writes'],
        'lock' => $GLOBALS['lock'] ?? null, 'notices' => $GLOBALS['notices'] ?? [],
        'logs' => $GLOBALS['logs'], 'stateWrites' => $GLOBALS['stateWrites'], 'messages' => $GLOBALS['messages'], 'output' => $output]);
});
function posix_geteuid() { return 0; }
function posix_getpwnam($user) { return ['uid' => $user === 'other' ? 1002 : 1001]; }
function glob($pattern) {
    $paths = ['/etc/seedbox/config/users/fixture.json'];
    if (isset($GLOBALS['options']['other'])) $paths[] = '/etc/seedbox/config/users/other.json';
    if ($GLOBALS['options']['badConfig'] ?? false) $paths[] = '/etc/seedbox/config/users/broken.json';
    return $paths;
}
function is_dir($path) { return true; }
function is_file($path) { return isset($GLOBALS['kernel'][$path]); }
function is_writable($path) { return true; }
function file_get_contents($path) { return $GLOBALS['kernel'][$path] ?? ''; }
function file_put_contents($path, $data) {
    $GLOBALS['writes'][] = [$path, $data]; $GLOBALS['kernel'][$path] = $data; return strlen($data);
}
function pmssPathTargetIsSafe(...$args) { return false; }
function pmssEnsureSafeDir(...$args) { return true; }
function pmssAtomicJsonFileWrite($path, $state, $mode) {
    if ($GLOBALS['options']['stateFailure'] ?? false) return false;
    $GLOBALS['stateWrites'][] = [$path, $state, $mode]; return true;
}
function pmssIopsBudgetHeldReadCap($user, $ready) { return $ready && $user === 'fixture' ? ($GLOBALS['options']['budget'] ?? null) : null; }
function pmssIopsBudgetCapRecordRead($user) { return null; }
function pmssIopsBudgetCapRecordWrite($user, $cap) { return true; }
function pmssRootStageFileWrite($path, $raw, $user, $mode) { $GLOBALS['notices'][$user] = json_decode($raw, true); return true; }
function pmssCgroupPolicyLoad() { return $GLOBALS['policy']; }
function pmssCgroupPolicyMountSourceResolve($mount) { return $GLOBALS['options']['device'] ?? ($GLOBALS['options']['md'] ? '/dev/md0' : '/dev/sda'); }
function pmssCgroupPolicyDeviceMajorMinorResolve($device) { return '8:0'; }
function pmssCgroupPolicyHomeDeviceIsMdBacked($device) { return $GLOBALS['options']['md']; }
function pmssCgroupPolicyHomeStorageClassResolve($device) { return $GLOBALS['options']['media'] ?? 'hdd'; }
function pmssIoCeilingPublishedReadIops($path) { return $GLOBALS['options']['capacity']; }
function pmssJsonFileReadAssoc($path, $safe = false) {
    if (substr($path, -11) === 'broken.json') return null;
    if (substr($path, -12) === 'fixture.json') return $GLOBALS['options']['source'];
    if (basename($path) === 'other.json') return $GLOBALS['options']['other'];
    if (isset($GLOBALS['options']['state'][$path])) return $GLOBALS['options']['state'][$path];
    if (basename($path) === 'fleetCompare.json') return $GLOBALS['options']['fleet'] ?? null;
    return ['computed_at' => gmdate('c', time())];
}
function pmssDynamicIopsPressure($samples, $now) {
    if ($GLOBALS['options']['throw'] ?? false) throw new \RuntimeException('fixture failure');
    return $GLOBALS['options']['pressure'];
}
function pmssRunSnapshotLogTask($script, $env, $path, $callback) {
    if ($GLOBALS['options']['logFailure'] && $env === 'PMSS_DYNAMIC_IOPS_LOG') return 1;
    [$rc, $bytes] = \pmssTestingMemoryStreamCapture($callback);
    $GLOBALS['logs'][$env][] = json_decode($bytes, true); return $rc;
}
PHP;
        $options += ['mode' => 'enforce', 'md' => false, 'capacity' => 500.0, 'logFailure' => false,
            'pressure' => ['blend' => 15.0, 'iowait_blend' => 80.0], 'settings' => [],
            'source' => ['quota' => 1000, 'IOWeight' => 100, 'IOReadIOPS' => '/home:1000000', 'IOWriteIOPS' => '/home:90']];
        $script .= '$GLOBALS["options"] = '.var_export($options, true).';';
        $script .= '$GLOBALS["policy"] = ["cgroup" => ["dynamicIops" => $GLOBALS["options"]["settings"] + ["mode" => $GLOBALS["options"]["mode"]]]];';
        $script .= '$GLOBALS["policy"]["cgroup"]["bandwidthEnforce"] = true;';
        $script .= '$GLOBALS["writes"] = $GLOBALS["logs"] = $GLOBALS["stateWrites"] = $GLOBALS["messages"] = [];';
        $kernel = $options['kernel'] ?? [
            '/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.throttle.read_iops_device' => '8:0 123',
            '/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.throttle.write_iops_device' => '8:0 90'];
        $script .= '$GLOBALS["kernel"] = '.var_export($kernel, true).';';
        // Libraries execute in a namespace so every OS interaction above is intercepted.
        foreach (['directApply.php', 'directBandwidth.php', 'readLimitStatus.php', 'dynamicIopsPolicy.php', 'dynamicIopsAllocation.php',
            'dynamicIopsContention.php', 'dynamicIopsProbe.php', 'dynamicIopsShadow.php'] as $file) {
            $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/cgroup/'.$file, 'DynamicIopsEnforceFixture');
        }
        $path = $this->pmssRepoPath('scripts/cron/cgroupIopsLimitApply.php');
        $cron = (string) file_get_contents($path);
        $cron = substr($cron, strpos($cron, '<?php') + 5);
        $cron = str_replace(['declare(strict_types=1);', '__DIR__', '__FILE__'],
            ['', var_export(dirname($path), true), var_export($path, true)], $cron);
        $script .= '$argv = '.var_export(array_merge(['fixture.php'], $args), true).';';
        $script .= 'eval('.var_export('namespace DynamicIopsEnforceFixture; use \\Throwable;'.$cron, true).');';
        return $this->pmssRunInlinePhpJson($script, ['PMSS_DRY_RUN' => $options['envDryRun'] ?? '0']);
    }
}
