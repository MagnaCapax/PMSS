<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/update/systemPrep.php';

class SysctlBaselineTest extends TestCase
{
    public function testWritesBaselineWithKptrRestrict(): void
    {
        $fixture = $this->runBaselineFixture('pmss-sysctl-', [
            'PMSS_TOTAL_MEM_MIB' => '262144',
            'PMSS_SYSCTL_HAS_SWAP' => '1',
            'PMSS_SYSCTL_SWAP_IS_FAST' => '1',
            'PMSS_SYSCTL_NIC_SPEED_MBPS' => '10000',
            'PMSS_SYSCTL_IS_VM' => '0',
            'PMSS_SYSCTL_HAS_CONNTRACK' => '1',
        ]);

        $this->pmssAssertFileContainsAllStrings($fixture['target'], [
            '# Pulsed Media Config', 'vm.swappiness = 100', 'vm.vfs_cache_pressure = 2', 'vm.min_free_kbytes = 2621440',
            'net.core.rmem_max = 67108864', 'net.core.default_qdisc = fq', 'net.ipv4.tcp_congestion_control = bbr',
            'net.ipv4.ip_local_reserved_ports = 2000-38000',
            'net.ipv4.ip_unprivileged_port_start = 1024',
            'net.netfilter.nf_conntrack_max = 524288', 'kernel.kptr_restrict = 1', 'kernel.yama.ptrace_scope = 2',
            'fs.inotify.max_queued_events = 65536', 'fs.protected_regular = 2',
        ], 'expected sysctl file to be written');
    }

    public function testNetworkSettingsReservePortManagerBand(): void
    {
        $settings = \pmssSysctlNetworkSettingsBuild(['nic_speed_gbps' => 1]);

        $this->assertSame(
            \PMSS_PORT_MANAGER_MIN_PORT.'-'.\PMSS_PORT_MANAGER_MAX_PORT,
            $settings['net.ipv4.ip_local_reserved_ports'],
            'expected kernel ephemeral source ports to avoid the managed service-port band'
        );
    }

    public function testWritesBbrModulesLoadFile(): void
    {
        $fixture = $this->runBaselineFixture('pmss-sysctl-bbr-');

        $this->pmssAssertFileContainsAllStrings($fixture['modulesLoad'], ['tcp_bbr'], 'expected BBR modules-load file to be written');
    }

    public function testSkipsWhenUpToDate(): void
    {
        $fixture = $this->runBaselineFixture('pmss-sysctl-skip-');
        $target = $fixture['target'];
        $first = (string) file_get_contents($target);

        $messages = [];
        $this->runBaseline($target, $messages, false);
        $second = (string) file_get_contents($target);

        $this->assertEquals($first, $second, 'expected sysctl file unchanged');
        $this->pmssAssertMessagesContain($messages, 'already present and up to date', 'expected skip log');
    }

    public function testMatchingContentAtUnsafePathIsNotReportedConverged(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-sysctl-unsafe-');
        $outside = $dir.'/outside.conf';
        $content = "kernel.kptr_restrict = 1\n";
        $this->pmssWriteFile($outside, $content);
        $target = $dir.'/managed.conf';
        $this->pmssCreateSymlinkOrSkip($outside, $target);
        $messages = [];
        $log = $this->pmssMakeArrayLogger($messages);

        $this->assertSame([false, false], \pmssSysctlManagedContentRefresh($target, $content, 'sysctl test', $log));
        $this->pmssAssertMessagesContain($messages, 'Unsafe sysctl test target', 'expected symlink refusal');
        $this->assertFalse($this->pmssMessagesContain($messages, 'already present and up to date'));
        $this->assertSame($content, file_get_contents($outside));
    }

    public function testCreatesTargetDirectory(): void
    {
        $fixture = $this->runBaselineFixture('pmss-sysctl-dir-', [], false, 'nested/sysctl.conf');
        $targetDir = dirname($fixture['target']);

        $this->assertTrue(is_dir($targetDir), 'expected target directory to exist');
        $this->assertTrue(file_exists($fixture['target']), 'expected sysctl file to be written');
    }

    public function testReloadSkipLogWhenDisabled(): void
    {
        $fixture = $this->runBaselineFixture('pmss-sysctl-reload-');

        $this->pmssAssertMessagesContain($fixture['messages'], 'sysctl reload disabled', 'expected reload skip log');
    }

    public function testUpdatesWhenContentDiffers(): void
    {
        $fixture = $this->makeBaselineFixture('pmss-sysctl-update-');
        $target = $fixture['target'];
        $this->pmssWriteFile($target, "kernel.kptr_restrict = 0\n");

        $messages = [];
        $this->runBaseline($target, $messages, false);

        $content = (string)file_get_contents($target);
        $this->assertStringContainsString('kernel.kptr_restrict = 1', $content);
        $this->assertTrue($content !== "kernel.kptr_restrict = 0\n", 'expected content updated');
    }

    public function testWarnsWhenSysctlTargetWriteFails(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-sysctl-fail-', 0700);
        $blocked = $dir.'/blocked';
        $target = $blocked.'/sysctl.conf';
        $this->pmssTrackEnvOverrides(['PMSS_CONFIG_DIR' => $dir.'/config']);
        $messages = [];

        $this->pmssWriteFile($blocked, "not a directory\n");

        $this->runBaseline($target, $messages, false);

        $this->assertFalse(file_exists($target), 'expected sysctl file write to fail');
        $this->pmssAssertMessagesContain($messages, 'Unable to write legacy sysctl defaults', 'expected write failure warning');
        $this->assertFalse($this->pmssMessagesContain($messages, 'Refreshed legacy sysctl defaults'), 'did not expect success log');
        $this->assertFalse($this->pmssMessagesContain($messages, 'sysctl reload disabled'), 'did not expect reload log after failed write');
    }

    public function testMemoryProfilesWriteExpectedSettings(): void
    {
        $cases = [
            'vm' => [
                ['PMSS_SYSCTL_IS_VM' => '1', 'PMSS_SYSCTL_HAS_SWAP' => '1', 'PMSS_SYSCTL_SWAP_IS_FAST' => '1'],
                ['vm.swappiness = 10', 'vm.vfs_cache_pressure = 50', 'vm.min_free_kbytes = 1048576', 'vm.dirty_ratio = 20'],
            ],
            'noswap' => [
                ['PMSS_SYSCTL_IS_VM' => '0', 'PMSS_SYSCTL_HAS_SWAP' => '0', 'PMSS_SYSCTL_SWAP_IS_FAST' => '0'],
                ['vm.swappiness = 60', 'vm.vfs_cache_pressure = 50', 'vm.dirty_background_ratio = 5'],
            ],
        ];

        foreach ($cases as $label => [$env, $expected]) {
            $fixture = $this->runBaselineFixture('pmss-sysctl-'.$label.'-', $env);

            $this->pmssAssertFileContainsAllStrings($fixture['target'], $expected);
        }
    }

    public function testSettingsBuildKeepsProfileBranchSnapshot(): void
    {
        $procSysRoot = $this->pmssMakeTempDir('pmss-sysctl-proc-', 0700);
        $this->pmssTrackEnvOverrides(['PMSS_SYSCTL_PROC_SYS_PATH' => $procSysRoot]);
        // Every profile carries the same kernel hardening; only the memory and network sizing differs.
        $hardening = ['fs.suid_dumpable' => '0', 'fs.protected_regular' => '2', 'fs.protected_fifos' => '2', 'kernel.yama.ptrace_scope' => '2',
            'kernel.kptr_restrict' => '1', 'net.ipv4.conf.all.rp_filter' => '1', 'net.ipv4.conf.all.accept_source_route' => '0',
            'net.ipv4.conf.all.send_redirects' => '0', 'net.ipv4.icmp_echo_ignore_broadcasts' => '1'];
        $cases = [
            'no_swap' => [['ram_gb' => 64, 'has_swap' => false, 'swap_is_fast' => false, 'is_vm' => false, 'nic_speed_gbps' => 1],
                ['vm.swappiness' => '60', 'vm.min_free_kbytes' => '1048576', 'net.core.rmem_max' => '16777216']],
            'vm' => [['ram_gb' => 64, 'has_swap' => true, 'swap_is_fast' => true, 'is_vm' => true, 'nic_speed_gbps' => 1],
                ['vm.swappiness' => '10', 'vm.min_free_kbytes' => '1048576', 'net.core.rmem_max' => '16777216']],
            'fast_swap_10g_conntrack' => [['ram_gb' => 256, 'has_swap' => true, 'swap_is_fast' => true, 'is_vm' => false, 'nic_speed_gbps' => 10, 'has_conntrack' => true],
                ['vm.swappiness' => '100', 'vm.min_free_kbytes' => '2621440', 'net.core.rmem_max' => '67108864', 'net.netfilter.nf_conntrack_max' => '524288']],
            'slow_swap' => [['ram_gb' => 64, 'has_swap' => true, 'swap_is_fast' => false, 'is_vm' => false, 'nic_speed_gbps' => 1],
                ['vm.swappiness' => '10', 'vm.min_free_kbytes' => '1048576', 'net.core.rmem_max' => '16777216']],
        ];

        foreach ($cases as $label => [$profile, $sizing]) {
            $values = [];
            foreach (explode("\n", \pmssSysctlConfigRender(\pmssSysctlSettingsBuild($profile))) as $line) {
                if (preg_match('/^-?([a-z0-9._-]+) = (.*)$/', $line, $match) === 1) $values[$match[1]] = $match[2];
            }
            foreach ($hardening + $sizing as $key => $value) {
                $this->assertSame($value, $values[$key] ?? null, $label.' '.$key);
            }
        }
    }

    public function testNicSpeedReadsSafeRouteInterfaceSpeed(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-sysctl-nic-speed-', 0700);
        $routePath = $dir.'/route';
        $sysNetRoot = $dir.'/net';
        $this->pmssWriteFiles($dir, [
            'route' => "Iface\tDestination\tGateway\tFlags\tRefCnt\tUse\tMetric\tMask\tMTU\tWindow\tIRTT\n"."eno1\t00000000\t00000000\t0003\t0\t0\t0\t00000000\t0\t0\t0\n",
            'net/eno1/speed' => "25000\n",
        ]);

        $this->pmssTrackEnvOverrides([
            'PMSS_SYSCTL_PROC_NET_ROUTE_PATH' => $routePath,
            'PMSS_SYSCTL_SYS_CLASS_NET_PATH' => $sysNetRoot,
        ]);

        $this->assertSame(25000, \pmssSysctlNicSpeedMbps());
    }

    public function testBlockDeviceProbeRejectsMalformedNames(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-sysctl-block-', 0700);
        $root = $dir.'/block';
        $this->pmssWriteFiles($dir, ['block/vda/queue/rotational' => "0\n", 'queue/rotational' => "0\n"]);

        foreach (['', '.', '..', "vda\0other", "vda\n"] as $name) {
            $seen = [];
            $this->assertFalse(\pmssSysctlBlockDeviceIsFast($name, $root, $seen), 'unexpected device for '.bin2hex($name));
        }
        $seen = [];
        $this->assertTrue(\pmssSysctlBlockDeviceIsFast('vda', $root, $seen));
    }

    public function testNicSpeedFallsBackForMalformedSysfsSamples(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-sysctl-nic-samples-', 0700);
        $routePath = $dir.'/route';
        $speedPath = $dir.'/net/eno1/speed';
        $this->pmssWriteFile($routePath, "Iface\tDestination\n"."eno1\t00000000\n");
        $this->pmssTrackEnvOverrides([
            'PMSS_SYSCTL_NIC_SPEED_MBPS' => null,
            'PMSS_SYSCTL_PROC_NET_ROUTE_PATH' => $routePath,
            'PMSS_SYSCTL_SYS_CLASS_NET_PATH' => $dir.'/net',
        ]);

        foreach (['', '-1', '1000.5', '18446744073709551616', "10\0G"] as $sample) {
            $this->pmssWriteFile($speedPath, $sample);
            $this->assertSame(1000, \pmssSysctlNicSpeedMbps(), 'unexpected speed for '.bin2hex($sample));
        }
        foreach (['0' => 0, '00025000' => 25000, (string) PHP_INT_MAX => PHP_INT_MAX] as $sample => $expected) {
            $this->pmssWriteFile($speedPath, $sample."\n");
            $this->assertSame($expected, \pmssSysctlNicSpeedMbps(), 'unexpected speed for '.$sample);
        }
    }

    public function testNicSpeedRejectsUnsafeRouteInterfaceNames(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-sysctl-nic-unsafe-', 0700);
        $routePath = $dir.'/route';
        $sysNetRoot = $dir.'/net';
        $this->pmssEnsureDir($sysNetRoot);
        $this->pmssWriteFiles($dir, [
            'route' => "Iface\tDestination\tGateway\tFlags\tRefCnt\tUse\tMetric\tMask\tMTU\tWindow\tIRTT\n"."../outside\t00000000\t00000000\t0003\t0\t0\t0\t00000000\t0\t0\t0\n",
            'outside/speed' => "40000\n",
        ]);

        $this->pmssTrackEnvOverrides([
            'PMSS_SYSCTL_PROC_NET_ROUTE_PATH' => $routePath,
            'PMSS_SYSCTL_SYS_CLASS_NET_PATH' => $sysNetRoot,
        ]);

        $this->assertSame(1000, \pmssSysctlNicSpeedMbps());
    }

    public function testVmDetectionUsesSystemdDetectVirtStatus(): void
    {
        foreach ([0 => true, 1 => false] as $exitCode => $expected) {
            $binDir = $this->pmssMakeExecutableStub(
                'systemd-detect-virt',
                "#!/bin/sh\n[ \"\$1\" = '--quiet' ] || exit 9\nexit ".$exitCode."\n",
                'pmss-sysctl-virt-'
            );

            $this->pmssWithPathPrefixedEnv($binDir, ['PMSS_SYSCTL_IS_VM' => null], function () use ($expected, $exitCode): void {
                $this->assertSame($expected, \pmssSysctlIsVm(), 'unexpected VM detection for exit '.$exitCode);
            });
        }
    }

    public function testRespectsOperatorOwnedOverrideKeys(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-sysctl-overrides-', 0700);
        $target = $dir.'/sysctl.conf';
        $configDir = $dir.'/config';
        $overridePath = $dir.'/90-pmss-overrides.conf';
        $this->pmssTrackEnvOverrides([
            'PMSS_CONFIG_DIR' => $configDir,
            'PMSS_SYSCTL_OVERRIDES_PATH' => $overridePath,
        ]);
        $this->pmssWriteFile($overridePath, "vm.swappiness = 70\nnet.core.somaxconn = 9000\n");

        $messages = [];
        $this->runBaseline($target, $messages, false);

        $content = (string) file_get_contents($target);
        $this->pmssAssertStringNotContainsString('vm.swappiness =', $content, 'expected override key to be omitted');
        $this->pmssAssertStringNotContainsString('net.core.somaxconn =', $content, 'expected override key to be omitted');

        $summary = $this->pmssReadJsonArrayFile($configDir.'/hardware.json', null, 'expected hardware summary json');
        $this->assertEquals(
            ['vm.swappiness', 'net.core.somaxconn'],
            $summary['sysctl']['overrides_respected'],
            'expected override keys to be reported'
        );
    }

    public function testSysctlConfigAssignmentParsersKeepLegacyCommentHandling(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-sysctl-parser-', 0700);
        $path = $dir.'/sysctl.conf';
        $this->pmssWriteFile($path, implode("\n", [
            '# operator notes',
            'vm.swappiness = 70 # override comment',
            'net.core.somaxconn = 9000',
            'empty.value =',
            'bad-key = 1',
            '',
        ])."\n");

        $this->assertSame(
            [
                'vm.swappiness',
                'net.core.somaxconn',
                'empty.value',
            ],
            \pmssSysctlOverridesParse($path),
            'override parser should strip inline comments and accept key-only overrides'
        );
        $this->assertSame(
            [
                'vm.swappiness' => '70 # override comment',
                'net.core.somaxconn' => '9000',
            ],
            \pmssSysctlFileParse($path),
            'file parser should preserve inline comments as legacy value text'
        );
    }

    public function testSysctlChangesKeepGroupOrderAndStringValues(): void
    {
        $grouped = [
            'vm' => ['vm.swappiness' => '10'],
            'ignored' => 'not-array',
            'net' => ['net.core.somaxconn' => 2000],
        ];

        $this->assertSame(
            [
                'vm.swappiness: 60 -> 10',
                'net.core.somaxconn: <unset> -> 2000',
            ],
            \pmssSysctlChangesDescribe(['vm.swappiness' => '60'], $grouped)
        );
    }

    public function testWritesHardwareSummaryJson(): void
    {
        $fixture = $this->runBaselineFixture('pmss-sysctl-summary-', [
            'PMSS_TOTAL_MEM_MIB' => '65536',
            'PMSS_SYSCTL_HAS_SWAP' => '1',
            'PMSS_SYSCTL_SWAP_IS_FAST' => '0',
            'PMSS_SYSCTL_NIC_SPEED_MBPS' => '1000',
        ]);

        $summaryPath = $fixture['configDir'].'/hardware.json';
        $this->assertTrue(file_exists($summaryPath), 'expected hardware summary to be written');
        $summary = $this->pmssReadJsonArrayFile($summaryPath, null, 'expected hardware summary json');
        $this->assertEquals(64, $summary['sysctl']['detection']['ram_gb'], 'expected RAM detection in summary');
        $this->assertFalse($summary['sysctl']['detection']['swap_is_fast'], 'expected slow swap summary');
        $this->assertEquals('10', $summary['sysctl']['applied']['vm.swappiness'], 'expected applied swappiness in summary');
    }

    public function testHardwareSummaryKeepsSortedAppliedValuesAndPeerFields(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-sysctl-summary-map-', 0700);
        $this->pmssTrackEnvOverrides(['PMSS_CONFIG_DIR' => $dir]);
        $this->pmssWriteFile($dir.'/hardware.json', "{\"peer\":\"kept\"}\n");

        \pmssSysctlSummaryWrite(self::pmssMakeCallbacks(['log' => null])['log'], [], [
            'net' => ['net.core.somaxconn' => 2000],
            'ignored' => 'not-array',
            'vm' => ['vm.swappiness' => '10'],
        ], ['vm.dirty_ratio'], ['vm.swappiness: 60 -> 10']);

        $summary = $this->pmssReadJsonArrayFile($dir.'/hardware.json');
        $this->assertSame('kept', $summary['peer']);
        $this->pmssAssertArraySubsetSame([
            'applied' => ['net.core.somaxconn' => '2000', 'vm.swappiness' => '10'], 'overrides_respected' => ['vm.dirty_ratio'],
            'changes_made' => ['vm.swappiness: 60 -> 10'],
        ], $summary['sysctl']);
    }

    /**
     * @return array{dir:string,target:string,configDir:string,modulesLoad:string}
     */
    private function makeBaselineFixture(string $prefix, array $env = [], string $targetRelativePath = 'sysctl.conf'): array
    {
        $dir = $this->pmssMakeTempDir($prefix, 0700);
        $fixture = [
            'dir' => $dir,
            'target' => $dir.'/'.$targetRelativePath,
            'configDir' => $dir.'/config',
            'modulesLoad' => $dir.'/modules-load.conf',
        ];
        $this->pmssTrackEnvOverrides(['PMSS_CONFIG_DIR' => $fixture['configDir']] + $env);
        return $fixture;
    }

    /**
     * @return array{dir:string,target:string,configDir:string,modulesLoad:string,messages:array<int,string>}
     */
    private function runBaselineFixture(string $prefix, array $env = [], bool $reload = false, string $targetRelativePath = 'sysctl.conf'): array
    {
        $fixture = $this->makeBaselineFixture($prefix, $env, $targetRelativePath);
        $messages = [];
        $this->runBaseline($fixture['target'], $messages, $reload, $fixture['modulesLoad']);
        $fixture['messages'] = $messages;
        return $fixture;
    }

    private function runBaseline(string $target, array &$messages, bool $reload, ?string $modulesLoad = null): void
    {
        $logger = $this->pmssMakeArrayLogger($messages);
        $modulesLoad = $modulesLoad ?? dirname($target).'/modules-load.conf';
        \pmssEnsureLegacySysctlBaseline($logger, $target, $reload, $modulesLoad);
    }

}
