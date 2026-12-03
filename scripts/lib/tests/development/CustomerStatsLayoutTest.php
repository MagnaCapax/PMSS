<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/scriptsInc.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/statsHelpers.php';

final class CustomerStatsLayoutTest extends TestCase
{
    public function testChartOptionsLimitXAxisDateTicks(): void
    {
        $this->pmssAssertRepoFileContainsString(
            'etc/skel/www/stats.php',
            "scales: {\n            x: { ticks: { maxTicksLimit: 6, align: 'inner' } },",
            'The shared chart options must cap x-axis date ticks and keep edge dates inside the canvas.'
        );
    }

    public function testChartOptionsReserveYAxisLabelSpaceWithoutTextMetrics(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('etc/skel/www/stats.php', [
            "y: {\n                beginAtZero: true,\n                afterFit: function (axis) {",
            'var longestLabel = 0;',
            'axis.ticks.forEach(function (tick) {',
            'longestLabel = Math.max(longestLabel, String(tick.label).length);',
            'axis.width = Math.max(axis.width, longestLabel * 7 + 14);',
        ]);
    }

    public function testInfoRaidNoticeOccupiesFullFlexRow(): void
    {
        $this->pmssAssertRepoFileContainsString(
            'etc/skel/www/info.php',
            ".pmss-raid-notice {\n        flex: 0 0 100%;",
            'The info-page RAID notice must occupy the full portfolio flex row.'
        );
    }

    public function testInfoFlexRowChildrenOtherThanStatsSpanFullRow(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('etc/skel/www/info.php', [
            ".portfoliobox > :not(#stats) {\n        flex: 0 0 100%;" => 'Every info-page flex child except #stats must span the full row (#1115).',
            "flex: 0 0 100%;\n        box-sizing: border-box;" => 'The full-width RAID notice must include its padding and border in the 100% width.',
        ]);
    }

    public function testStatsGridAndPreformattedBlocksCannotBeWidenedByLongUnbrokenLines(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('etc/skel/www/stats.php', [
            "grid-template-columns: repeat(2, minmax(0, 1fr));" => 'A bare 1fr track grows to the longest unbroken token (a process line with a long --token value) and pushes the info column off a narrow screen.',
            ".stats-container { grid-template-columns: minmax(0, 1fr); }" => 'The single-column layout needs the same zero minimum width.',
            ".stats-block {\n    min-width: 0;" => 'Stats blocks must be allowed to shrink below their content width.',
            "    word-wrap: break-word;\n    overflow-wrap: anywhere;" => 'Preformatted text must wrap inside its block even without spaces.',
        ]);
    }

    public function testResourceBasicsRenderAsCompactTopSnapshot(): void
    {
        $welcome = $this->pmssRenderCustomerPanelPage('welcome.php');
        $stats = $this->pmssRenderCustomerPanelPage('stats.php');

        $this->assertOrderedStrings(
            array('<section class="h-card h-status"', 'Bonus disk <b>+50 GiB</b>', '<div class="h-metrics">'),
            $welcome,
            'Missing welcome bonus layout marker: ',
            'Welcome bonus order changed at: '
        );
        $this->assertOrderedStrings(
            array('<div class="stats-block stats-resources-block">', '<h6>Your resources</h6>', 'Storage', 'Traffic, 30 days', '<h6>Base Resources (current)</h6>'),
            $stats,
            'Missing stats bonus layout marker: ',
            'Stats bonus order changed at: '
        );

        $this->assertOrderedStrings(
            array('<h6>Resource snapshot</h6>', '<h6>Storage I/O</h6>', '<h6>Memory pressure</h6>'),
            $stats,
            'Missing stats layout marker: ',
            'Resource summary order changed at: '
        );
        $this->pmssAssertRepoFileContainsAllStrings('etc/skel/www/statsResourceRender.php', array(
            'class="stats-block resource-summary-block"',
            'class="resource-summary-strip"',
            'class="resource-summary-label">CPU</span>',
            'class="resource-summary-label">Memory</span>',
            'class="resource-summary-label">Processes</span>',
        ));
        $this->pmssAssertRepoFileContainsAndOmitsStrings('etc/skel/www/stats.php', array(
            'class="stats-block stats-bonus-block"',
            'pmssCustomerBonusDisplayTextBuild($pmssBonusDisplayState)',
            'pmssCustomerBonusDisplayNoteBuild($pmssBonusDisplayState)',
            'class="stats-block stats-block-base-resources"',
            'class="stats-base-resources-pre"',
            '.stats-block-base-resources .stats-base-resources-pre',
            'max-height: none;',
            'overflow-y: visible;',
        ), array(
            '<h6>CPU usage</h6>',
            '<h6>Memory usage</h6>',
            '<h6>Process count</h6>',
        ));
        $this->pmssAssertRepoFileContainsAllStrings('etc/skel/www/scriptsIncBonus.php', array(
            'function pmssCustomerBonusDisplayStateRead(',
            'function pmssCustomerBonusDisplayTextBuild(',
            'function pmssCustomerBonusDisplayNoteBuild(',
        ));
    }

    public function testResourcesKeepOriginalBonusBlockWhenDeliveryIsIncomplete(): void
    {
        foreach (['statsAccountResources.php', 'statsAccountResourcesState.php', 'statsAccountResourcesModel.php', 'fileReadVerified.php'] as $helper) {
            $this->pmssWithCustomerPanelRender(function (string $home, callable $render) use ($helper): void {
                $this->assertTrue(unlink($home.'/www/'.$helper));
                $result = $render('stats.php', ['minBytes' => 1, 'query' => '']);
                $this->assertOrderedStrings([
                    '<div class="stats-block stats-bonus-block" role="status">', '<h6>Additional resources</h6>',
                    'ADDITIONAL DISK SPACE: 50 GiB', 'Additional disk space is included in your quota on this server.',
                    '<h6>Base Resources (current)</h6>',
                ], $result['stdout'], 'Missing bonus fallback: ', 'Bonus fallback order changed: ');
                $this->assertStringNotContainsString('Fatal error', $result['stdout'].$result['stderr']);
            });
        }
    }

    public function testBonusDisplayPrefersPercentAndPreservesGiBFallback(): void
    {
        $root = $this->pmssMakeTempDir('pmss-bonus-display-');
        $cases = array(
            array('percent', '47', '1925', array('unit' => 'percent', 'value' => 47, 'state' => 'applied'), 'BONUS: 47%', 'Bonus is applied on this server.'),
            array('zero-percent', '0', '1925', array('unit' => 'percent', 'value' => 0, 'state' => 'zero'), 'BONUS: 0%', 'No bonus is applied on this server.'),
            array('gib-fallback', null, '1925', array('unit' => 'gib', 'value' => 1925, 'state' => 'applied'), 'ADDITIONAL DISK SPACE: 1925 GiB', 'Additional disk space is included in your quota on this server.'),
            array('invalid-percent', '-1', '1925', array('unit' => 'gib', 'value' => 1925, 'state' => 'applied'), 'ADDITIONAL DISK SPACE: 1925 GiB', 'Additional disk space is included in your quota on this server.'),
            array('missing-values', null, null, array('unit' => 'percent', 'value' => 0, 'state' => 'absent'), 'BONUS: 0%', 'No bonus is applied on this server yet. Earned bonus is added on top of your base resources, never taken from them.'),
        );

        foreach ($cases as $case) {
            $bonusPercentPath = $root.'/'.$case[0].'.bonus';
            $bonusQuotaPath = $root.'/'.$case[0].'.bonusQuota';
            if ($case[1] !== null) $this->pmssWriteFile($bonusPercentPath, $case[1]."\n");
            if ($case[2] !== null) $this->pmssWriteFile($bonusQuotaPath, $case[2]."\n");

            $state = pmssCustomerBonusDisplayStateRead($bonusPercentPath, $bonusQuotaPath);
            $this->assertSame($case[3], $state, 'Unexpected bonus state for '.$case[0]);
            $this->assertSame($case[4], pmssCustomerBonusDisplayTextBuild($state), 'Unexpected bonus text for '.$case[0]);
            $this->assertSame($case[5], pmssCustomerBonusDisplayNoteBuild($state), 'Unexpected bonus note for '.$case[0]);
        }
    }

    public function testStatsPageLoadsBundledHelperLibrary(): void
    {
        $this->pmssAssertRepoFileContainsAndOmitsStrings('etc/skel/www/stats.php', array(
            '$pmssStatsRequiredHelpers',
            'Stats unavailable: missing local panel helper',
            "require_once __DIR__.'/scriptsInc.php';",
            "pmssWelcomeRequireLocalHelper('statsHelpers.php');",
            'The Info page is being updated on this server. Reload it in a few minutes.',
            'pmssStatsRenderResourceBlocks($resourceState);',
        ), array('function pmssStatsSerializedStateRead(', 'PMSS_STATS'.'_HELPERS_ONLY'));
        $this->pmssAssertRepoFileContainsAllStrings('etc/skel/www/statsStatus.php', array(
            'function pmssStatsNetworkInterfaceStatus(',
            'function pmssStatsDockerInactiveNote(',
        ));
        $this->pmssAssertRepoFileContainsString('etc/skel/www/statsCharts.php', 'function pmssStatsRenderLineChart(');
        $this->pmssAssertRepoFileContainsString('etc/skel/www/statsResourceRender.php', 'function pmssStatsRenderResourceBlocks(');
    }

    public function testStatsPageFailsSoftWhenBundledHelperIsMissing(): void
    {
        $this->pmssWithCustomerPanelRender(function (string $home, callable $render): void {
            $this->assertTrue(@unlink($home.'/www/statsHelpers.php'), 'Expected stats helper fixture removal to succeed.');

            foreach (array('stats.php', 'info.php') as $page) {
                $result = $render($page, array('minBytes' => 1, 'query' => ''));

                $this->assertStringContainsString('The Info page is being updated on this server. Reload it in a few minutes.', $result['stdout']);
                $this->assertStringNotContainsString('Fatal error', $result['stdout'].$result['stderr']);
            }
        });
    }

    public function testStatsPageKeepsReloadNoticeDuringPartialModuleDelivery(): void
    {
        foreach (array('statsCgroup', 'statsServer', 'statsMemoryRender', 'statsLiveModel', 'statsLiveVisual', 'statsState', 'statsStatus', 'statsTraffic', 'statsResourceModel', 'statsResourceRender', 'statsCharts') as $module) {
            $this->pmssWithCustomerPanelRender(function (string $home, callable $render) use ($module): void {
                $this->assertTrue(unlink($home.'/www/'.$module.'.php'));
                $result = $render('stats.php', array('minBytes' => 1, 'query' => ''));
                $this->assertStringContainsString('The Info page is being updated on this server. Reload it in a few minutes.', $result['stdout']);
                $this->assertStringNotContainsString('Fatal error', $result['stdout'].$result['stderr']);
            });
        }
    }

    public function testTrafficUsageRendersRawOnlyTrafficSnapshots(): void
    {
        $home = $this->pmssMakeUserHomeTree('pmss-stats-traffic-', 'www');
        $www = $home.'/www';
        $trafficData = array(
            'raw' => array('month' => 1025.0, 'week' => 512.0, 'day' => 2.0),
            'daily' => array('2026-06-01' => 1.0, '2026-06-02' => 2.0),
        );
        $trafficIngressData = array('raw' => array('month' => 2048.0), 'daily' => array());
        $this->pmssWriteSerializedFixture($home.'/.trafficData', $trafficData);
        $this->pmssWriteSerializedFixture($home.'/.trafficDataIngress', $trafficIngressData);

        $cwd = getcwd();
        $this->assertTrue(is_string($cwd), 'Expected current working directory to be available.');
        chdir($www);
        try {
            [, $output] = $this->pmssCaptureStdout(function (): void {
                \pmssStatsRenderTrafficUsageBlock();
            });
        } finally {
            chdir($cwd);
        }

        $this->assertStringContainsAllStrings(['Week: 512MiB, Day: 2MiB',
            'Past 30 days upload traffic: 1GiB', 'Past 30 days inbound traffic: 2GiB'], $output);
    }

    public function testTrafficDisplayValueKeepsDisplayAndFallsBackToRaw(): void
    {
        $this->assertSame(
            'operator display',
            \pmssStatsTrafficDisplayValue(array('display' => array('month' => 'operator display'), 'raw' => array('month' => 1025.0)), 'month')
        );
        $this->assertSame('1GiB', \pmssStatsTrafficDisplayValue(array('raw' => array('month' => 1025.0)), 'month'));
        $this->assertSame('1024MiB', \pmssStatsTrafficDisplayValue(array('raw' => array('month' => 1024.0)), 'month'));
        $this->assertSame('1TiB', \pmssStatsTrafficDisplayValue(array('raw' => array('month' => 1048577.0)), 'month'));
        $this->assertSame('n/a', \pmssStatsTrafficDisplayValue(array('raw' => array('month' => 'bad')), 'month'));
        foreach (array(-1 => '0MiB', 0 => '0MiB', 1023 => '1023MiB', 1048576 => '1024GiB') as $value => $expected) {
            $this->assertSame($expected, \pmssStatsTrafficAmountFormat($value));
        }
    }

    public function testResourceSnapshotRendersRawOnlyMemoryAndRamHours(): void
    {
        foreach (array(0 => '0 CPU-hours', -3600000000000 => '-1 CPU-hours', 1800000000000 => '0.5 CPU-hours', 7200000000000 => '2 CPU-hours') as $value => $expected) {
            $snapshot = \pmssStatsResourceSnapshotBuild(array('cpu' => array('raw' => array('month' => (string) $value))));
            $this->assertSame($expected, $snapshot['cpuDisplay']['month']);
        }
        $resourceData = array(
            'cpu' => array('raw' => array('month' => 0, 'week' => 0, 'day' => 0, 'hour' => 0)),
            'memory' => array('raw' => array('month' => 3 * 1073741824, 'week' => 2 * 1073741824, 'day' => 1073741824)),
            'ram_hours' => array('raw' => array('month' => 12.5, 'week' => 6.5, 'day' => 1.25)),
            'tasks' => array('current' => 1),
            'daily' => array(),
        );

        [, $output] = $this->pmssCaptureStdout(function () use ($resourceData): void {
            \pmssStatsRenderResourceBlocks(array('data' => $resourceData, 'time' => 0, 'error' => null));
        });

        $this->assertStringContainsAndOmitsStrings(['RAM-hours: 12.5GB-hrs / 6.5GB-hrs / 1.25GB-hrs',
            'Average: 3GiB / 2GiB / 1024MiB'], ['RAM-hours: n/a', 'Average: n/a'], $output);
    }

    public function testStorageIoRendersRawOnlyWindowsAndPreservesDisplay(): void
    {
        $resourceData = array(
            'io_read' => array('display' => array('month' => 'saved read'), 'raw' => array('month' => 1048576, 'week' => 2097152, 'day' => 0, 'hour' => 1024)),
            'io_write' => array('raw' => array('month' => 3145728, 'week' => 4194304, 'day' => 5242880, 'hour' => 6144)),
        );
        $snapshot = \pmssStatsResourceSnapshotBuild($resourceData);
        $this->pmssAssertArraySubsetSame(['ioReadDisplay' => array('month' => 'saved read', 'week' => '2MiB', 'day' => '0KiB', 'hour' => '1KiB'),
            'ioWriteDisplay' => array('month' => '3MiB', 'week' => '4MiB', 'day' => '5MiB', 'hour' => '6KiB')], $snapshot);

        [, $output] = $this->pmssCaptureStdout(function () use ($resourceData): void {
            \pmssStatsRenderResourceBlocks(array('data' => $resourceData, 'time' => 0, 'error' => null));
        });
        $this->assertStringContainsAllStrings(['I/O Read (month/week/day/hour): saved read / 2MiB / 0KiB / 1KiB',
            'I/O Write (month/week/day/hour): 3MiB / 4MiB / 5MiB / 6KiB'], $output);
    }

    public function testStorageIoRenderKeepsSeparatePreformattedLines(): void
    {
        [, $output] = $this->pmssCaptureStdout(function (): void {
            \pmssStatsRenderResourceBlocks(['data' => [], 'time' => 0, 'error' => null]);
        });
        $this->assertMatches('/<pre[^>]*>\s*Resource usage at [^\n]*\nI\/O Read [^\n]*\nI\/O Write [^\n]*\nPast 30 days total I\/O operations:/', $output);
    }

    public function testStatsStatusHelpersCharacterizeLocalResourceContracts(): void
    {
        $cgroupDir = $this->pmssMakeTempDir('pmss-stats-cgroup-');
        $this->pmssWriteFiles($cgroupDir, [
            'memory.current' => (string) (256 * 1024 * 1024)."\n",
            'memory.high' => (string) (512 * 1024 * 1024)."\n",
            'memory.max' => (string) (1024 * 1024 * 1024)."\n", 'pids.current' => "7\n",
        ]);
        $commands = array();
        $runner = function (string $command, string $label) use (&$commands): array {
            $commands[] = $command;
            if ($label === 'User ID') {
                return array('output' => "1001\n", 'error' => null);
            }
            if ($label === 'User process list') {
                return array('output' => " 123     1 Ss   rtorrent        /usr/bin/rtorrent\n", 'error' => null);
            }

            return array('output' => '', 'error' => null);
        };

        $baseResources = \pmssStatsBaseResourcesBuild($runner, array('cgroup_dir' => $cgroupDir));
        $this->assertSame(
            '1001',
            $baseResources['uid']
        );
        $this->assertStringContainsAllStrings(
            array('User slice: user-1001.slice', 'Memory current: 256.0 MiB', 'Memory high: 512.0 MiB', 'Memory max: 1.0 GiB', 'Tasks current: 7', 'Processes:', '/usr/bin/rtorrent'),
            $baseResources['text']
        );
        foreach ($commands as $command) {
            $this->assertStringContainsAndOmitsStrings([], ['systemctl status', 'systemctl show'], $command);
        }

        $interfacesRoot = $this->pmssMakeTempDir('pmss-stats-net-');
        mkdir($interfacesRoot.'/wg0');
        $statusCommands = array();
        $statusRunner = function (string $command, string $label) use (&$statusCommands): array {
            $statusCommands[] = $command;
            $outputs = array('App status' => "fixtur01 rtorrent\nfixtur02 deluged\nfixtur03 rclone\n", 'Docker status' => '');
            return array('output' => $outputs[$label] ?? '', 'error' => null);
        };

        $this->assertSame(
            array(
                'wgStatus' => 'active',
                'ovpnStatus' => 'inactive',
                'apps' => array(
                    'rTorrent' => 'active', 'qBittorrent' => 'stopped', 'Deluge' => 'active', 'rclone' => 'active',
                    'slskd' => 'stopped', 'copyparty' => 'stopped', 'qui' => 'stopped',
                    'scryer' => 'stopped', 'Docker' => 'active',
                ),
                'dockerInactiveNote' => '',
            ),
            \pmssStatsStatusModelBuild('999999', null, $statusRunner, array('network_interfaces_root' => $interfacesRoot))
        );
        foreach ($statusCommands as $command) {
            $this->assertStringNotContainsString('systemctl is-active', $command);
        }
    }

    public function testCustomerCgroupDirOwnershipRequiresReadableMemoryController(): void
    {
        $root = $this->pmssMakeTempDir('pmss-stats-cgroup-owner-');
        $emptyDir = $root.'/empty';
        $v1Dir = $root.'/v1';
        $controllerlessDir = $root.'/controllerless';
        $cpuOnlyDir = $root.'/cpu-only';
        $v2Dir = $root.'/v2';
        mkdir($emptyDir);
        foreach (array($v1Dir, $controllerlessDir, $cpuOnlyDir, $v2Dir) as $dir) {
            $this->pmssWriteFile($dir.'/memory.stat', "anon 42\n", 0777);
        }
        $this->pmssWriteFile($controllerlessDir.'/cgroup.controllers', "\n");
        $this->pmssWriteFile($cpuOnlyDir.'/cgroup.controllers', "cpu io\n");
        $this->pmssWriteFile($v2Dir.'/cgroup.controllers', "cpu memory io\n");

        $this->assertFalse(\pmssCustomerCgroupDirOwnsMemoryController($root.'/missing'));
        $this->assertFalse(\pmssCustomerCgroupDirOwnsMemoryController($emptyDir));
        $this->assertTrue(\pmssCustomerCgroupDirOwnsMemoryController($v1Dir));
        $this->assertFalse(\pmssCustomerCgroupDirOwnsMemoryController($controllerlessDir));
        $this->assertFalse(\pmssCustomerCgroupDirOwnsMemoryController($cpuOnlyDir));
        $this->assertTrue(\pmssCustomerCgroupDirOwnsMemoryController($v2Dir));
    }

    public function testStatsCgroupDirDetectionSkipsControllerlessHybridSlice(): void
    {
        $unifiedDir = $this->pmssMakeTempDir('pmss-stats-cgroup-unified-');
        $v1Dir = $this->pmssMakeTempDir('pmss-stats-cgroup-v1-');
        $this->pmssWriteFile($unifiedDir.'/memory.stat', "anon 99\n");
        $this->pmssWriteFile($unifiedDir.'/cgroup.controllers', "\n");
        $this->pmssWriteFile($v1Dir.'/memory.stat', "total_rss 42\n");

        $this->assertSame($v1Dir, \pmssStatsCgroupDirDetect('1234', array(
            'cgroup_dir_candidates' => array($unifiedDir, $v1Dir),
        )));
    }

    public function testCgroupCountersPreserveFallbacksAndLimitSentinels(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-stats-cgroup-counters-');
        $this->pmssWriteFiles($dir, ['memory.usage_in_bytes' => "42\n", 'memory.soft_limit_in_bytes' => "200\n", 'memory.limit_in_bytes' => "400\n", 'pids.current' => "0\n"]);
        foreach ([
            ['0', 0, 0, 0], ['001', 1, 1, 1], ['-1', 42, 200, 400],
            ['1.5', 42, 200, 400], ['max', 42, 200, 400],
            ['1125899906842623', 1125899906842623, 1125899906842623, 1125899906842623],
            ['1125899906842624', 1125899906842624, 200, 400],
        ] as [$raw, $current, $high, $max]) {
            $this->pmssWriteFiles($dir, array_fill_keys(['memory.current', 'memory.high', 'memory.max'], $raw."\n"));
            $this->assertSame(['memory_current' => $current, 'memory_high' => $high, 'memory_max' => $max, 'tasks_current' => 0], \pmssStatsCgroupCountersRead('-1', $dir));
        }
        unlink($dir.'/memory.current');
        $this->pmssCreateSymlinkOrSkip($dir.'/pids.current', $dir.'/memory.current');
        $this->assertSame(42, \pmssStatsCgroupCountersRead('-1', $dir)['memory_current']);
    }

    public function testStatsVpnStatusUsesInterfacePresenceInsteadOfSystemctlOutput(): void
    {
        $interfacesRoot = $this->pmssMakeTempDir('pmss-stats-vpn-net-');
        $runner = function (string $command, string $label): array {
            $outputs = array('App status' => '', 'Docker status' => 'Cannot connect to the Docker daemon');
            return array('output' => $outputs[$label] ?? "active\n", 'error' => null);
        };
        $status = function () use ($runner, $interfacesRoot): array {
            return \pmssStatsStatusModelBuild('999999', null, $runner, array('network_interfaces_root' => $interfacesRoot));
        };

        $this->assertSame('inactive', $status()['wgStatus']);
        $this->assertSame('inactive', $status()['ovpnStatus']);

        mkdir($interfacesRoot.'/wg0');
        $this->assertSame('active', $status()['wgStatus']);
        $this->assertSame('inactive', $status()['ovpnStatus']);

        mkdir($interfacesRoot.'/tun0');
        $this->assertSame('active', $status()['wgStatus']);
        $this->assertSame('active', $status()['ovpnStatus']);
    }
}
