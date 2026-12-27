<?php
/** Check installed-tree TLS alias drift during applied, skipped and dry runs. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/KernelHardeningTestCase.php';
require_once __DIR__.'/../fixtures/KernelHardeningFixtureTrait.php';
require_once dirname(__DIR__, 2).'/update/kernelHardening.php';

class KernelHardeningTlsDriftTest extends KernelHardeningTestCase
{
    use KernelHardeningFixtureTrait;

    public function testExistingMitigationsRetainTheirInstallRules(): void
    {
        $expected = [
            'copyfail' => "install algif_aead /bin/false\n",
            'dirtyfrag' => "install esp4 /bin/false\ninstall esp6 /bin/false\ninstall rxrpc /bin/false\ninstall ipcomp /bin/false\ninstall ipcomp6 /bin/false\ninstall xfrm_user /bin/false\ninstall espintcp /bin/false\ninstall esp4_offload /bin/false\ninstall esp6_offload /bin/false\ninstall xfrm_interface /bin/false\n",
        ];
        foreach ($expected as $name => $rules) {
            $body = \pmssModprobeBlacklistBody(\PMSS_KERNEL_HARDENING[$name]);
            $this->assertSame($rules, preg_replace('/^#.*\n/m', '', $body));
        }
    }

    public function testDriftWarnsForEveryTreeEvenWhenSkippedOrDry(): void
    {
        foreach (['apply', 'skip', 'dry'] as $mode) {
            $dir = $this->pmssMakeTempDir('pmss-tls-drift-');
            foreach (['6.1-fixture' => '.xz', '7.3-fixture' => '.zst', 'plain-fixture' => ''] as $release => $suffix) {
                $tree = $dir.'/host/lib/modules/'.$release;
                $this->pmssWriteFile($tree.'/modules.dep', 'kernel/drivers/net/bonding/bonding.ko'.$suffix.': kernel/net/tls/tls.ko'.$suffix."\n"
                    .'kernel/drivers/net/fixture-card.ko'.$suffix.': kernel/net/tls/tls.ko'.$suffix."\n"
                    ."kernel/drivers/net/unrelated.ko: kernel/net/notls/notls.ko\n");
                $this->pmssWriteFile($tree.'/modules.alias', "alias rtnl-link-bond bonding\nalias tcp-ulp-tls tls\n"
                    ."alias tls tls\nalias fixture-extra fixture_card\nalias fixture-unrelated unrelated\n"
                    ."alias pci:fixture fixture-card\nalias usb:fixture fixture-card\nalias auxiliary:fixture fixture-card\n"
                    ."alias of:fixture fixture-card\nalias acpi:fixture fixture-card\nalias platform:fixture fixture-card\n"
                    ."alias vfio_pci:v000015B3d0000101Esv*sd*bc*sc*i* fixture-card\n");
            }
            if ($mode === 'skip') $this->pmssWriteFile($dir.'/host/run/systemd/network/bond.netdev', "Kind=bond\n");
            $env = $this->kernelHardeningEnv($dir);
            $env['PMSS_DRY_RUN'] = $mode === 'dry' ? '1' : '0';
            $logs = $calls = [];
            $this->pmssRunKernelHardeningWithCalls('pmssApplyKernelHardening', $env, $logs, $calls);
            $warnings = array_values(array_filter($logs, static function ($line): bool {
                return strpos($line, '[WARN] Dirty Wrap unblocked alias') === 0;
            }));
            $this->assertSame(3, count($warnings));
            foreach ($warnings as $warning) {
                $this->assertStringContainsString('fixture-extra for fixture_card', $warning);
                $this->assertStringContainsString('7.3.9', $warning);
            }
            $this->pmssAssertMessagesContain($logs, 'tls dependents', 'dependent modules must be listed');
            $this->pmssAssertMessagesContain($logs, 'bonding aliases: rtnl-link-bond', 'reviewed aliases must be listed');
            $this->assertSame($mode === 'dry' ? 0 : ($mode === 'skip' ? 2 : 3), count($calls));
        }
    }

    public function testMissingAliasMetadataWarnsAndMissingTreesStayOptional(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-tls-metadata-');
        $this->pmssWriteFile($dir.'/host/lib/modules/fixture/modules.dep', "kernel/net/tls/tls.ko:\n");
        $env = $this->kernelHardeningEnv($dir);
        $logs = [];
        $this->pmssRunKernelHardeningNoop('pmssApplyKernelHardening', $env, $logs);
        $this->pmssAssertMessagesContain($logs, 'unreadable module metadata', 'incomplete trees must warn');
        $this->assertTrue(is_file($env['PMSS_DIRTYWRAP_MODPROBE_PATH']));
    }
}
