<?php
namespace PMSS\Tests\Development;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/agentDiagnostics.php';

use PMSS\Tests\TestCase;

final class agentDiagnosticsCliTest extends TestCase
{
    public function testPhpScriptPreservesArgumentsAndExitStatus(): void
    {
        $root = $this->pmssMakeNamedTempDir('pmss-agent-argv-');
        $this->pmssWriteExecutablePhpFile($root.'/echo args.php', 'echo json_encode(array_slice($argv, 1)); fwrite(STDERR, "fixture stderr"); exit(7);');
        $this->pmssWithEnv(['PMSS_AGENT_DIAGNOSTICS_SCRIPT_ROOT' => $root], function (): void {
            foreach ([[], ['', 'two words', "a'b", '$(printf injected)', "line\nbreak", '--flag=-1']] as $args) {
                $result = \pmssAgentDiagnosticsPhpScript('echo args.php', $args);
                $this->pmssAssertArraySubsetSame(['rc' => 7, 'stderr' => 'fixture stderr'], $result);
                $this->assertSame($args, $this->pmssDecodeJsonArray($result['stdout']));
            }
        });
    }

    public function testHelpShowsUsage(): void
    {
        $this->pmssAssertRepoPhpScriptOutputContains('scripts/util/agentDiagnostics.php', ['--help'], ['agentDiagnostics.php [--json] [--pretty] [--user USERNAME]']);
    }

    public function testJsonCollectsServerAndUserSections(): void
    {
        $scriptRoot = $this->makeScriptRoot();
        $motdPath = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-agent-motd-'), "hello host\n");
        $mdstatPath = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-agent-mdstat-'), "md0 : active raid1\n");
        $fstabPath = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-agent-fstab-'), "/dev/md0 /home ext4 defaults 0 0\n");
        $versionPath = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-agent-version-'), "git/main@2026-03-28\n");
        $completedPath = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-agent-completed-'), "git/main@2026-03-28\n");

        $binDir = $this->makeCommandStubs();
        $payload = $this->pmssDecodeJsonArray($this->pmssRunRepoPhpScript('scripts/util/agentDiagnostics.php', ['--json', '--pretty', '--user=fixtur01'], $this->pmssPathPrefixedEnvironment($binDir, $this->pmssTestModeEnv([
            'PMSS_AGENT_DIAGNOSTICS_SCRIPT_ROOT' => $scriptRoot,
            'PMSS_AGENT_DIAGNOSTICS_MOTD_PATH' => $motdPath,
            'PMSS_AGENT_DIAGNOSTICS_MDSTAT_PATH' => $mdstatPath,
            'PMSS_AGENT_DIAGNOSTICS_FSTAB_PATH' => $fstabPath,
            'PMSS_AGENT_DIAGNOSTICS_VERSION_PATH' => $versionPath,
            'PMSS_AGENT_DIAGNOSTICS_VERSION_COMPLETED_PATH' => $completedPath,
        ]))));

        $this->assertSame(
            ['motd', 'storage', 'services', 'quota_status', 'system', 'cgroup', 'io_sharing', 'system_test', 'users', 'resources', 'traffic', 'user_settings', 'user_processes', 'user_net_relay', 'user_metrics_latest', 'user_metrics_24h_ago', 'user_identity', 'user_quota', 'user_disk', 'user_http_responsiveness'],
            array_keys($payload['sections'])
        );
        $this->assertSame(
            ['docker_daemon_config', 'mode', 'hierarchy_cmdline', 'proc_hidepid', 'hidepid_functional', 'user_managers_active', 'user_managers_failed', 'user_io_stat_sample', 'user_cpu_pressure_sample'],
            array_keys($payload['sections']['cgroup'])
        );
        $this->assertSame(
            ['nginx', 'proftpd', 'cron', 'ssh', 'rtorrent_count', 'lighttpd_count'],
            array_keys($payload['sections']['services'])
        );
        $this->pmssAssertArraySubsetSame([
            'version' => 'git/main@2026-03-28', 'version_completed' => 'git/main@2026-03-28', 'user' => 'fixtur01',
        ], $payload);
        $this->assertSame("hello host\n", $payload['sections']['motd']['raw']);
        $this->assertSame(
            ['raw' => "group quota on /home (/dev/md0) is on\nuser quota on /home (/dev/md0) is on"],
            $payload['sections']['quota_status']
        );
        $this->assertSame(['fixtur01', 'fixtur02'], $payload['sections']['users']['list']);
        $this->assertSame(['schema' => 1, 'uid0_nonroot' => []], $payload['sections']['users']['integrity']);
        $this->assertSame(4, $payload['sections']['services']['rtorrent_count']);
        $this->pmssAssertArraySubsetSame([
            'user_processes' => ['pid1 rtorrent'],
            'user_net_relay' => [],
            'user_metrics_latest' => ['ts' => 1756200000, 'uid' => 1001, 'mem_failcnt' => 126389728,
                'mem_current' => 327155712, 'mem_peak' => 327155712, 'mem_limit' => 327155712, 'mem_oom_kill' => 0],
            'user_metrics_24h_ago' => $payload['sections']['user_metrics_latest'],
            'user_identity' => ['raw' => 'uid=1001(fixtur01) gid=1001(fixtur01) groups=1001(fixtur01)'],
            'user_quota' => ['raw' => 'Disk quotas for user fixtur01'], 'user_disk' => ['raw' => '12G /home/fixtur01'],
            'user_http_responsiveness' => ['raw' => '401 0.012s'],
        ], $payload['sections']);
        $this->assertSame('Fixtur01 Setting', $payload['sections']['user_settings']['label']);
        $this->assertSame(['enumerated' => 2, 'findings' => []], $payload['sections']['cgroup']['docker_daemon_config']);
    }

    public function testInvalidUserReturnsFailure(): void
    {
        $result = $this->pmssRunRepoPhpScriptCommand('scripts/util/agentDiagnostics.php', ['--json', '--user=bad!'], $this->pmssTestModeEnv([
            'PMSS_AGENT_DIAGNOSTICS_SCRIPT_ROOT' => $this->makeScriptRoot(),
        ]));

        $this->assertSame(1, $result['rc']);
        $this->assertStringContainsString('Invalid username', $result['output']);
    }

    public function testUserMetricsHistoryCommandReadsNewestRotationThenLiveWithBoundedOutput(): void
    {
        $user = "fixtur01'; printf injected";
        $spec = \pmssAgentDiagnosticsSectionSpecs($user)['user_metrics_24h_ago'];

        $this->pmssAssertArraySubsetSame(['type' => 'command', 'format' => 'json',
            'command' => 'cat '.escapeshellarg('/var/log/pmss/metrics/archive/'.$user.'.1').' '.escapeshellarg('/var/log/pmss/metrics/'.$user).' 2>/dev/null | tail -n 289 | head -1',
        ], $spec);
    }

    public function testUserMetricsHistorySelectsArchiveSampleAndHandlesMissingFiles(): void
    {
        $root = $this->pmssMakeNamedTempDir('pmss-agent-metrics-');
        $rotatedPath = $root.'/fixtur01.1';
        $livePath = $root.'/fixtur01';
        $spec = \pmssAgentDiagnosticsSectionSpecs('fixtur01')['user_metrics_24h_ago'];
        $spec['command'] = str_replace(
            [escapeshellarg('/var/log/pmss/metrics/archive/fixtur01.1'), escapeshellarg('/var/log/pmss/metrics/fixtur01')],
            [escapeshellarg($rotatedPath), escapeshellarg($livePath)],
            $spec['command']
        );

        $rotated = [];
        $live = [];
        for ($line = 1; $line <= 150; $line++) {
            $rotated[] = json_encode(['ts' => 'archive-'.$line]);
            $live[] = json_encode(['ts' => 'live-'.$line]);
        }
        $this->pmssWriteFile($rotatedPath, implode("\n", $rotated)."\n");
        $this->pmssWriteFile($livePath, implode("\n", $live)."\n");

        $this->assertSame(['ts' => 'archive-12'], \pmssAgentDiagnosticsSpecCollect($spec));
        unlink($rotatedPath);
        $this->assertSame(['ts' => 'live-1'], \pmssAgentDiagnosticsSpecCollect($spec));
        unlink($livePath);
        $this->assertStringContainsString('returned invalid JSON', \pmssAgentDiagnosticsSpecCollect($spec)['error']);
    }

    public function testTextOutputKeepsSectionDelimiters(): void
    {
        $scriptRoot = $this->makeScriptRoot();
        $binDir = $this->makeCommandStubs();
        $this->pmssAssertRepoPhpScriptOutputContains('scripts/util/agentDiagnostics.php', [], ['PMSS Agent Diagnostics', 'version_completed:', 'user: -', '== services =='], $this->pmssPathPrefixedEnvironment($binDir, $this->pmssTestModeEnv([
            'PMSS_AGENT_DIAGNOSTICS_SCRIPT_ROOT' => $scriptRoot,
        ])));
    }

    public function testCompletedVersionIsEmptyWhenFileIsAbsent(): void
    {
        $root = $this->pmssMakeNamedTempDir('pmss-agent-completed-missing-');
        $this->pmssWithEnv(['PMSS_AGENT_DIAGNOSTICS_VERSION_COMPLETED_PATH' => $root.'/missing'], function (): void {
            $this->assertSame('', \pmssAgentDiagnosticsCollect()['version_completed']);
        });
    }

    public function testJsonSectionReportsScriptFailure(): void
    {
        $scriptRoot = $this->makeScriptRoot(true);
        $binDir = $this->makeCommandStubs();
        $payload = $this->pmssDecodeJsonArray($this->pmssRunRepoPhpScript('scripts/util/agentDiagnostics.php', ['--json'], $this->pmssPathPrefixedEnvironment($binDir, $this->pmssTestModeEnv([
            'PMSS_AGENT_DIAGNOSTICS_SCRIPT_ROOT' => $scriptRoot,
        ]))));

        $this->assertSame('checkUsers.php --json failed', $payload['sections']['users']['consistency']['error']);
    }

    public function testJsonSectionReportsMissingScriptWithoutShellingPhpCliError(): void
    {
        $scriptRoot = $this->makeScriptRoot();
        unlink($scriptRoot.'/scripts/util/checkUsers.php');
        $binDir = $this->makeCommandStubs();
        $payload = $this->pmssDecodeJsonArray($this->pmssRunRepoPhpScript('scripts/util/agentDiagnostics.php', ['--json'], $this->pmssPathPrefixedEnvironment($binDir, $this->pmssTestModeEnv([
            'PMSS_AGENT_DIAGNOSTICS_SCRIPT_ROOT' => $scriptRoot,
        ]))));

        $this->assertSame('checkUsers.php --json failed', $payload['sections']['users']['consistency']['error']);
        $this->assertStringContainsString('Diagnostics script missing or unreadable: scripts/util/checkUsers.php', $payload['sections']['users']['consistency']['stderr']);
    }

    public function testPhpScriptRejectsUnsafeRelativePathBeforeExecution(): void
    {
        $result = \pmssAgentDiagnosticsPhpScript('../scripts/listUsers.php');

        $this->pmssAssertArraySubsetSame([
            'rc' => 1, 'stdout' => '', 'stderr' => 'Diagnostics script path unsafe: ../scripts/listUsers.php',
        ], $result);
    }

    public function testPhpScriptRejectsNulPathsAndArgumentsWithoutLaunching(): void
    {
        $root = $this->pmssMakeNamedTempDir('pmss-agent-nul-');
        $marker = $root.'/launched';
        $this->pmssWriteExecutablePhpFile($root.'/probe.php', 'file_put_contents('.var_export($marker, true).', "launched");');
        $this->pmssWithEnv(['PMSS_AGENT_DIAGNOSTICS_SCRIPT_ROOT' => $root], function () use ($marker): void {
            foreach (["\0probe.php", "probe.php\0", "pro\0be.php", "\0 probe.php \0", " \0probe.php "] as $path) {
                $this->assertSame(
                    ['rc' => 1, 'stdout' => '', 'stderr' => 'Diagnostics script path unsafe: NUL byte'],
                    \pmssAgentDiagnosticsPhpScript($path)
                );
                $this->assertFalse(file_exists($marker));
            }
            foreach (["\0", "\0argument", "argument\0", "arg\0ument", " \0argument "] as $argument) {
                foreach ([[$argument], ['--json', $argument], [$argument, '--json']] as $arguments) {
                    $this->assertSame(
                        ['rc' => 1, 'stdout' => '', 'stderr' => 'Diagnostics script argument unsafe: NUL byte'],
                        \pmssAgentDiagnosticsPhpScript('probe.php', $arguments)
                    );
                    $this->assertFalse(file_exists($marker));
                }
            }
        });
    }

    public function testPhpScriptPreservesPathWhitespaceAndScalarArguments(): void
    {
        $root = $this->pmssMakeNamedTempDir('pmss-agent-scalars-');
        $this->pmssWriteExecutablePhpFile($root.'/probe.php', 'echo json_encode(array_slice($argv, 1));');
        $this->pmssWithEnv(['PMSS_AGENT_DIAGNOSTICS_SCRIPT_ROOT' => $root], function (): void {
            $result = \pmssAgentDiagnosticsPhpScript(" \tprobe.php\r\n", [null, false, true, 0, -1, 1.5, '', "line\nbreak"]);
            $this->pmssAssertArraySubsetSame(['rc' => 0, 'stderr' => ''], $result);
            $this->assertSame(['', '', '1', '0', '-1', '1.5', '', "line\nbreak"], $this->pmssDecodeJsonArray($result['stdout']));
        });
    }

    public function testPhpScriptRejectsUnsafeScriptRootBeforeExecution(): void
    {
        $root = $this->pmssMakeNamedTempDir('pmss-agent-root-');
        $unsafeRoot = $root.'/safe/../safe';
        $this->pmssEnsureDir($root.'/safe', 0700);

        $this->pmssWithEnv(['PMSS_AGENT_DIAGNOSTICS_SCRIPT_ROOT' => $unsafeRoot], function () use ($unsafeRoot): void {
            $result = \pmssAgentDiagnosticsPhpScript('scripts/listUsers.php');

            $this->pmssAssertArraySubsetSame([
                'rc' => 1, 'stdout' => '', 'stderr' => 'Diagnostics script root unsafe: '.$unsafeRoot,
            ], $result);
        });
    }

    public function testSpecCollectRecursesMixedNestedSectionsInStableOrder(): void
    {
        $scriptRoot = $this->makeScriptRoot();
        $motdPath = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-agent-motd-'), "hello host\n");

        $this->pmssWithEnv([
            'PMSS_AGENT_DIAGNOSTICS_SCRIPT_ROOT' => $scriptRoot,
            'PMSS_AGENT_DIAGNOSTICS_MOTD_PATH' => $motdPath,
        ], function (): void {
            $sections = \pmssAgentDiagnosticsSpecCollect([
                'motd' => ['type' => 'file', 'env' => 'PMSS_AGENT_DIAGNOSTICS_MOTD_PATH', 'path' => '/etc/motd', 'wrap' => 'raw'],
                'services' => [
                    'rtorrent_count' => ['type' => 'command', 'command' => "printf '4\\n'", 'format' => 'int'],
                ],
                'users' => [
                    'list' => ['type' => 'php', 'path' => 'scripts/listUsers.php', 'format' => 'lines'],
                ],
            ]);

            $this->assertSame(['motd', 'services', 'users'], array_keys($sections));
            $this->assertSame("hello host\n", $sections['motd']['raw']);
            $this->assertSame(['rtorrent_count'], array_keys($sections['services']));
            $this->assertSame(4, $sections['services']['rtorrent_count']);
            $this->assertSame(['fixtur01', 'fixtur02'], $sections['users']['list']);
        });
    }

    public function testSpecCollectWrapsRawCommandOutputWithoutDedicatedFormat(): void
    {
        $section = \pmssAgentDiagnosticsSpecCollect([
            'type' => 'command',
            'command' => "printf 'uid=1001(fixtur01)\\n'",
            'wrap' => 'raw',
        ]);

        $this->assertSame(['raw' => 'uid=1001(fixtur01)'], $section);
    }

    public function testQuotaStatusReportsEnforcementOffAndOnlyAsksForState(): void
    {
        $spec = \pmssAgentDiagnosticsSectionSpecs()['quota_status'];
        // Print-state only: `quotaon -a` without `-p` would enable quotas, `quotaoff` would disable them.
        $this->assertSame('quotaon -ap 2>&1', $spec['command']);
        $binDir = $this->pmssWriteExecutableFiles($this->pmssMakeNamedTempDir('pmss-agent-quotaoff-'), [
            'quotaon' => "#!/bin/sh\nprintf 'group quota on /home (/dev/md0) is off\\nuser quota on /home (/dev/md0) is off\\n'\n",
        ]);
        $section = null;
        $this->pmssWithEnv(['PATH' => $binDir.':'.getenv('PATH')], function () use (&$section, $spec): void {
            $section = \pmssAgentDiagnosticsSpecCollect($spec);
        });
        $this->assertSame(['raw' => "group quota on /home (/dev/md0) is off\nuser quota on /home (/dev/md0) is off"], $section);
    }

    public function testSpecTimeoutBoundsInvalidAndLargeValues(): void
    {
        $default = (int) constant('PMSS_AGENT_DIAGNOSTICS_COMMAND_TIMEOUT_DEFAULT');

        foreach ([[], ['timeout' => 'bad'], ['timeout' => 0], ['timeout' => $default + 1]] as $spec) {
            $this->assertSame($default, \pmssAgentDiagnosticsSpecTimeout($spec));
        }
        $this->assertSame(1, \pmssAgentDiagnosticsSpecTimeout(['timeout' => '1']));
    }

    public function testSpecCollectStopsSlowCommandAtTimeout(): void
    {
        $section = \pmssAgentDiagnosticsSpecCollect([
            'type' => 'command',
            'command' => "printf 'before\\n'; sleep 2; printf 'after\\n'",
            'timeout' => 1,
        ]);

        $this->assertStringContainsString('before', (string) $section);
        $this->assertStringNotContainsString('after', (string) $section);
    }

    public function testSpecLabelDerivesStablePhpErrorLabels(): void
    {
        foreach ([
            'checkUsers.php --json' => [
                'path' => 'scripts/util/checkUsers.php',
                'args' => ['--json'],
            ],
            'userSetting.php view fixtur01' => [
                'path' => 'scripts/userSetting.php',
                'args' => ['view', 'fixtur01'],
            ],
        ] as $expected => $spec) {
            $this->assertSame($expected, \pmssAgentDiagnosticsSpecLabel($spec));
        }
    }

    public function testMdWritePathReadsStripeCacheAndInflightPerArrayAndMember(): void
    {
        $sys = $this->pmssMakeNamedTempDir('pmss-agent-sysblock-');
        $spec = \pmssAgentDiagnosticsSectionSpecs()['storage']['md_write_path'];
        $collect = function () use ($sys, $spec) {
            $result = null;
            $this->pmssWithEnv(['PMSS_AGENT_DIAGNOSTICS_SYSFS_BLOCK_PATH' => $sys], function () use (&$result, $spec): void {
                $result = \pmssAgentDiagnosticsSpecCollect($spec);
            });
            return $result;
        };
        // No md arrays at all: an empty, benign result rather than an error.
        $this->assertSame([], $collect());
        $this->pmssWriteFiles($sys, [
            // RAID5: stripe cache attributes, array inflight and two members (reads writes, padded as sysfs prints them).
            'md0/md/stripe_cache_size' => "4096\n", 'md0/md/stripe_cache_active' => "7841\n",
            'md0/inflight' => "       0      104\n",
            'md0/slaves/sda1/inflight' => "       0        0\n", 'md0/slaves/sdb1/inflight' => "       2        3\n",
            // RAID1: no stripe cache files; one member without an inflight attribute.
            'md1/inflight' => "0 0\n", 'md1/slaves/sdc1/dev' => "8:33\n",
            // Not an md array: ignored.
            'sda/inflight' => "9 9\n",
        ]);
        $idle = ['read' => 0, 'write' => 0];
        $this->assertSame([
            'md0' => ['stripe_cache_size' => 4096, 'stripe_cache_active' => 7841, 'inflight' => ['read' => 0, 'write' => 104],
                'members' => ['sda1' => $idle, 'sdb1' => ['read' => 2, 'write' => 3]]],
            'md1' => ['stripe_cache_size' => null, 'stripe_cache_active' => null, 'inflight' => $idle, 'members' => ['sdc1' => null]],
        ], $collect());
        // Malformed attribute text reads as absent, never as a number.
        $this->pmssWriteFiles($sys, ['md0/md/stripe_cache_active' => "12abc\n", 'md0/inflight' => "1\n"]);
        $this->pmssAssertArraySubsetSame(['stripe_cache_active' => null, 'inflight' => null], $collect()['md0']);
    }

    private function makeScriptRoot(bool $brokenCheckUsers = false): string
    {
        $root = $this->pmssMakeNamedTempDir('pmss-agent-root-');
        foreach ([
            'listUsers.php' => "echo \"fixtur01\\nfixtur02\\n\";",
            'showTraffic.php' => "echo json_encode([['user' => 'fixtur01', 'monthMiB' => 1024]]), PHP_EOL;",
            'userSetting.php' => "echo json_encode(['label' => 'Fixtur01 Setting']), PHP_EOL;",
            'util/systemTest.php' => "echo json_encode(['summary' => ['ok' => 3]]), PHP_EOL;",
            'util/dockerDaemonConfigCheck.php' => "echo json_encode(['enumerated' => 2, 'findings' => []]), PHP_EOL;",
            'util/accountIntegrity.php' => "echo json_encode(['schema' => 1, 'uid0_nonroot' => []]), PHP_EOL;",
            'util/checkUsers.php' => $brokenCheckUsers ? "fwrite(STDERR, 'boom'); exit(3);" : "echo json_encode(['consistent' => ['fixtur01']]), PHP_EOL;",
            'util/userResourcesList.php' => "echo json_encode([['user' => 'fixtur01', 'uid' => 1001]]), PHP_EOL;",
        ] as $path => $body) $this->pmssWriteExecutablePhpFile($root.'/scripts/'.$path, $body, 0777);
        return $root;
    }

    private function makeCommandStubs(): string
    {
        $binDir = $this->pmssMakeNamedTempDir('pmss-agent-bin-');
        return $this->pmssWriteExecutableFiles($binDir, [
            'df' => "#!/bin/sh\nprintf 'Filesystem Size Used Avail Use%% Mounted on\\n/dev/md0 100G 10G 90G 10%% /home\\n'\n",
            'systemctl' => "#!/bin/sh\nprintf 'active\\n'\n",
            'ps' => "#!/bin/sh\nprintf 'rtorrent main\\nrtorrent main\\nrtorrent main\\nrtorrent main\\n'\n",
            'pgrep' => "#!/bin/sh\nif [ \"$4\" = 'slirp4netns' ]; then exit 1; fi\nif [ \"$1\" = '-cx' ]; then\n  if [ \"$2\" = 'rtorrent' ]; then printf '4\\n'; else printf '2\\n'; fi\n  exit 0\nfi\nprintf 'pid1 rtorrent\\n'\n",
            'id' => "#!/bin/sh\nif [ \"$1\" = '-u' ]; then printf '1001\\n'; else printf 'uid=1001(fixtur01) gid=1001(fixtur01) groups=1001(fixtur01)\\n'; fi\n",
            'quota' => "#!/bin/sh\nprintf 'Disk quotas for user fixtur01\\n'\n",
            'quotaon' => "#!/bin/sh\nprintf 'group quota on /home (/dev/md0) is on\\nuser quota on /home (/dev/md0) is on\\n'\n",
            'du' => "#!/bin/sh\nprintf '12G /home/fixtur01\\n'\n",
            'tail' => "#!/bin/sh\nprintf '{\"ts\":1756200000,\"uid\":1001,\"mem_failcnt\":126389728,\"mem_current\":327155712,\"mem_peak\":327155712,\"mem_limit\":327155712,\"mem_oom_kill\":0}\\n'\n",
            'curl' => "#!/bin/sh\nprintf '401 0.012s'\n",
        ]);
    }
}
