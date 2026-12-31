<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/update/services/bootstrap.php';
require_once dirname(__DIR__, 2).'/update/services/systemd.php';

class UpdateServicesRuntimeTest extends LibraryFixtureTestCase
{
    public function testSshdTemplateSetsRecoveryQueueHardeningWithoutBreakingLegacyClients(): void
    {
        $config = "\n".$this->pmssReadRepoFile('etc/seedbox/config/template.sshd_config');

        $this->assertStringContainsAllStrings([
            "\nLoginGraceTime 30s\n",
            "\nMaxStartups 60:30:200\n",
            "\nCiphers +aes128-cbc,aes192-cbc,aes256-cbc,chacha20-poly1305@openssh.com\n",
            "\nKexAlgorithms +diffie-hellman-group-exchange-sha1,diffie-hellman-group14-sha1,diffie-hellman-group1-sha1\n",
            "\nMACs +hmac-sha1\n",
            "\nPrintMotd no\n",
        ], $config);
    }

    public function testSshdLegacyParserNormalizationKeepsLegacyFallbackContract(): void
    {
        $normalized = \pmssSshdLegacyParserTemplateNormalize("Port 22\nCiphers +aes128-ctr\nHostKeyAlgorithms ssh-ed25519");

        $this->assertStringContainsAllStrings(["Port 22\n", '# HostKeyAlgorithms ssh-ed25519'], $normalized);
        foreach (["\nCiphers aes128-gcm@openssh.com", "\nKexAlgorithms curve25519-sha256@libssh.org", "\nMACs hmac-sha2-512-etm@openssh.com"] as $directive) {
            $this->assertSame(1, substr_count($normalized, $directive));
        }
        $this->assertStringNotContainsString('hmac-ripemd160', $normalized);
    }

    public function testSshdLegacyParserNormalizationWarnsWhenCommentingSecurityDirectives(): void
    {
        $messages = $this->pmssArrayLoggerMessages(function (callable $logger): void {
            \pmssSshdLegacyParserTemplateNormalize("HostKeyAlgorithms +ssh-rsa\nPubkeyAcceptedKeyTypes +ssh-rsa\n", $logger);
        });

        foreach (['HostKeyAlgorithms +ssh-rsa', 'PubkeyAcceptedKeyTypes +ssh-rsa'] as $message) {
            $this->pmssAssertMessagesContain($messages, $message);
        }
    }

    public function testSshdValidationCommandUsesAbsolutePathAndFallbacks(): void
    {
        $sshd = $this->pmssMakeTempDir('pmss-sshd-bin-').'/sshd';
        $this->pmssWriteExecutableFile($sshd, "#!/bin/sh\nexit 0\n");

        foreach ([
            [$sshd, \pmssBuildCommand($sshd, ['-t'])],
            [$this->pmssMakeTempPath('pmss-missing-sshd-'), 'sshd -t'],
        ] as [$path, $expected]) {
            $this->assertSame($expected, \pmssSshdValidationCommand($path));
        }
    }

    public function testSshdValidationRc127SkipsLegacyFallbackMutation(): void
    {
        $this->pmssResetRuntimeProfile();
        $sshdConfig = $this->pmssMakeTempDir('pmss-sshd-config-').'/sshd_config';
        $original = "Port 22\nCiphers +aes128-ctr\nHostKeyAlgorithms +ssh-rsa\nPubkeyAcceptedKeyTypes +ssh-rsa\n";
        $this->pmssWriteFile($sshdConfig, $original);

        $result = \pmssSshdValidateConfigWithLegacyFallback($sshdConfig, '/bin/sh -c '.escapeshellarg('exit 127'));

        $this->assertFalse($result);
        $this->assertSame($original, $this->pmssReadFileOrEmpty($sshdConfig));
        $this->assertEquals(['/bin/sh -c '.escapeshellarg('exit 127')], $this->pmssProfileCommands());
    }

    /** #1335: require exactly one active system-manager policy, never a commented setting. */
    public function testSystemdTemplateKeepsOtherProcessesRunningAfterOomKill(): void
    {
        $config = $this->pmssReadRepoFile('etc/seedbox/config/template.systemd.system.conf');

        $this->assertSame(1, preg_match_all('/^DefaultOOMPolicy=(.*)$/m', $config, $matches));
        $this->assertSame(['continue'], $matches[1]);
    }

    public function testApplyRuntimeTemplatesLogsCommandsInStableOrderDuringDryRun(): void
    {
        $this->pmssResetRuntimeProfile();
        $this->pmssWithEnv(['PMSS_DRY_RUN' => '1'], function (): void {
            \pmssApplyRuntimeTemplates();
        });

        $commands = $this->pmssProfileCommands();

        $this->assertEquals([
            'cp /etc/seedbox/config/template.rc.local /etc/rc.local',
            'chown root:root /etc/rc.local',
            'chmod 750 /etc/rc.local',
            'nohup /etc/rc.local >> /dev/null 2>&1',
            'cp /etc/seedbox/config/template.systemd.system.conf /etc/systemd/system.conf',
            'chmod 644 /etc/systemd/system.conf',
            '/usr/bin/systemctl daemon-reexec',
            "install -d -m 0755 '/etc/systemd/system/ssh.service.d'",
            "cp '/etc/seedbox/config/template.ssh.service.pmss-starvation.conf' '/etc/systemd/system/ssh.service.d/10-pmss-starvation-resistance.conf'",
            '/usr/bin/systemctl daemon-reload || true',
            \pmssSshdValidationCommand(),
            '/usr/bin/systemctl try-restart ssh',
            'cp /etc/seedbox/config/template.sshd_config /etc/ssh/sshd_config',
            'chmod 644 /etc/ssh/sshd_config',
            \pmssSshdValidationCommand(),
            '/usr/bin/systemctl restart sshd',
        ], $commands);
    }

    public function testResetInheritedOomImmunitySelectsUserProcessesAndSelf(): void
    {
        $proc = $this->pmssMakeTempDir('pmss-oom-proc-');
        $fixtures = [
            '101' => ['-1000', '0::/user.slice/user-1000.slice/session-1.scope', "Uid:\t0\t0\t0\t0\n", '0'],
            '102' => ['-1000', '0::/system.slice/example.service', "Uid:\t1000\t0\t0\t0\n", '0'],
            '103' => ['-1000', '0::/system.slice/example.service', "Uid:\t0\t1000\t1000\t1000\n", '-1000'],
            '104' => ['-1000', '0::/system.slice/example.service', "Uid:\t0\t0\t0\t0\n", '-1000'],
            '105' => ['0', '0::/user.slice/user-1000.slice/session-1.scope', "Uid:\t1000\n", '0'],
            '106' => ['-500', '0::/user.slice/user-1000.slice/session-1.scope', "Uid:\t1000\n", '-500'],
            // Production uses cgroup v1: repair old SSH workloads even outside user slices (#901).
            '108' => ['-1000', "5:memory:/system.slice/ssh.service\n1:name=systemd:/user.slice/user-1000.slice/session-2.scope\n", "Uid:\t0\t0\t0\t0\n", '0'],
            '109' => ['-1000', "5:memory:/system.slice/ssh.service\n1:name=systemd:/system.slice/ssh.service\n", "Uid:\t1000\t1000\t1000\t1000\n", '0'],
            // Listener and system-service immunity must survive the tenant repair.
            '110' => ['-1000', "5:memory:/system.slice/ssh.service\n1:name=systemd:/system.slice/ssh.service\n", "Uid:\t0\t0\t0\t0\n", '-1000'],
            '111' => ['-1000', '1:name=systemd:/system.slice/example.service', "Uid:\t999\t999\t999\t999\n", '-1000'],
            '112' => ['0', '5:memory:/user.slice/user-1000.slice/session-2.scope', "Uid:\t1000\n", '0'],
            '113' => ['-500', '5:memory:/user.slice/user-1000.slice/session-2.scope', "Uid:\t1000\n", '-500'],
        ];
        $this->pmssWriteFile($proc.'/self/oom_score_adj', '-1000');
        foreach ($fixtures as $pid => list($score, $cgroup, $status)) {
            $this->pmssWriteFiles($proc.'/'.$pid, ['oom_score_adj' => $score, 'cgroup' => $cgroup, 'status' => $status]);
        }
        $this->pmssWriteFile($proc.'/107/status', "Uid:\t1000\n");
        $this->pmssWriteFiles($proc.'/not-a-pid', ['oom_score_adj' => '-1000', 'cgroup' => '0::/user.slice/user-1000.slice']);

        $this->assertSame(5, \pmssResetInheritedOomImmunity($proc));
        $this->assertSame('0', $this->pmssReadFileOrEmpty($proc.'/self/oom_score_adj'));
        foreach ($fixtures as $pid => $fixture) {
            $this->assertSame($fixture[3], $this->pmssReadFileOrEmpty($proc.'/'.$pid.'/oom_score_adj'));
        }
        $this->assertSame('-1000', $this->pmssReadFileOrEmpty($proc.'/not-a-pid/oom_score_adj'));
        $this->assertSame(0, \pmssResetInheritedOomImmunity($proc));
    }

    public function testResetInheritedOomImmunityDryRunLeavesProcFixtureUntouched(): void
    {
        $proc = $this->pmssMakeTempDir('pmss-oom-dry-proc-');
        $this->pmssWriteFiles($proc, ['self/oom_score_adj' => '-1000', '101/oom_score_adj' => '-1000',
            '101/cgroup' => '0::/user.slice/user-1000.slice/session-1.scope']);

        $this->pmssWithEnv(['PMSS_DRY_RUN' => '1'], function () use ($proc): void {
            $this->assertSame(0, \pmssResetInheritedOomImmunity($proc));
        });
        $this->assertSame('-1000', $this->pmssReadFileOrEmpty($proc.'/self/oom_score_adj'));
        $this->assertSame('-1000', $this->pmssReadFileOrEmpty($proc.'/101/oom_score_adj'));
    }

    public function testCronRestartDropinCreatesDirectoryAndFileSafely(): void
    {
        list($root, $dropinDir, $dropinFile) = $this->pmssServiceDropinFixture('cron', 'pmss-cron-dropin-');
        $changed = false;

        $this->assertTrue(\pmssEnsureCronRestartDropin($dropinDir, $dropinFile, $root, $changed));
        $this->assertTrue($changed);
        $this->assertSame(\pmssCronRestartDropinContent(), $this->pmssReadFileOrEmpty($dropinFile));
        $this->assertSame(0644, fileperms($dropinFile) & 0777);
    }

    public function testProftpdRestartDropinHasOnlyRestartPolicy(): void
    {
        $this->assertSame(
            "[Unit]\nStartLimitIntervalSec=0\n\n[Service]\nRestart=always\nRestartSec=30\n",
            \pmssProftpdRestartDropinContent()
        );
    }

    public function testProftpdRestartDropinCreatesAndSkipsUnchangedContent(): void
    {
        list($root, $dropinDir, $dropinFile) = $this->pmssServiceDropinFixture('proftpd', 'pmss-proftpd-dropin-');
        $changed = false;
        $this->assertTrue(\pmssEnsureProftpdRestartDropin($dropinDir, $dropinFile, $root, $changed));
        $this->assertTrue($changed);
        $this->assertSame(\pmssProftpdRestartDropinContent(), $this->pmssReadFileOrEmpty($dropinFile));
        $this->assertSame(0644, fileperms($dropinFile) & 0777);

        $mtime = filemtime($dropinFile);
        $changed = true;
        $this->assertTrue(\pmssEnsureProftpdRestartDropin($dropinDir, $dropinFile, $root, $changed));
        $this->assertFalse($changed);
        $this->assertSame($mtime, filemtime($dropinFile));
    }

    public function testProftpdRestartDropinRefusesUnsafePaths(): void
    {
        list($root, $dropinDir, $dropinFile) = $this->pmssServiceDropinFixture('proftpd', 'pmss-proftpd-unsafe-');
        $outside = $root.'/outside.conf';
        $this->pmssWriteFile($outside, 'original');
        $this->pmssEnsureDir($dropinDir);
        symlink($outside, $dropinFile);
        $changed = true;
        $this->assertFalse(\pmssEnsureProftpdRestartDropin($dropinDir, $dropinFile, $root, $changed));
        $this->assertFalse($changed);
        $this->assertSame('original', $this->pmssReadFileOrEmpty($outside));

        $changed = true;
        $this->assertFalse(\pmssEnsureProftpdRestartDropin($dropinDir, $outside, $root, $changed));
        $this->assertFalse($changed);

        $linkDir = $root.'/link.service.d';
        symlink($dropinDir, $linkDir);
        $changed = true;
        $this->assertFalse(\pmssEnsureProftpdRestartDropin($linkDir, $linkDir.'/pmss-restart.conf', $root, $changed));
        $this->assertFalse($changed);

        $linkRoot = $root.'/link-root';
        $this->pmssCreateSymlinkOrSkip($root, $linkRoot);
        $changed = true;
        $this->assertFalse(\pmssEnsureProftpdRestartDropin($linkRoot.'/proftpd.service.d', '', $root, $changed));
        $this->assertFalse($changed);
    }

    public function testCronRestartDropinBoundsAggregateCronTasks(): void
    {
        $content = \pmssCronRestartDropinContent();

        $this->assertTrue(strpos($content, "[Service]\n") === 0);
        $this->assertStringContainsAllStrings(["TasksAccounting=yes\n", "TasksMax=8192\n", "Restart=always\n"], $content);
    }

    /** #1180/#1185: cron restores its own file before reading /etc/cron.d, except while update.php holds it off. */
    public function testCronDropinRestoresRootCronBeforeStartUnlessUpdateHoldsIt(): void
    {
        $this->assertStringContainsAllStrings([
            "ExecStartPre=-/bin/sh -c 'test -e /run/pmss-root-cron-disabled || ! test -f /etc/seedbox/config/root.cron || { cmp -s /etc/seedbox/config/root.cron /etc/cron.d/pmss && test -O /etc/cron.d/pmss && find /etc/cron.d/pmss -maxdepth 0 -type f -links 1 -perm 644 | grep -q .; }",
            "install -m 0644 /etc/seedbox/config/root.cron /etc/cron.d/.pmss.start && mv -f /etc/cron.d/.pmss.start /etc/cron.d/pmss; }'\n",
        ], \pmssCronRestartDropinContent(4));
        // systemd expands a dollar sign and a percent sign in an ExecStartPre line, so the shell command may carry neither.
        $this->assertSame(1, preg_match("~^ExecStartPre=-/bin/sh -c '([^']*)'$~m", \pmssCronRestartDropinContent(4), $command));
        $this->assertStringNotContainsString('$', $command[1]);
        $this->assertStringNotContainsString('%', $command[1]);
        // update.php is self-contained, so its literal marker path must stay in step with the library.
        $this->pmssAssertRepoFileContainsAllStrings('scripts/update.php', ["'".\pmssRootCronDisabledMarker()."'"]);
        $this->pmssAssertRepoFileContainsAllStrings('etc/seedbox/config/template.rc.local', ["[ ! -e ".\pmssRootCronDisabledMarker()." ]"]);
    }

    public function testCronRestartDropinReservesCpuHeadroomForSystemSlice(): void
    {
        // 4 threads -> cron capped at 3 threads (300%), reserving 1 thread for sshd/root recovery.
        $this->assertStringContainsAllStrings(["CPUAccounting=yes\n", "CPUQuota=300%\n"], \pmssCronRestartDropinContent(4));

        // 8 threads -> 700%, still reserving exactly one thread.
        $this->assertStringContainsString("CPUQuota=700%\n", \pmssCronRestartDropinContent(8));

        // 2 threads -> 100% (1 reserved, 1 for cron).
        $this->assertStringContainsString("CPUQuota=100%\n", \pmssCronRestartDropinContent(2));

        // 1 thread -> nothing to reserve; no CPUQuota cap (never throttle a single-core host).
        $this->assertStringNotContainsString('CPUQuota=', \pmssCronRestartDropinContent(1));
    }

    public function testCronPamSystemdSessionContainsUserCronInUserSlice(): void
    {
        $this->assertSame("session    optional   pam_systemd.so\n", \pmssCronPamSystemdLine());

        $original = "@include common-auth\nsession    required     pam_loginuid.so\n";
        $f = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-cron-pam-'), $original);
        chmod($f, 0640);
        $owner = fileowner($f);

        // Appends pam_systemd to an existing regular cron PAM file.
        $this->assertTrue(\pmssEnsureCronPamSystemdSession($f));
        $this->assertSame($original.\pmssCronPamSystemdLine(), file_get_contents($f));
        $this->assertSame(0640, fileperms($f) & 0777);
        $this->assertSame($owner, fileowner($f));

        // Idempotent: a second call does not duplicate the line.
        $this->assertTrue(\pmssEnsureCronPamSystemdSession($f));
        $this->assertSame(1, substr_count(file_get_contents($f), 'pam_systemd.so'));

        // A commented pam_systemd line does NOT count as present (real line is appended).
        $g = $this->pmssWriteFile($this->pmssMakeTempFile('pmss-cron-pam2-'),
            "# session optional pam_systemd.so (disabled)\n@include common-auth\n");
        $this->assertTrue(\pmssEnsureCronPamSystemdSession($g));
        $this->assertSame(2, substr_count(file_get_contents($g), 'pam_systemd.so'));

        // Absent cron PAM file -> no-op success, file is NOT created.
        $absent = $this->pmssMakeTempPath('pmss-cron-pam-absent-');
        $this->assertTrue(\pmssEnsureCronPamSystemdSession($absent));
        $this->assertFalse(file_exists($absent));
    }

    public function testSshdStarvationDropinTemplateDocumentsDefenseInDepth(): void
    {
        $content = $this->pmssAssertRepoFileContainsAndOmitsStrings('etc/seedbox/config/template.ssh.service.pmss-starvation.conf', [
            "[Service]\n",
            "CPUWeight=10000\n",
            "IOWeight=10000\n",
            "MemoryMin=64M\n",
        ]);
        $this->assertSame(0, preg_match('/^OOMScoreAdjust\s*=/m', $content));
    }

    public function testSshdStarvationDropinSkipsRestartWhenUnchanged(): void
    {
        $root = $this->pmssMakeTempDir('pmss-ssh-dropin-same-');
        $dropinDir = $root.'/ssh.service.d';
        $dropinFile = $dropinDir.'/10-pmss-starvation-resistance.conf';
        $this->pmssWriteFile($dropinFile, $this->pmssReadRepoFile('etc/seedbox/config/template.ssh.service.pmss-starvation.conf'));
        $this->pmssResetRuntimeProfile();

        $this->pmssWithEnv(['PMSS_CONFIG_DIR' => $this->pmssRepoPath('etc/seedbox/config')], function () use ($dropinDir, $dropinFile, $root): void {
            $this->assertTrue(\pmssEnsureSshdStarvationDropin($dropinDir, $dropinFile, $root));
            $this->assertEquals([], $this->pmssProfileCommands());
        });
    }

    public function testSshdStarvationDropinRestartRequiresChangedContentAndValidSyntax(): void
    {
        // A changed drop-in restarts sshd only after the configuration validates; a failed validation warns and leaves sshd running.
        $root = $this->pmssMakeTempDir('pmss-ssh-dropin-restart-');
        $script = $this->pmssLibraryFixture('SshdRestartFixture', 'scripts/lib/update/services/sshd.php', <<<'PHP'
function runStep($description, $command) { $GLOBALS['steps'][] = $description; return strpos($description, 'Validating sshd') === 0 ? $GLOBALS['validationRc'] : 0; }
function pmssSshdValidationCommand() { return 'sshd -t'; }
function logMessage($message) { $GLOBALS['messages'][] = $message; }
PHP
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/update/services/bootstrap.php'), true).';')
            .'$dir = '.var_export($root.'/ssh.service.d', true).'; $file = $dir."/10-pmss-starvation-resistance.conf"; '
            .FunctionObservationTestCase::pmssObservationRowsSource('foreach ([1, 0] as $rc) { $GLOBALS["validationRc"] = $rc; $GLOBALS["steps"] = $GLOBALS["messages"] = []; @unlink($file); ob_start();'
            .' $ok = pmssEnsureSshdStarvationDropin($dir, $file, '.var_export($root, true).'); ob_end_clean(); $rows[] = [$ok, $GLOBALS["steps"], $GLOBALS["messages"]]; }');
        $results = $this->pmssRunInlinePhpJson($script, ['PMSS_DRY_RUN' => '0', 'PMSS_CONFIG_DIR' => $this->pmssRepoPath('etc/seedbox/config')]);

        $reload = 'Reloading systemd unit files (ssh starvation resistance)';
        $validate = 'Validating sshd before restarting for OOM inheritance';
        $this->assertSame([true, [$reload, $validate], ['[WARN] Skipping sshd restart: sshd configuration validation failed']], $results[0]);
        $this->assertSame([true, [$reload, $validate, 'Restarting sshd for normal session OOM scores'], []], $results[1]);
    }

    public function testCronRestartDropinSkipsUnchangedContent(): void
    {
        list($root, $dropinDir, $dropinFile) = $this->pmssServiceDropinFixture('cron', 'pmss-cron-dropin-same-');
        $this->pmssWriteFile($dropinFile, \pmssCronRestartDropinContent());
        $mtime = filemtime($dropinFile);
        $changed = true;

        $this->assertTrue(\pmssEnsureCronRestartDropin($dropinDir, $dropinFile, $root, $changed));
        $this->assertFalse($changed);
        $this->assertSame($mtime, filemtime($dropinFile));
    }

    public function testCronRestartDropinRefusesSymlinkTarget(): void
    {
        list($root, $dropinDir, $dropinFile) = $this->pmssServiceDropinFixture('cron', 'pmss-cron-dropin-link-');
        $outside = $root.'/outside.conf';
        $this->pmssWriteFile($outside, 'original');
        $this->pmssEnsureDir($dropinDir);
        symlink($outside, $dropinFile);
        $changed = true;

        $this->assertFalse(\pmssEnsureCronRestartDropin($dropinDir, $dropinFile, $root, $changed));
        $this->assertFalse($changed);
        $this->assertSame('original', $this->pmssReadFileOrEmpty($outside));
    }

    public function testCronRestartDropinRefusesSymlinkedDirectory(): void
    {
        list($root, , $dropinFile) = $this->pmssServiceDropinFixture('cron', 'pmss-cron-dropin-dirlink-');
        $realDir = $root.'/real';
        $linkDir = dirname($dropinFile);
        $this->pmssEnsureDir($realDir);
        symlink($realDir, $linkDir);
        $changed = true;

        $this->assertFalse(\pmssEnsureCronRestartDropin($linkDir, $linkDir.'/pmss-restart.conf', $root, $changed));
        $this->assertFalse($changed);
        $this->assertFalse(file_exists($realDir.'/pmss-restart.conf'));
    }

    public function testCronRestartDropinRefusesSymlinkedAncestor(): void
    {
        $root = $this->pmssMakeTempDir('pmss-cron-dropin-ancestor-link-');
        $realRoot = $root.'/real';
        $linkRoot = $root.'/link';
        $this->pmssEnsureDir($realRoot.'/system');
        $this->pmssCreateSymlinkOrSkip($realRoot, $linkRoot);
        $dropinDir = $linkRoot.'/system/cron.service.d';
        $changed = true;

        $this->assertFalse(\pmssEnsureCronRestartDropin($dropinDir, $dropinDir.'/pmss-restart.conf', $root, $changed));
        $this->assertFalse($changed);
        $this->assertFalse(file_exists($realRoot.'/system/cron.service.d/pmss-restart.conf'));
    }

    public function testCronRestartDropinRequiresTargetInsideDirectory(): void
    {
        list($root, $dropinDir) = $this->pmssServiceDropinFixture('cron', 'pmss-cron-dropin-outside-');
        $outside = $root.'/outside.conf';
        $changed = true;

        $this->assertFalse(\pmssEnsureCronRestartDropin($dropinDir, $outside, $root, $changed));
        $this->assertFalse($changed);
        $this->assertFalse(file_exists($outside));
    }

    /** Keep restart drop-in paths identical across service fixtures. */
    private function pmssServiceDropinFixture(string $service, string $prefix): array
    {
        $root = $this->pmssMakeTempDir($prefix);
        $dropinDir = $root.'/'.$service.'.service.d';
        return [$root, $dropinDir, $dropinDir.'/pmss-restart.conf'];
    }
}
