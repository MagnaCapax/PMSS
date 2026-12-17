<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/KernelHardeningTestCase.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';
require_once dirname(__DIR__, 2).'/update/kernelHardening.php';

class KernelHardeningAlgifAeadTest extends KernelHardeningTestCase
{
    use UpdateStep2FlowTrait;

    public function testWritesBlacklistAndRunsUnloadStep(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-algif-write-');
        $logs = [];
        $calls = [];

        $this->pmssRunKernelHardeningWithCalls('\pmssEnsureAlgifAeadBlacklist', $this->algifEnv($dir), $logs, $calls);

        $this->assertEquals(\pmssAlgifAeadBlacklistBody(), file_get_contents($dir.'/modprobe.d/pmss-algif-blacklist.conf'));
        $this->pmssAssertMessagesContain($logs, 'Updated '.$dir.'/modprobe.d/pmss-algif-blacklist.conf', 'expected blacklist update log');
        $this->assertEquals('Unloading Copy Fail algif_aead kernel module', $calls[0][0]);
    }

    public function testKeepsUnloadAttemptWhenBlacklistIsAlreadyCurrent(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-algif-skip-');
        $this->pmssWriteFile($dir.'/modprobe.d/pmss-algif-blacklist.conf', \pmssAlgifAeadBlacklistBody());
        $logs = [];
        $calls = [];

        $this->pmssRunKernelHardeningWithCalls('\pmssEnsureAlgifAeadBlacklist', $this->algifEnv($dir), $logs, $calls);

        $this->pmssAssertMessagesContain($logs, 'Copy Fail algif_aead blacklist already up to date', 'expected idempotent skip log');
        $this->assertEquals(1, count($calls));
    }

    public function testSkipsAllMutationsInDryRun(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-algif-dry-run-');
        $logs = [];
        $calls = [];
        $env = $this->algifEnv($dir);
        $env['PMSS_DRY_RUN'] = '1';

        $this->pmssRunKernelHardeningWithCalls('\pmssEnsureAlgifAeadBlacklist', $env, $logs, $calls);

        $this->pmssAssertMessagesContain($logs, 'Copy Fail algif_aead blacklist: skipping all mutations', 'expected dry-run skip log');
        $this->assertTrue(!is_file($dir.'/modprobe.d/pmss-algif-blacklist.conf'), 'expected dry-run to skip file creation');
        $this->assertEquals([], $calls);
    }

    public function testWarnsWhenKernelBuildsAlgifAeadIn(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-algif-built-in-');
        $logs = [];
        $env = $this->algifEnv($dir, "CONFIG_CRYPTO_USER_API_AEAD=y\n");

        [, $stdout] = $this->pmssCaptureStdout(function () use ($env, &$logs): void {
            $this->pmssRunKernelHardeningNoop('\pmssEnsureAlgifAeadBlacklist', $env, $logs);
        });

        $this->pmssAssertMessagesContain($logs, 'algif_aead is built into this kernel', 'expected built-in warning via custom logger');
        $this->assertStringContainsString(\pmssAlgifAeadBuiltInKernelWarning(), $stdout, 'expected pmssLogStatus warning');
    }

    public function testDispatcherSkipsCurrentBlacklistsForEveryRegistryEntry(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kernel-hardening-skip-');
        foreach ($this->dispatcherCases($dir) as $case) {
            $this->pmssWriteFile($case['path'], $case['body']);
        }

        $logs = [];
        $calls = [];
        $this->pmssRunKernelHardeningWithCalls(
            '\pmssApplyKernelHardening',
            $this->dispatcherEnv($dir, "Module                  Size  Used by\n", "CONFIG_CRYPTO_USER_API_AEAD=m\n"),
            $logs,
            $calls
        );

        foreach ($this->dispatcherCases($dir) as $case) {
            $this->pmssAssertMessagesContain($logs, $case['skip'], 'expected skip log for '.$case['name']);
        }
        $this->assertEquals([
            'Unloading Copy Fail algif_aead kernel module',
            'Unloading Dirty Frag modules (esp4_offload esp6_offload xfrm_interface esp4 esp6 rxrpc ipcomp ipcomp6 espintcp)',
        ], array_column($calls, 0));
    }

    public function testBuiltInKernelDetectionFollowsRegistryFieldForEveryEntry(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-kernel-hardening-built-in-');
        $env = $this->dispatcherEnv($dir, "Module                  Size  Used by\n", "CONFIG_CRYPTO_USER_API_AEAD=y\n");
        $builtIn = [];

        $this->pmssWithEnv($env, function () use (&$builtIn): void {
            foreach (\PMSS_KERNEL_HARDENING as $name => $spec) {
                $builtIn[$name] = \pmssKernelHardeningBuiltIn($spec);
            }
        });

        $this->assertTrue($builtIn['copyfail'], 'expected copyfail builtin probe to match configured kconfig');
        $this->assertFalse($builtIn['dirtyfrag'], 'expected dirtyfrag builtin probe to read its own kernel config (loadable here), not the copyfail one');

        $logs = [];
        [, $stdout] = $this->pmssCaptureStdout(function () use ($env, &$logs): void {
            $this->pmssRunKernelHardeningNoop('\pmssApplyKernelHardening', $env, $logs);
        });

        $this->pmssAssertMessagesContain($logs, 'algif_aead is built into this kernel', 'expected copyfail built-in warning');
        $this->assertFalse($this->pmssMessagesContain($logs, 'Dirty Frag is built into this kernel'), 'dirtyfrag has no builtin probe');
        $this->assertStringContainsString(\pmssAlgifAeadBuiltInKernelWarning(), $stdout, 'expected pmssLogStatus warning');
    }

    /** The update runs the kernel hardening registry once, through its dispatcher, after the kernel pin: the Copy Fail and Dirty Frag mitigations are not separate steps. */
    public function testUpdateStep2UsesKernelHardeningDispatcher(): void
    {
        $steps = $this->pmssUpdateStep2Steps();
        $hardening = array_keys(array_filter($steps, static function (string $step): bool { return strpos($step, 'pmssApplyKernelHardening') !== false; }));
        $this->assertSame(1, count($hardening), 'update-step2 must call the registry dispatcher once');
        $this->assertSame('Applying kernel module hardening|pmssApplyKernelHardening', $steps[$hardening[0]]);
        $this->assertSame('Applying legacy sysctl baseline|pmssEnsureLegacySysctlBaseline', $steps[$hardening[0] - 1]);
        $this->assertSame('Stripping ssh-keysign SUID|pmssEnsureSshKeysignSuidStrip', $steps[$hardening[0] + 1]);
        foreach ($steps as $step) {
            $this->assertTrue(strpos($step, 'pmssEnsureAlgifAeadBlacklist') === false && strpos($step, 'pmssEnsureDirtyFragBlacklist') === false,
                'copyfail and dirtyfrag must be registered through PMSS_KERNEL_HARDENING, not as steps: '.$step);
        }
    }

    /**
     * @return array<string, string>
     */
    private function algifEnv(string $dir, ?string $kernelConfig = null): array
    {
        $env = [
            'PMSS_ALGIF_MODPROBE_PATH' => $dir.'/modprobe.d/pmss-algif-blacklist.conf',
        ];
        if ($kernelConfig !== null) {
            $env['PMSS_ALGIF_KERNEL_CONFIG_PATH'] = $this->pmssWriteTempFile('algif-kernel-config', $kernelConfig);
        }

        return $env;
    }

    /**
     * @return array<string, array{name:string,path:string,body:string,skip:string}>
     */
    private function dispatcherCases(string $dir): array
    {
        return [
            'copyfail' => [
                'name' => 'copyfail',
                'path' => $dir.'/modprobe.d/pmss-algif-blacklist.conf',
                'body' => \pmssAlgifAeadBlacklistBody(),
                'skip' => 'Copy Fail algif_aead blacklist already up to date',
            ],
            'dirtyfrag' => [
                'name' => 'dirtyfrag',
                'path' => $dir.'/modprobe.d/dirtyfrag.conf',
                'body' => \pmssDirtyFragBlacklistBody(),
                'skip' => 'Dirty Frag blacklist already up to date',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function dispatcherEnv(string $dir, string $lsmodOutput, string $kernelConfig): array
    {
        return [
            'PMSS_ALGIF_MODPROBE_PATH' => $dir.'/modprobe.d/pmss-algif-blacklist.conf',
            'PMSS_ALGIF_KERNEL_CONFIG_PATH' => $this->pmssWriteTempFile('algif-kernel-config', $kernelConfig),
            'PMSS_DIRTYFRAG_MODPROBE_PATH' => $dir.'/modprobe.d/dirtyfrag.conf',
            'PMSS_DIRTYFRAG_FLAG_PATH' => $dir.'/runtime/dirtyfrag-modules-loaded',
            'PMSS_DIRTYFRAG_KERNEL_CONFIG_PATH' => $this->pmssWriteTempFile('dirtyfrag-kernel-config', "CONFIG_INET_ESP=m\n"),
            'PMSS_LSMOD_OUTPUT_PATH' => $this->pmssWriteTempFile('lsmod', $lsmodOutput),
        ];
    }

}
