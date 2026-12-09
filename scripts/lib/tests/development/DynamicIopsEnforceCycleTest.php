<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/DynamicIopsEnforceFixture.php';

/** Exercise enforced caps through the actual cron and writer without real sysfs. */
class DynamicIopsEnforceCycleTest extends TestCase
{
    use DynamicIopsEnforceFixture;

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

    public function testMdAndPlainHostsReachGuardedWriterAndPrivateAudit(): void
    {
        foreach ([false, true] as $md) {
            $row = $this->enforceCycle(['md' => $md]);
            $this->assertSame(1, count($row['writes']));
            $this->assertSame('8:0 1900', $row['writes'][0][1]);
            $cycle = $row['logs']['PMSS_DYNAMIC_IOPS_LOG'][0];
            $this->pmssAssertArraySubsetSame(['mode' => 'enforce', 'md_enforcement_excluded' => false,
                'read_action' => 'apply', 'read_caps' => ['fixture' => 1900]], $cycle);
            $audit = $row['logs']['PMSS_CGROUP_APPLY_LOG'][0];
            $this->pmssAssertArraySubsetSame(['source' => 'dynamic-iops', 'old' => 123,
                'new' => 1900, 'control' => 'read_iops'], $audit);
        }
    }

    public function testFallbackKeepsKernelReadCapsAndContinuesLegacyWriteCaps(): void
    {
        foreach ([['capacity' => null], ['capacity' => 0.0], ['capacity' => PHP_FLOAT_MAX],
            ['badConfig' => true], ['media' => 'ssd', 'pressure' => ['blend' => null]],
            ['source' => ['quota' => null, 'IOReadIOPS' => '/home:1000000', 'IOWriteIOPS' => '/home:60']]] as $options) {
            $row = $this->enforceCycle($options);
            $readPath = '/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.throttle.read_iops_device';
            $this->assertSame('8:0 123', $row['kernel'][$readPath]);
            foreach ($row['writes'] as $write) $this->assertStringContainsString('write_iops_device', $write[0]);
            $cycle = $row['logs']['PMSS_DYNAMIC_IOPS_LOG'][0];
            $this->pmssAssertArraySubsetSame(['read_action' => 'keep-kernel', 'read_caps' => null], $cycle);
            $this->pmssAssertMessagesContain($row['messages'], 'read_action=keep-kernel fallback=');
        }
    }

    public function testInvalidPolicyOrFailedLogCannotReleaseReadCaps(): void
    {
        foreach ([['settings' => ['quotaExponent' => 0.7]], ['settings' => ['curbMaxCut' => 2]],
            ['logFailure' => true], ['throw' => true]] as $options) {
            $row = $this->enforceCycle($options);
            $this->assertSame([], $row['writes']);
            $this->pmssAssertMessagesContain($row['messages'], 'keeping kernel read caps');
            $this->assertStringContainsString('errors=1', end($row['messages']));
        }
    }

    public function testDryRunFlagAndEnvironmentWriteNeitherCapsNorLogs(): void
    {
        foreach ([[[], ['--dry-run']], [['envDryRun' => '1'], []]] as [$options, $args]) {
            $row = $this->enforceCycle($options, $args);
            $this->pmssAssertArraySubsetSame(['writes' => [], 'logs' => []], $row);
            $this->assertStringContainsString('8:0 1900', $row['output']);
        }
    }

    public function testOffRestoresLegacyValueAndAuditSource(): void
    {
        $enforced = $this->enforceCycle();
        $rolledBack = $this->enforceCycle(['mode' => 'off', 'kernel' => $enforced['kernel']]);
        $this->assertSame(1, count($rolledBack['writes']));
        $this->assertSame('8:0 1000000', $rolledBack['writes'][0][1]);
        $this->assertSame('cgroupIopsLimitApply.php', $rolledBack['logs']['PMSS_CGROUP_APPLY_LOG'][0]['source']);
        $this->assertFalse(isset($rolledBack['logs']['PMSS_DYNAMIC_IOPS_LOG']));
    }

    public function testOffClearsDynamicCapWhereNoLegacyCapApplies(): void
    {
        $source = ['quota' => 1000, 'IOWeight' => 100, 'IOWriteIOPS' => '/home:90'];
        $enforced = $this->enforceCycle(['md' => true, 'source' => $source]);
        $readPath = '/sys/fs/cgroup/blkio/user.slice/user-1001.slice/blkio.throttle.read_iops_device';
        $this->assertSame('8:0 1900', $enforced['kernel'][$readPath]);
        $off = $this->enforceCycle(['md' => true, 'source' => $source, 'mode' => 'off', 'kernel' => $enforced['kernel']]);
        $this->assertSame([[$readPath, '8:0 0']], $off['writes']);
        $audit = $off['logs']['PMSS_CGROUP_APPLY_LOG'][0];
        $this->pmssAssertArraySubsetSame(['source' => 'dynamic-iops-off', 'old' => 1900, 'new' => 0], $audit);
        $again = $this->enforceCycle(['md' => true, 'source' => $source, 'mode' => 'off', 'kernel' => [$readPath => '']]);
        $this->assertSame([], $again['writes']);
    }

    public function testRemovedShadowModeEnforces(): void
    {
        $row = $this->enforceCycle(['mode' => 'shadow']);
        $this->assertSame('8:0 1900', $row['writes'][0][1]);
        $this->assertSame('enforce', $row['logs']['PMSS_DYNAMIC_IOPS_LOG'][0]['mode']);
    }

    public function testRepeatedEnforcementIsIdempotent(): void
    {
        $first = $this->enforceCycle();
        $next = $this->enforceCycle(['kernel' => $first['kernel']]);
        $this->assertSame([], $next['writes']);
        $this->assertFalse(isset($next['logs']['PMSS_CGROUP_APPLY_LOG']));
        $this->assertSame(1, count($next['logs']['PMSS_DYNAMIC_IOPS_LOG']));
    }
}
