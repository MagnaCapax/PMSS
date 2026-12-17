<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/systemPrep.php';

final class SysctlProfileSnapshotTest extends TestCase
{
    public function testMemorySettingsKeepBoundaryAndPrecedenceSnapshots(): void
    {
        $keys = ['vm.swappiness', 'vm.vfs_cache_pressure', 'vm.min_free_kbytes', 'vm.dirty_ratio', 'vm.dirty_background_ratio'];
        $slow = ['10', '50', '2097152', '20', '5'];
        $cases = [
            'no profile: no swap, smallest RAM, kernel-like swappiness' => [[], ['60', '50', '1048576', '20', '5']],
            'RAM 0 counts as 1 GB, the 1 GiB floor holds' => [['ram_gb' => 0, 'has_swap' => true], ['10', '50', '1048576', '20', '5']],
            'huge RAM with slow swap is capped at 2 GiB' => [['ram_gb' => 10000, 'has_swap' => true], $slow],
            'huge RAM with fast swap is capped at 4 GiB and tuned for fast swap' => [['ram_gb' => 10000, 'has_swap' => true, 'swap_is_fast' => true], ['100', '2', '4194304', '40', '10']],
            'no swap beats the fast swap flag' => [['has_swap' => false, 'is_vm' => true, 'swap_is_fast' => true], ['60', '50', '1048576', '20', '5']],
            'a VM beats fast swap' => [['ram_gb' => 10000, 'has_swap' => true, 'is_vm' => true, 'swap_is_fast' => true], $slow],
            'a VM with slow swap' => [['has_swap' => true, 'is_vm' => true, 'swap_is_fast' => false], ['10', '50', '1048576', '20', '5']],
        ];
        foreach ($cases as $label => [$profile, $expected]) {
            $settings = \pmssSysctlMemorySettingsBuild($profile);
            $this->assertSame($expected, array_map(static function (string $key) use ($settings): string { return $settings[$key]; }, $keys), $label);
            $this->assertSame(['1500', '500'], [$settings['vm.dirty_expire_centisecs'], $settings['vm.dirty_writeback_centisecs']], $label);
        }
    }

    public function testSettingsBuildAppliesTheProfilePolicy(): void
    {
        $procSysRoot = $this->pmssMakeTempDir('pmss-sysctl-profile-proc-', 0700);
        $this->pmssTrackEnvOverrides(['PMSS_SYSCTL_PROC_SYS_PATH' => $procSysRoot]);
        $plain = ['net.core.rmem_max' => '16777216', 'net.core.somaxconn' => '2000', 'vm.swappiness' => '10', 'vm.vfs_cache_pressure' => '50'];
        $cases = [
            'no swap' => [['ram_gb' => 64, 'has_swap' => false, 'swap_is_fast' => false, 'is_vm' => false, 'nic_speed_gbps' => 1],
                ['vm.swappiness' => '60'] + $plain, ['net.netfilter.nf_conntrack_max']],
            'VM beats fast swap' => [['ram_gb' => 64, 'has_swap' => true, 'swap_is_fast' => true, 'is_vm' => true, 'nic_speed_gbps' => 1], $plain, ['net.netfilter.nf_conntrack_max']],
            'fast swap, 10G NIC and conntrack' => [['ram_gb' => 256, 'has_swap' => true, 'swap_is_fast' => true, 'is_vm' => false, 'nic_speed_gbps' => 10, 'has_conntrack' => true],
                ['vm.swappiness' => '100', 'vm.vfs_cache_pressure' => '2', 'vm.min_free_kbytes' => '2621440', 'net.core.rmem_max' => '67108864', 'net.core.somaxconn' => '4096',
                    'net.netfilter.nf_conntrack_max' => '524288', 'net.netfilter.nf_conntrack_tcp_timeout_time_wait' => '15'], []],
            'slow swap' => [['ram_gb' => 64, 'has_swap' => true, 'swap_is_fast' => false, 'is_vm' => false, 'nic_speed_gbps' => 1], $plain, ['net.netfilter.nf_conntrack_max']],
        ];
        foreach ($cases as $label => [$profile, $expected, $absent]) {
            // Render the profile as the managed file and read it back, as the applying step does.
            $file = $this->pmssWriteFile($this->pmssMakeTempDir('pmss-sysctl-profile-file-').'/99-pmss.conf', \pmssSysctlConfigRender(\pmssSysctlSettingsBuild($profile)));
            $applied = \pmssSysctlFileParse($file);
            foreach ($expected as $key => $value) $this->assertSame($value, $applied[$key] ?? null, $label.': '.$key);
            foreach ($absent as $key) $this->assertFalse(isset($applied[$key]), $label.': '.$key.' is only set where conntrack exists');
            $this->assertSame('1', $applied['net.ipv4.ip_forward'], $label);
        }
    }

    public function testConntrackBuilderKeepsLegacyTimeWaitKeySelection(): void
    {
        $procSysRoot = $this->pmssMakeTempDir('pmss-sysctl-profile-legacy-proc-', 0700);
        $this->pmssWriteFile($procSysRoot.'/net/ipv4/netfilter/ip_conntrack_tcp_timeout_time_wait', '');
        $this->pmssTrackEnvOverrides(['PMSS_SYSCTL_PROC_SYS_PATH' => $procSysRoot]);

        $settings = \pmssSysctlConntrackSettingsBuild(['has_conntrack' => true]);

        $this->assertSame('15', $settings['net.ipv4.netfilter.ip_conntrack_tcp_timeout_time_wait']);
        $this->assertFalse(isset($settings['net.netfilter.nf_conntrack_tcp_timeout_time_wait']));
    }

    public function testSecurityBuilderDisablesMptcpOnlyWhenKernelHasIt(): void
    {
        $procSysRoot = $this->pmssMakeTempDir('pmss-sysctl-profile-mptcp-proc-', 0700);
        $this->pmssTrackEnvOverrides(['PMSS_SYSCTL_PROC_SYS_PATH' => $procSysRoot]);
        $this->assertFalse(isset(\pmssSysctlSecuritySettingsBuild()['net.mptcp.enabled']));

        $this->pmssWriteFile($procSysRoot.'/net/mptcp/enabled', "1\n");

        $this->assertSame('0', \pmssSysctlSecuritySettingsBuild()['net.mptcp.enabled']);
    }

    public function testSecurityBuilderAlwaysWritesSkippableTiocstiKey(): void
    {
        $procSysRoot = $this->pmssMakeTempDir('pmss-sysctl-profile-tiocsti-proc-', 0700);
        $this->pmssTrackEnvOverrides(['PMSS_SYSCTL_PROC_SYS_PATH' => $procSysRoot]);
        // No dev/tty/legacy_tiocsti under the fake /proc/sys (a 6.1 host): the line is still written, dash-prefixed.
        $this->assertSame('0', \pmssSysctlSecuritySettingsBuild()['-dev.tty.legacy_tiocsti']);
        $this->assertFalse(isset(\pmssSysctlSecuritySettingsBuild()['dev.tty.legacy_tiocsti']));
    }

    public function testDashKeyRoundTripsAndOverridesMatchEitherForm(): void
    {
        $grouped = ['security' => ['-dev.tty.legacy_tiocsti' => '0', 'kernel.kptr_restrict' => '1']];
        $dir = $this->pmssMakeTempDir('pmss-sysctl-dash-', 0700);
        $this->pmssWriteFile($dir.'/99-pmss.conf', \pmssSysctlConfigRender($grouped));
        $this->assertSame([], \pmssSysctlChangesDescribe(\pmssSysctlFileParse($dir.'/99-pmss.conf'), $grouped));
        foreach (['dev.tty.legacy_tiocsti = 1', '-dev.tty.legacy_tiocsti = 1'] as $line) {
            $this->pmssWriteFile($dir.'/90-pmss-overrides.conf', $line."\n");
            $filtered = \pmssSysctlSettingsFilterOverrides($grouped, \pmssSysctlOverridesParse($dir.'/90-pmss-overrides.conf'));
            $this->assertSame(['security' => ['kernel.kptr_restrict' => '1']], $filtered, $line);
        }
    }
}
