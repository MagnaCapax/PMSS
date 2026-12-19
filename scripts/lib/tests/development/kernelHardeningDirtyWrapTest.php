<?php
/** Exercise guarded kernel TLS alias hardening through the registry dispatcher. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/KernelHardeningTestCase.php';
require_once __DIR__.'/../fixtures/KernelHardeningFixtureTrait.php';
require_once dirname(__DIR__, 2).'/update/kernelHardening.php';

class KernelHardeningDirtyWrapTest extends KernelHardeningTestCase
{
    use KernelHardeningFixtureTrait;

    public function testEmptyBondAndLoadedBondingDoNotSkipAliasBlock(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-dirtywrap-');
        $this->pmssWriteFile($dir.'/host/sys/class/net/bond0/bonding/slaves', "\n");
        $env = $this->kernelHardeningEnv($dir, "Module Size Used by\nbonding 100 0\n");
        $logs = $calls = [];
        $this->pmssRunKernelHardeningWithCalls('pmssApplyKernelHardening', $env, $logs, $calls);
        $body = file_get_contents($env['PMSS_DIRTYWRAP_MODPROBE_PATH']);
        $this->assertStringContainsString("alias rtnl-link-bond off\nalias tcp-ulp-tls off\n", $body);
        $this->assertFalse(strpos($body, 'install ') !== false);
        $this->assertStringContainsString('delete this file or load bonding by name', $body);
        $this->assertStringContainsString('6.1.195-1', $body);
        $this->assertStringContainsString('7.3.9', $body);
        $this->assertStringContainsString('modprobe -r bonding tls', $calls[2][1]);
        $this->pmssAssertMessagesContain($logs, 'bonding(use=0)', 'loaded bonding must be reported, not used as a skip');
        $this->assertFalse(is_file($env['PMSS_DIRTYWRAP_FLAG_PATH']));
        $calls = [];
        $this->pmssRunKernelHardeningWithCalls('pmssApplyKernelHardening', $env, $logs, $calls);
        $this->assertSame($body, file_get_contents($env['PMSS_DIRTYWRAP_MODPROBE_PATH']));
        $this->assertSame(3, count($calls), 'idempotent files retain eviction attempts');
    }

    public function testBondSurfacesSkipBeforeWritesUnloadAndFlagAndRemoveStaleBlock(): void
    {
        $cases = [
            ['sys/class/net/bond0/bonding/slaves' => "eth0\n"],
            ['etc/network/interfaces' => "iface bond0 inet manual\n bond-slaves eth0\n"],
            ['etc/network/interfaces' => "source /etc/network/interfaces.d/*\n", 'etc/network/interfaces.d/bond' => "type bond\n"],
            ['etc/network/interfaces' => "source-directory interfaces.d\n", 'etc/network/interfaces.d/bond' => "bond-mode 802.3ad\n"],
            ['etc/systemd/network/bond.netdev' => "[NetDev]\nKind=bond\n"],
            ['run/systemd/network/bond.netdev' => "[NetDev]\nKind=bond\n"],
            ['etc/netplan/10-bond.yaml' => "network:\n  bonds:\n    bond0: {}\n"],
            ['etc/NetworkManager/system-connections/bond.nmconnection' => "[connection]\ntype=bond\n"],
        ];
        foreach ($cases as $files) {
            $dir = $this->pmssMakeTempDir('pmss-dirtywrap-bond-');
            foreach ($files as $path => $body) $this->pmssWriteFile($dir.'/host/'.$path, $body);
            $env = $this->kernelHardeningEnv($dir, "Module Size Used by\ntls 100 1\n");
            $this->pmssWriteFile($env['PMSS_DIRTYWRAP_MODPROBE_PATH'], 'stale block');
            $logs = $calls = [];
            $this->pmssRunKernelHardeningWithCalls('pmssApplyKernelHardening', $env, $logs, $calls);
            $this->assertFalse(is_file($env['PMSS_DIRTYWRAP_MODPROBE_PATH']));
            $this->assertFalse(is_file($env['PMSS_DIRTYWRAP_FLAG_PATH']));
            $this->assertSame(2, count($calls), 'existing mitigations still run; Dirty Wrap does not unload');
            $this->pmssAssertMessagesContain($logs, 'Dirty Wrap skipped: bond', 'bond use must skip');
            $this->pmssAssertMessagesContain($logs, '6.1.195-1', 'skip must identify the kernel remedy');
        }
    }

    public function testExistingUnreadableDirectoriesAndFilesSkip(): void
    {
        foreach (['sys/class/net', 'etc/network', 'etc/systemd/network', 'run/systemd/network', 'etc/netplan',
            'etc/NetworkManager/system-connections', 'etc/network/interfaces.d', 'etc/network/interfaces'] as $surface) {
            $dir = $this->pmssMakeTempDir('pmss-dirtywrap-unreadable-');
            $path = $dir.'/host/'.$surface;
            if ($surface === 'etc/network/interfaces') $this->pmssWriteFile($path, '');
            else $this->pmssEnsureDir($path);
            if ($surface === 'etc/network/interfaces.d') $this->pmssWriteFile($dir.'/host/etc/network/interfaces', "source /etc/network/interfaces.d/*\n");
            chmod($path, 0000);
            $env = $this->kernelHardeningEnv($dir);
            $logs = $calls = [];
            try {
                $this->pmssRunKernelHardeningWithCalls('pmssApplyKernelHardening', $env, $logs, $calls);
                $this->assertFalse(is_file($env['PMSS_DIRTYWRAP_MODPROBE_PATH']));
                $this->assertSame(2, count($calls));
                $this->pmssAssertMessagesContain($logs, 'unreadable bond surface', 'uncertain state must skip');
            } finally { chmod($path, 0755); }
        }
    }

    public function testUnrelatedConfigurationAndCyclicSourcesDoNotSkip(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-dirtywrap-unrelated-');
        $this->pmssWriteFile($dir.'/host/etc/network/interfaces', "# bond-slaves eth0\nsource interfaces.d/*\n");
        $this->pmssWriteFile($dir.'/host/etc/network/interfaces.d/loop', "source ../interfaces\ntype bridge\n");
        $this->pmssWriteFile($dir.'/host/etc/systemd/network/bridge.netdev', "# Kind=bond\nKind=bridge\n");
        $this->pmssWriteFile($dir.'/host/etc/netplan/10-ethernet.yaml', "network:\n  ethernets: {}\n  # bonds: {}\n");
        $this->pmssWriteFile($dir.'/host/etc/NetworkManager/system-connections/ethernet', "type=ethernet\n");
        $env = $this->kernelHardeningEnv($dir);
        $logs = $calls = [];
        $this->pmssRunKernelHardeningWithCalls('pmssApplyKernelHardening', $env, $logs, $calls);
        $this->assertTrue(is_file($env['PMSS_DIRTYWRAP_MODPROBE_PATH']));
        $this->assertSame(3, count($calls));
    }

    public function testDryRunPreservesStaleBlockAndFlagsEvenWhenBonded(): void
    {
        foreach ([false, true] as $bonded) {
            $dir = $this->pmssMakeTempDir('pmss-dirtywrap-dry-');
            if ($bonded) $this->pmssWriteFile($dir.'/host/sys/class/net/bond0/bonding/slaves', "eth0\n");
            $env = $this->kernelHardeningEnv($dir);
            $env['PMSS_DRY_RUN'] = '1';
            $this->pmssWriteFile($env['PMSS_DIRTYWRAP_MODPROBE_PATH'], 'stale');
            $this->pmssWriteFile($env['PMSS_DIRTYWRAP_FLAG_PATH'], 'flag');
            $logs = $calls = [];
            $this->pmssRunKernelHardeningWithCalls('pmssApplyKernelHardening', $env, $logs, $calls);
            $this->assertSame([], $calls);
            $this->assertSame('stale', file_get_contents($env['PMSS_DIRTYWRAP_MODPROBE_PATH']));
            $this->assertSame('flag', file_get_contents($env['PMSS_DIRTYWRAP_FLAG_PATH']));
            $this->pmssAssertMessagesContain($logs, '[DRY-RUN] Dirty Wrap', 'dry run must log no mutation');
        }
    }

    public function testPinnedTlsAndBuiltInTlsWarnWithFixedKernelRemedy(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-dirtywrap-loaded-');
        $env = $this->kernelHardeningEnv($dir, "Module Size Used by\ntls 100 1\nbonding 100 2\n");
        $logs = $calls = [];
        $this->pmssRunKernelHardeningWithCalls('pmssApplyKernelHardening', $env, $logs, $calls);
        $this->assertSame("tls\t1\nbonding\t2\n", file_get_contents($env['PMSS_DIRTYWRAP_FLAG_PATH']));
        $this->pmssAssertMessagesContain($logs, 'tls(use=1), bonding(use=2) Install a fixed kernel', 'residual loads need remediation');
        $this->pmssWriteFile($env['PMSS_LSMOD_OUTPUT_PATH'], "Module Size Used by\n");
        $this->pmssWriteFile($env['PMSS_DIRTYWRAP_KERNEL_CONFIG_PATH'], "CONFIG_TLS=y\n");
        $logs = [];
        $this->pmssCaptureStdout(function () use ($env, &$logs): void {
            $this->pmssRunKernelHardeningNoop('pmssApplyKernelHardening', $env, $logs);
        });
        $this->assertFalse(is_file($env['PMSS_DIRTYWRAP_FLAG_PATH']));
        $this->pmssAssertMessagesContain($logs, 'tls is built into this kernel', 'built-in TLS cannot be blocked');
        $this->pmssAssertMessagesContain($logs, '7.3.9', 'built-in warning must name the remedy');
    }
}
