<?php
/** Exercise the kernel module allowlist registry entry through the update dispatcher. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/KernelHardeningTestCase.php';
require_once __DIR__.'/../fixtures/KernelHardeningFixtureTrait.php';
require_once dirname(__DIR__, 2).'/update/kernelHardening.php';

class KernelHardeningAllowlistTest extends KernelHardeningTestCase
{
    use KernelHardeningFixtureTrait;

    /** A fixture host with a template, a runner that answers the helper self-check with $selftestRc, and what the run did. */
    private function apply(string $dir, array $env, int $selftestRc = 0): array
    {
        $logs = $calls = [];
        $runner = function (string $description, string $command) use (&$calls, $selftestRc): int {
            $calls[] = [$description, $command];
            return strpos($command, '--selftest') !== false ? $selftestRc : 0;
        };
        $this->pmssWithEnv($env, function () use (&$logs, $runner): void {
            \pmssApplyKernelHardening($this->pmssMakeArrayLogger($logs), $runner);
        });
        return [$logs, $calls];
    }

    private function env(string $dir, string $lsmod = "Module Size Used by\next4 100 1\n", string $template = "# fixture list\next4\nwireguard\n"): array
    {
        $this->pmssWriteFile($dir.'/config/template.kernel-modules.allow', $template);
        $this->pmssWriteFile($dir.'/proc/modprobe', "/sbin/modprobe\n");
        return $this->kernelHardeningEnv($dir, $lsmod);
    }

    public function testAppliedRunRendersTheListProvesTheHelperThenRoutesRequestsThroughIt(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kmod-apply-');
        $env = $this->env($dir);
        list($logs, $calls) = $this->apply($dir, $env);
        $this->assertSame("# fixture list\next4\nwireguard\n", file_get_contents($env['PMSS_KMOD_ALLOW_PATH']));
        $wrapper = $env['PMSS_KMOD_WRAPPER_PATH'];
        $this->assertSame("# PMSS: route kernel module requests through the allowlist helper (ADR 0391)\nkernel.modprobe = ".$wrapper."\n", file_get_contents($env['PMSS_KMOD_SYSCTL_PATH']));
        $steps = array_map(static function (array $call): string { return $call[1]; }, array_slice($calls, -2));
        $this->assertSame([escapeshellarg($wrapper).' --selftest', 'sysctl -w '.escapeshellarg('kernel.modprobe='.$wrapper)], $steps, 'the helper is proven first, then switched on');
        $this->pmssAssertMessagesContain($logs, '[INFO] Module allowlist active: kernel.modprobe '.$wrapper);
    }

    public function testSecondRunIsIdempotentAndDoesNotSwitchTwice(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kmod-idem-');
        $env = $this->env($dir);
        $this->apply($dir, $env);
        $this->pmssWriteFile($env['PMSS_KMOD_PROC_PATH'], $env['PMSS_KMOD_WRAPPER_PATH']."\n");
        list($logs, $calls) = $this->apply($dir, $env);
        $this->pmssAssertMessagesContain($logs, '[SKIP] Kernel module allowlist list already up to date');
        $this->assertSame([], array_values(array_filter($calls, static function (array $call): bool { return strpos($call[1], 'sysctl -w') !== false; })));
    }

    public function testHelperThatFailsItsSelfCheckNeverStaysActive(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kmod-bad-');
        $env = $this->env($dir);
        $this->pmssWriteFile($env['PMSS_KMOD_SYSCTL_PATH'], "stale\n");
        $this->pmssWriteFile($env['PMSS_KMOD_PROC_PATH'], $env['PMSS_KMOD_WRAPPER_PATH']."\n");
        list($logs, $calls) = $this->apply($dir, $env, 1);
        $this->assertFalse(is_file($env['PMSS_KMOD_SYSCTL_PATH']), 'the boot-time switch is removed');
        $this->assertSame('sysctl -w '.escapeshellarg('kernel.modprobe=/sbin/modprobe'), end($calls)[1], 'and the running kernel goes back to the stock helper');
        $this->pmssAssertMessagesContain($logs, 'helper failed its self-check');
    }

    public function testFailedSelfCheckOnAStockHostChangesNothingElse(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kmod-bad2-');
        $env = $this->env($dir);
        list($logs, $calls) = $this->apply($dir, $env, 1);
        $this->assertFalse(is_file($env['PMSS_KMOD_SYSCTL_PATH']));
        $this->assertSame(0, count(array_filter($calls, static function (array $call): bool { return strpos($call[1], 'sysctl -w') !== false; })));
    }

    public function testBondedHostKeepsBondingAndTheDirtyWrapBlockStepsAside(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kmod-bond-');
        $this->pmssWriteFile($dir.'/host/etc/network/interfaces', "iface bond0 inet manual\n bond-slaves eth0\n");
        $env = $this->env($dir);
        list($logs) = $this->apply($dir, $env);
        $list = (string) file_get_contents($env['PMSS_KMOD_ALLOW_PATH']);
        $this->assertStringContainsString("\n+bonding\n", $list);
        $this->assertStringContainsString('bond declared in', $list);
        $this->assertFalse(is_file($env['PMSS_DIRTYWRAP_MODPROBE_PATH']), 'the alias block does not undo the list');
        $this->pmssAssertMessagesContain($logs, 'bonding allowed (bond declared in');
    }

    public function testLocalGrantOfBondingOrTlsMakesTheDirtyWrapBlockStepAsideOnlyWhenTheFileIsSafe(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kmod-grant-');
        $env = $this->env($dir);
        $local = $env['PMSS_KMOD_ALLOW_PATH'].'.local';
        $this->pmssWriteFile($local, "+tls\n");
        chmod($local, 0666);
        $this->apply($dir, $env);
        $this->assertTrue(is_file($env['PMSS_DIRTYWRAP_MODPROBE_PATH']), 'an unsafe local file grants nothing');
        chmod($local, 0644);
        list($logs) = $this->apply($dir, $env);
        $this->assertFalse(is_file($env['PMSS_DIRTYWRAP_MODPROBE_PATH']), 'the stale block is removed');
        $this->pmssAssertMessagesContain($logs, 'Dirty Wrap skipped: tls is allowed in '.$local);
    }

    public function testDryRunWritesNothingButStillAudits(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kmod-dry-');
        $env = $this->env($dir, "Module Size Used by\ntls 100 0\n");
        $env['PMSS_DRY_RUN'] = '1';
        $this->pmssWriteFile($env['PMSS_KMOD_ALLOW_PATH'], "ext4\n");
        chmod($env['PMSS_KMOD_ALLOW_PATH'], 0644);
        list($logs, $calls) = $this->apply($dir, $env);
        $this->assertSame([], $calls);
        $this->assertSame("ext4\n", file_get_contents($env['PMSS_KMOD_ALLOW_PATH']));
        $this->assertFalse(is_file($env['PMSS_KMOD_SYSCTL_PATH']));
        $this->pmssAssertMessagesContain($logs, '[DRY-RUN] Kernel module allowlist: skipping all mutations');
        $this->pmssAssertMessagesContain($logs, 'loaded modules are not on the list');
    }

    public function testAuditNamesLoadedModulesTheListWouldRefuse(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kmod-audit-');
        $env = $this->env($dir, "Module Size Used by\next4 1 1\nsctp 1 0\nXT_odd-name 1 0\n");
        list($logs) = $this->apply($dir, $env);
        $line = implode("\n", array_filter($logs, static function (string $m): bool { return strpos($m, 'not on the list') !== false; }));
        $this->assertStringContainsString('sctp', $line);
        $this->assertStringNotContainsString('ext4', $line);
    }

    public function testMissingTemplateLeavesTheHostAsItIs(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kmod-notpl-');
        $env = $this->kernelHardeningEnv($dir);
        list($logs, $calls) = $this->apply($dir, $env);
        $this->assertFalse(is_file($env['PMSS_KMOD_ALLOW_PATH']));
        $this->assertFalse(is_file($env['PMSS_KMOD_SYSCTL_PATH']));
        $this->pmssAssertMessagesContain($logs, 'template missing or empty');
    }
}
