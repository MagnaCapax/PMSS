<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class PmssLogrotatePolicyTest extends TestCase
{
    private function assertPmssLogrotateStanza(string $stanzaHead, array $required, string $messagePrefix): void
    {
        $source = $this->pmssReadRepoFile('etc/seedbox/config/template.logrotate.pmss');
        $pattern = '#'.preg_quote($stanzaHead, '#').'\s*\{(?P<body>[^}]*)\}#s';
        $this->assertTrue((bool) preg_match($pattern, $source, $matches), $messagePrefix.'missing stanza');

        $body = (string) $matches['body'];
        $this->assertStringContainsAndOmitsStrings($required, ['nocompress' => $messagePrefix.'nocompress'], $body, $messagePrefix);
        $this->assertMatches('#\n\s+compress\n\s+delaycompress\n#', $body, $messagePrefix.'compress + delaycompress');
    }

    public function testHighVolumeSharedPmssLogsRotateBySize(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings(
            'etc/seedbox/config/template.logrotate.pmss',
            [
                '/var/log/pmss/users.log /var/log/pmss/users.jsonl /var/log/pmss/trafficStats.log',
                'daily',
                'rotate 7',
                'size 100M',
                'copytruncate',
                'su root root',
            ],
            'logrotate policy is missing: '
        );
    }

    public function testWatchdogLogsStayCoveredByCheckWildcard(): void
    {
        $this->assertPmssLogrotateStanza('/var/log/pmss/check*.log', [
            'monthly',
            'rotate 120',
            'maxsize 64M',
            'copytruncate',
        ], 'check*.log must be compressed and ten-year bounded: ');
    }

    public function testSystemStatsLogPersistsCompressedWithBoundedRetention(): void
    {
        $this->assertPmssLogrotateStanza('/var/log/pmss/system-stats.log', [
            'yearly',
            'rotate 10',
            'maxsize 1G',
            'copytruncate',
        ], 'system-stats.log must be compressed and bounded: ');
    }

    public function testDiskIostatHistoryLogsPersistCompressedWithBoundedRetention(): void
    {
        foreach (['/var/log/pmss/iostat-history.log', '/var/log/pmss/iostat-history-raw.log'] as $stanzaHead) {
            $this->assertPmssLogrotateStanza($stanzaHead, [
                'yearly',
                'rotate 10',
                'maxsize 1G',
                'create 0644 root root',
            ], $stanzaHead.' must be compressed and bounded: ');
        }
    }

    public function testAllPerformanceMetricLogsUseCompressedBoundedRetention(): void
    {
        $stanzas = [
            '/var/log/pmss/dynamic-iops.jsonl' => ['daily', 'rotate 3650', 'maxsize 50M', 'missingok', 'notifempty', 'create 0600 root root'],
            '/var/log/pmss/cgroup-apply.jsonl' => ['daily', 'rotate 3650', 'maxsize 50M', 'missingok', 'notifempty', 'create 0600 root root'],
            '/var/log/pmss/metrics/*' => ['daily', 'rotate 3650', 'maxsize 50M', 'nocreate'],
            '/var/log/pmss/storage-health.jsonl /var/log/pmss/storageHealthSnapshot.log' => ['daily', 'rotate 3650', 'create 0600 root root'],
            '/var/log/pmss/resource-daily.log' => ['monthly', 'rotate 120', 'create 0600 root root'],
            '/var/log/pmss/quota-daily.log /var/log/pmss/quotaSnapshot.log' => ['monthly', 'rotate 120', 'create 0600 root root'],
            '/var/log/pmss/process-snapshot.log' => ['weekly', 'rotate 520', 'maxsize 128M', 'copytruncate', 'create 0600 root root'],
        ];

        foreach ($stanzas as $stanzaHead => $required) {
            $this->assertPmssLogrotateStanza($stanzaHead, $required, $stanzaHead.' must be compressed and bounded: ');
        }
    }

    public function testMetricsWildcardRotatesIntoArchiveDirectory(): void
    {
        $this->assertPmssLogrotateStanza('/var/log/pmss/metrics/*', [
            'olddir /var/log/pmss/metrics/archive',
            'createolddir 0755 root root',
        ], 'metrics wildcard must rotate outside the live glob path: ');
    }

    public function testUpdateStep2RefreshesAndVerifiesLogrotatePolicy(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-logrotate-install-');
        $this->pmssWriteFile($dir.'/template', "/var/log/fixture.log {\n    daily\n}\n");
        $this->pmssWriteFile($dir.'/stale', "old policy\n");
        $this->pmssEnsureDir($dir.'/etc', 0755);
        $broken = $this->pmssMakeExecutableStub('cmp', "#!/bin/sh\nexit 1\n", 'pmss-logrotate-cmp-');
        $cases = [
            'fresh' => [$dir.'/template', $dir.'/etc/fresh', null, 'installed'],
            'stale' => [$dir.'/template', $dir.'/stale', null, 'installed'],
            'no-template' => [$dir.'/missing', $dir.'/etc/none', null, 'skipped'],
            'install-fails' => [$dir.'/template', $dir.'/no-such-dir/target', null, 'logrotate policy install or verify failed for fixture rc=1'],
            'verify-fails' => [$dir.'/template', $dir.'/etc/unverified', $broken, 'logrotate policy install or verify failed for fixture rc=1'],
        ];
        foreach ($cases as $name => [$template, $target, $stubDir, $expected]) {
            $script = 'namespace { require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).'; } namespace LogrotateFixture {'
                .'function pmssLogStatus($status, $message) {} '
                .'function runStep($label, $command) { exec($command.\' 2>&1\', $output, $rc); return $rc; } '
                .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/services/logrotate.php', 'LogrotateFixture')
                .'try { pmssLogrotatePolicyInstall('.var_export($template, true).', '.var_export($target, true).', "fixture"); echo json_encode("ok"); } '
                .'catch (\\RuntimeException $e) { echo json_encode($e->getMessage()); } }';
            $run = $this->pmssExecInlinePhp($script, $stubDir === null ? [] : ['PATH' => $stubDir.':'.getenv('PATH')]);
            $result = json_decode((string) end($run['lines']), true);
            if ($expected === 'installed') {
                $this->assertSame('ok', $result, $name.': '.$run['output']);
                $this->assertSame(file_get_contents($template), file_get_contents($target), $name.': the target holds the template');
                $this->assertSame(0644, fileperms($target) & 0777, $name);
            } elseif ($expected === 'skipped') {
                $this->assertSame('ok', $result, $name.': '.$run['output']);
                $this->assertFalse(file_exists($target), $name.': nothing is installed without a template');
            } else {
                $this->assertSame($expected, $result, $name.': '.$run['output']);
            }
        }
    }

    public function testRsyslogPolicyCapsOsLogsBySize(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings(
            'etc/seedbox/config/template.logrotate.rsyslog',
            [
                '/var/log/syslog',
                '/var/log/auth.log',
                '/var/log/kern.log',
                '/var/log/daemon.log',
                'daily',
                'maxsize 500M',
                'rotate 7',
                'sharedscripts',
                '/usr/lib/rsyslog/rsyslog-rotate',
            ],
            'rsyslog logrotate policy is missing: '
        );
    }

    public function testUpdateStep2RefreshesAndVerifiesRsyslogLogrotatePolicy(): void
    {
        // Every PMSS-owned policy is installed to its logrotate.d target, each right before its own verification.
        $script = 'namespace { require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).'; } namespace LogrotatePoliciesFixture {'
            .'function pmssLogStatus($status, $message) {} function is_file($path) { return true; } '
            .'function runStep($label, $command) { $GLOBALS["commands"][] = $command; return 0; } '
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/services/logrotate.php', 'LogrotatePoliciesFixture')
            .'$GLOBALS["commands"] = []; pmssLogrotatePoliciesInstall(); echo json_encode($GLOBALS["commands"]); }';
        $commands = $this->pmssDecodeJsonArray($this->pmssRunInlinePhp($script));
        $pairs = ['/etc/seedbox/config/template.logrotate.pmss' => '/etc/logrotate.d/pmss-update',
            '/etc/seedbox/config/template.logrotate.rsyslog' => '/etc/logrotate.d/rsyslog',
            '/etc/seedbox/config/template.logrotate.wtmp' => '/etc/logrotate.d/wtmp',
            '/etc/seedbox/config/template.logrotate.btmp' => '/etc/logrotate.d/btmp'];
        $expected = [];
        foreach ($pairs as $template => $target) {
            $expected[] = "install -m 0644 -T '".$template."' '".$target."'";
            $expected[] = "cmp -s '".$template."' '".$target."'";
        }
        $this->assertSame($expected, $commands);
    }
}
