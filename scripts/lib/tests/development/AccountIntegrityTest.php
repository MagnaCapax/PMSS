<?php
/** Exercise the account integrity report with hermetic passwd, log and ownership fixtures (ADR 0356). */
namespace PMSS\Tests\Development;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/accountIntegrity/report.php';

use PMSS\Tests\TestCase;

final class AccountIntegrityTest extends TestCase
{
    /** The run clock of every fixture: fixture files are written now, so their mtimes sit inside the window. */
    private function now(): int
    {
        static $now = null;
        return $now = $now ?? time();
    }

    private function stamp(int $ts): string
    {
        return date('Y-m-d H:i:s', $ts);
    }

    private function options(string $root, array $extra = [], ?int $now = null): array
    {
        return array_replace([
            'passwd_path' => $root.'/passwd', 'user_log_dir' => $root.'/users', 'shared_log_dir' => $root.'/pmss',
            'auth_logs' => [$root.'/auth.log', $root.'/auth.log.1'], 'ownership_path' => $root.'/ownership.json',
            'consistency' => static function (): array { return ['passwd_only' => [], 'home_only' => []]; },
            'now' => $now ?? $this->now(),
        ], $extra);
    }

    /** A root holding a clean passwd and one log of each kind, so a report over it has no partial source. */
    private function cleanRoot(): string
    {
        $root = $this->pmssMakeNamedTempDir('pmss-account-integrity-');
        $this->pmssWriteFiles($root, [
            'passwd' => "root:x:0:0:root:/root:/bin/bash\ndaemon:x:1:1:daemon:/usr/sbin:/usr/sbin/nologin\nfixtur01:x:1001:1001::/home/fixtur01:/bin/bash\nnobody:x:65534:65534:nobody:/nonexistent:/usr/sbin/nologin\n",
            'users/fixtur01.log' => '['.$this->stamp($this->now() - 60)."] Quota refreshed\n",
            'pmss/checkRtorrent.log' => "Checking rTorrent\n",
            'auth.log' => '',
        ]);
        return $root;
    }

    private function withTimezone(string $zone, callable $callback): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set($zone);
        try {
            $callback();
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testSecondUid0AndSystemUidWithAHomeAreFlagged(): void
    {
        $root = $this->cleanRoot();
        $this->pmssWriteFile($root.'/passwd', "root:x:0:0:root:/root:/bin/bash\naddarr:x:0:1056::/home/addarr:/bin/bash\nsysacct:x:998:998::/home/sysacct:/bin/false\n"
            ."daemon:x:1:1:daemon:/usr/sbin:/usr/sbin/nologin\nfixtur01:x:1001:1001::/home/fixtur01:/bin/bash\n# a comment line\nbroken:line\n");
        $report = \pmssAccountIntegrityReport($this->options($root));
        $this->assertSame(['addarr'], $report['uid0_nonroot']);
        $this->assertSame(['sysacct'], $report['low_uid_home']);
        $this->assertSame([], $report['partial']);
    }

    public function testCleanPasswdHasNoFindings(): void
    {
        $report = \pmssAccountIntegrityReport($this->options($this->cleanRoot()));
        $this->assertSame([], $report['uid0_nonroot']);
        $this->assertSame([], $report['low_uid_home']);
        $this->assertSame([], $report['partial']);
        $this->assertSame(0, $report['rejected_names']);
    }

    public function testUnreadablePasswdIsNullNeverAnEmptyList(): void
    {
        $root = $this->cleanRoot();
        unlink($root.'/passwd');
        $report = \pmssAccountIntegrityReport($this->options($root));
        $this->assertSame(null, $report['uid0_nonroot']);
        $this->assertSame(null, $report['low_uid_home']);
        $this->assertSame(['passwd'], $report['partial']);
    }

    public function testDriftListsComeFromTheConsistencyCheckAndAFailureIsPartial(): void
    {
        $root = $this->cleanRoot();
        $report = \pmssAccountIntegrityReport($this->options($root, ['consistency' => static function (): array {
            return ['passwd_only' => ['orphan01'], 'home_only' => ['stray01', 'stray02']];
        }]));
        $this->assertSame(['orphan01'], $report['passwd_only']);
        $this->assertSame(['stray01', 'stray02'], $report['home_only']);
        $broken = \pmssAccountIntegrityReport($this->options($root, ['consistency' => static function (): array { throw new \RuntimeException('no database'); }]));
        $this->assertSame(null, $broken['passwd_only']);
        $this->assertSame(null, $broken['home_only']);
        $this->assertSame(['consistency'], $broken['partial']);
    }

    public function testConsistencyCompareKeepsTheLegacyCheckUsersOutput(): void
    {
        $db = ['a1', 'b2', 'd4'];
        $home = ['a1', 'b2', 'c3'];
        $passwd = ['a1', 'c3', 'e5'];
        $legacy = [
            'consistent' => array_values(array_intersect($db, $home, $passwd)),
            'db_only' => array_values(array_diff($db, $home, $passwd)),
            'home_only' => array_values(array_diff($home, $db)),
            'passwd_only' => array_values(array_diff($passwd, $db, $home)),
            'db_users' => $db, 'home_users' => $home, 'passwd_users' => $passwd,
        ];
        $this->assertSame($legacy, \pmssUserConsistencyCompare($db, $home, $passwd));
        $this->assertSame(['consistent', 'db_only', 'home_only', 'passwd_only', 'db_users', 'home_users', 'passwd_users'], array_keys(\pmssUserConsistencyCompare([], [], [])));
    }

    public function testPerUserLogCountsStayInsideTheWindow(): void
    {
        $root = $this->cleanRoot();
        $cutoff = $this->now() - 86400;
        $down = ' checkLighttpdInstances: restart_attempted_still_down user=fixtur01 expected_listeners=1 observed_listeners=0 attempts=4';
        $log = '['.$this->stamp($cutoff - 600).']'.$down."\n"
            .'['.$this->stamp($cutoff + 600).']'.$down."\n"
            .'['.$this->stamp($this->now() - 300).']'.$down."\n"
            .'['.$this->stamp($this->now() - 200).'] checkLighttpdInstances: restart_attempted_still_down user=other01 expected_listeners=1'."\n"
            .'['.$this->stamp($this->now() - 100).'] checkRtorrent: rTorrent still missing after start attempt; persistent failure 5/6'."\n"
            .'['.$this->stamp($cutoff - 100).'] checkRtorrent: rTorrent still missing after start attempt; persistent failure 4/6'."\n"
            .'['.$this->stamp($this->now() - 50).'] checkLighttpdInstances: restart_attempted_still_down user=fixtur01'."\n";
        $this->pmssWriteFile($root.'/users/fixtur01.log', $log);
        $report = \pmssAccountIntegrityReport($this->options($root));
        $this->assertSame(['fixtur01' => ['restart_failed' => 3, 'rtorrent_missing' => 1, 'uid_unresolved' => 0, 'home_unsafe' => 0]], (array) $report['start_failures']);
    }

    public function testLogTimesAreReadInThePhpDefaultTimezoneNotUtc(): void
    {
        foreach (['Pacific/Kiritimati', 'America/Adak'] as $zone) {
            $this->withTimezone($zone, function () use ($zone): void {
                $root = $this->cleanRoot();
                $cutoff = $this->now() - 86400;
                $down = ' checkLighttpdInstances: restart_attempted_still_down user=fixtur01 expected_listeners=1';
                $this->pmssWriteFile($root.'/users/fixtur01.log', '['.$this->stamp($cutoff + 60).']'.$down."\n".'['.$this->stamp($cutoff - 60).']'.$down."\n");
                $report = \pmssAccountIntegrityReport($this->options($root));
                $this->assertSame(1, $report['start_failures']->fixtur01['restart_failed'], $zone);
            });
        }
    }

    public function testOnlyTheLast256KibOfAPerUserLogIsRead(): void
    {
        $root = $this->cleanRoot();
        $down = ' checkLighttpdInstances: restart_attempted_still_down user=fixtur01 expected_listeners=1';
        $filler = '['.$this->stamp($this->now() - 3600).'] Quota refreshed'."\n";
        $log = '['.$this->stamp($this->now() - 7200).']'.$down."\n".str_repeat($filler, 8000).'['.$this->stamp($this->now() - 30).']'.$down."\n";
        $this->assertTrue(strlen($log) > 262144 + 10000);
        $this->pmssWriteFile($root.'/users/fixtur01.log', $log);
        $report = \pmssAccountIntegrityReport($this->options($root));
        $this->assertSame(1, $report['start_failures']->fixtur01['restart_failed']);
        $this->assertSame(['users-logs'], $report['partial']);
    }

    public function testATailThatReachesBackPastTheWindowIsNotPartial(): void
    {
        $root = $this->cleanRoot();
        $filler = '['.$this->stamp($this->now() - 200000).'] Quota refreshed'."\n";
        $this->pmssWriteFile($root.'/users/fixtur01.log', str_repeat($filler, 9000));
        $this->assertSame([], \pmssAccountIntegrityReport($this->options($root))['partial']);
    }

    public function testUntimedUidUnresolvedLinesCountOnlyWhenTheLogIsFresh(): void
    {
        $root = $this->cleanRoot();
        $lines = "Start lighttpd for user: aliasuser\nUnable to resolve uid for user service launch: aliasuser\n"
            ."[WARN] rTorrent launcher failed for aliasuser (rc=1): Unable to resolve uid for user service launch: aliasuser; custom config failure counter unchanged\n"
            ."Unable to resolve uid for user service launch: aliasuser\n";
        $this->pmssWriteFile($root.'/pmss/checkLighttpdInstances.log', $lines);
        $this->assertSame(2, \pmssAccountIntegrityReport($this->options($root))['start_failures']->aliasuser['uid_unresolved']);
        touch($root.'/pmss/checkLighttpdInstances.log', $this->now() - 2 * 86400);
        $this->assertSame([], (array) \pmssAccountIntegrityReport($this->options($root))['start_failures']);
    }

    public function testTimedGuiSkipLinesAreWindowedAndTimedUidLinesToo(): void
    {
        $root = $this->cleanRoot();
        $this->pmssWriteFile($root.'/pmss/checkGui.log',
            '['.$this->stamp($this->now() - 90000).'] Skipping oldone01: home directory missing or unsafe at /home/oldone01'."\n"
            .'['.$this->stamp($this->now() - 600).'] Skipping fixtur02: home directory missing or unsafe at /home/fixtur02'."\n"
            .'['.$this->stamp($this->now() - 500).'] Unable to resolve uid for user service launch: fixtur02'."\n");
        $this->assertSame(['fixtur02' => ['restart_failed' => 0, 'rtorrent_missing' => 0, 'uid_unresolved' => 1, 'home_unsafe' => 1]],
            (array) \pmssAccountIntegrityReport($this->options($root))['start_failures']);
    }

    public function testFailedSuCountsIsoStampsWithOffsetsAndClassicStampsByTarget(): void
    {
        $root = $this->cleanRoot();
        $iso = static function (int $ts, string $offset): string { return gmdate('Y-m-d\TH:i:s', $ts + (int) substr($offset, 0, 3) * 3600).'.584352'.$offset; };
        $this->pmssWriteFile($root.'/auth.log',
            $iso($this->now() - 300, '+02:00').' host1 su[57681]: FAILED SU (to aliasuser) root on none'."\n"
            .$iso($this->now() - 200, '+02:00').' host1 su[57682]: FAILED SU (to aliasuser) root on none'."\n"
            .$iso($this->now() - 100, '-05:00').' host1 su[57683]: FAILED SU (to fixtur01) root on none'."\n"
            .$iso($this->now() - 90000, '+02:00').' host1 su[57684]: FAILED SU (to fixtur01) root on none'."\n"
            .$iso($this->now() - 50, '+02:00').' host1 sshd[1]: Failed password for root from 192.0.2.1'."\n");
        $this->withTimezone('UTC', function () use ($root): void {
            $ts = $this->now() - 400;
            $classic = gmdate('M', $ts).' '.str_pad(gmdate('j', $ts), 2, ' ', STR_PAD_LEFT).' '.gmdate('H:i:s', $ts);
            $this->pmssWriteFile($root.'/auth.log.1', $classic." host1 su[9]: FAILED SU (to aliasuser) root on none\n");
            $report = \pmssAccountIntegrityReport($this->options($root));
            $this->assertSame(['aliasuser' => 3, 'fixtur01' => 1], (array) $report['failed_su']);
        });
    }

    public function testClassicStampWithoutAYearRollsBackAcrossTheNewYear(): void
    {
        $this->withTimezone('UTC', function (): void {
            $now = gmmktime(0, 30, 0, 1, 2, 2027);
            $cutoff = $now - 2 * 86400;
            $text = "Dec 31 23:30:00 host1 su[1]: FAILED SU (to aliasuser) root on none\nJan  1 00:10:00 host1 su[2]: FAILED SU (to aliasuser) root on none\nDec  1 10:00:00 host1 su[3]: FAILED SU (to aliasuser) root on none\n";
            $this->assertSame(['aliasuser' => 2], \pmssAccountIntegrityAuthFailures($text, $cutoff, $now));
        });
    }

    public function testGzipRotationsAreNotRead(): void
    {
        $root = $this->cleanRoot();
        $this->pmssWriteFile($root.'/auth.log.2.gz', gmdate('Y-m-d\TH:i:s', $this->now() - 60).'+00:00 host1 su[9]: FAILED SU (to aliasuser) root on none'."\n");
        $report = \pmssAccountIntegrityReport($this->options($root, ['auth_logs' => [$root.'/auth.log', $root.'/auth.log.2.gz']]));
        $this->assertSame([], (array) $report['failed_su']);
    }

    public function testMissingAuthLogIsPartialButAMissingRotationIsNot(): void
    {
        $root = $this->cleanRoot();
        $this->assertSame([], \pmssAccountIntegrityReport($this->options($root))['partial']);
        unlink($root.'/auth.log');
        $this->assertSame(['auth.log'], \pmssAccountIntegrityReport($this->options($root))['partial']);
        $this->pmssWriteFile($root.'/auth.log.1', '');
        $this->assertSame(['auth.log'], \pmssAccountIntegrityReport($this->options($root))['partial']);
    }

    public function testNamesOutsideTheFilterAreDroppedAndCounted(): void
    {
        $root = $this->cleanRoot();
        $this->pmssWriteFile($root.'/passwd', "root:x:0:0:root:/root:/bin/bash\nbad name:x:0:5::/home/bad:/bin/bash\naliasuser:x:0:6::/home/aliasuser:/bin/bash\n");
        $this->pmssWriteFile($root.'/users/bad name!.log', '['.$this->stamp($this->now() - 10).'] checkRtorrent: rTorrent still missing after start attempt'."\n");
        $this->pmssWriteFile($root.'/auth.log', gmdate('Y-m-d\TH:i:s', $this->now() - 60).'+00:00 host1 su[9]: FAILED SU (to bad;name) root on none'."\n");
        $report = \pmssAccountIntegrityReport($this->options($root, ['consistency' => static function (): array { return ['passwd_only' => ['ok01', "x\ny"], 'home_only' => []]; }]));
        $this->assertSame(['invalid-name-1', 'aliasuser'], $report['uid0_nonroot']);
        $this->assertSame(['ok01'], $report['passwd_only']);
        $this->assertSame([], (array) $report['start_failures']);
        $this->assertSame([], (array) $report['failed_su']);
        $this->assertSame(4, $report['rejected_names']);
    }

    public function testAccountAndTargetListsAreOrderedAndCapped(): void
    {
        $root = $this->cleanRoot();
        $uid = '';
        $auth = '';
        for ($i = 0; $i < 250; $i++) {
            $name = sprintf('fixtur%03d', $i);
            $uid .= str_repeat('Unable to resolve uid for user service launch: '.$name."\n", 1 + $i % 5);
        }
        for ($i = 0; $i < 60; $i++) {
            $auth .= str_repeat(gmdate('Y-m-d\TH:i:s', $this->now() - 10).'+00:00 host1 su[1]: FAILED SU (to '.sprintf('target%02d', $i).") root on none\n", $i + 1);
        }
        $this->pmssWriteFile($root.'/pmss/checkLighttpdInstances.log', $uid);
        $this->pmssWriteFile($root.'/auth.log', $auth);
        $report = \pmssAccountIntegrityReport($this->options($root));
        $accounts = (array) $report['start_failures'];
        $this->assertSame(200, count($accounts));
        $this->assertSame('fixtur004', array_keys($accounts)[0]);
        $this->assertSame(5, $accounts['fixtur004']['uid_unresolved']);
        $this->assertSame(2, min(array_column($accounts, 'uid_unresolved')));
        $this->assertTrue(!isset($accounts['fixtur000']));
        $targets = (array) $report['failed_su'];
        $this->assertSame(50, count($targets));
        $this->assertSame(['target59' => 60], array_slice($targets, 0, 1, true));
    }

    public function testAnExhaustedTimeBudgetStopsReadingAndSaysSo(): void
    {
        $root = $this->cleanRoot();
        $this->pmssWriteFile($root.'/users/fixtur02.log', '['.$this->stamp($this->now() - 60)."] Quota refreshed\n");
        $ticks = 0;
        $report = \pmssAccountIntegrityReport($this->options($root, ['budget' => 25.0, 'clock' => static function () use (&$ticks): float { return (float) (10 * $ticks++); }]));
        $this->assertTrue(in_array('time-budget', $report['partial'], true));
        $this->assertTrue(in_array('auth.log', $report['partial'], true));
        $this->assertSame([], (array) $report['failed_su']);
    }

    public function testOwnershipScanSummaryIsPassedThroughAndBounded(): void
    {
        $root = $this->cleanRoot();
        $this->assertSame(null, \pmssAccountIntegrityReport($this->options($root))['ownership_scan']);
        $this->pmssWriteFile($root.'/ownership.json', '{"checked":12,"findings":[]}');
        touch($root.'/ownership.json', $this->now() - 5000);
        $this->assertSame(['mtime' => $this->now() - 5000, 'summary' => ['checked' => 12, 'findings' => []]], \pmssAccountIntegrityReport($this->options($root))['ownership_scan']);
        $this->pmssWriteFile($root.'/ownership.json', 'not json at all');
        $this->assertSame(['error' => 'not_json'], \pmssAccountIntegrityReport($this->options($root))['ownership_scan']['summary']);
        $this->pmssWriteFile($root.'/ownership.json', '{"pad":"'.str_repeat('x', 40000).'"}');
        $this->assertSame(['error' => 'too_large'], \pmssAccountIntegrityReport($this->options($root))['ownership_scan']['summary']);
    }

    public function testReportEncodesToOneLineWithTheDocumentedKeys(): void
    {
        $root = $this->cleanRoot();
        $this->pmssWriteFile($root.'/passwd', "root:x:0:0:root:/root:/bin/bash\naddarr:x:0:1056::/home/addarr:/bin/bash\n");
        $down = ' checkLighttpdInstances: restart_attempted_still_down user=aliasuser expected_listeners=1 observed_listeners=0 attempts=4';
        $this->pmssWriteFile($root.'/users/aliasuser.log', '['.$this->stamp($this->now() - 90)."]$down\n".'['.$this->stamp($this->now() - 80)."]$down\n".'['.$this->stamp($this->now() - 70)."]$down\n"
            .'['.$this->stamp($this->now() - 60).'] checkRtorrent: rTorrent still missing after start attempt; persistent failure 133/6'."\n"
            .'['.$this->stamp($this->now() - 50).'] checkRtorrent: rTorrent still missing after start attempt; persistent failure 134/6'."\n");
        $this->pmssWriteFile($root.'/auth.log', str_repeat(gmdate('Y-m-d\TH:i:s', $this->now() - 40).'+00:00 host1 su[1]: FAILED SU (to aliasuser) root on none'."\n", 4));
        $report = \pmssAccountIntegrityReport($this->options($root, ['consistency' => static function (): array { return ['passwd_only' => ['orphan01'], 'home_only' => []]; }]));
        $json = (string) \pmssJsonEncodeSafe($report, JSON_UNESCAPED_SLASHES);
        $this->assertSame('{"schema":1,"generated_at":'.$this->now().',"window_seconds":86400,"uid0_nonroot":["addarr"],"low_uid_home":[],"passwd_only":["orphan01"],"home_only":[],'
            .'"start_failures":{"aliasuser":{"restart_failed":3,"rtorrent_missing":2,"uid_unresolved":0,"home_unsafe":0}},"failed_su":{"aliasuser":4},"ownership_scan":null,"partial":[],"rejected_names":0}', $json);
        $this->assertStringContainsString('uid 0 besides root: addarr', \pmssAccountIntegrityRenderText($report));
    }

    public function testCatalogRunsTheReportAfterTheConsistencyCheck(): void
    {
        require_once dirname(__DIR__, 2).'/agentDiagnostics.php';
        $users = \pmssAgentDiagnosticsSectionSpecs()['users'];
        $this->assertSame(['list', 'consistency', 'integrity'], array_keys($users));
        $this->assertSame(['type' => 'php', 'path' => 'util/accountIntegrity.php', 'args' => ['--json'], 'format' => 'json'], $users['integrity']);
    }

    public function testCliPrintsHelpAndOneLineOfJson(): void
    {
        $this->assertStringContainsString('accountIntegrity.php [--json]', $this->pmssRunRepoPhpScript('scripts/util/accountIntegrity.php', ['--help']));
        $out = $this->pmssRunRepoPhpScript('scripts/util/accountIntegrity.php', ['--json'], $this->pmssTestModeEnv(), '2>/dev/null');
        $this->assertSame(1, substr_count(rtrim($out, "\n"), "\n") + 1);
        $decoded = $this->pmssDecodeJsonArray($out);
        $this->assertSame(1, $decoded['schema']);
        foreach (['uid0_nonroot', 'low_uid_home', 'passwd_only', 'home_only', 'start_failures', 'failed_su', 'ownership_scan', 'partial', 'rejected_names'] as $key) {
            $this->assertTrue(array_key_exists($key, $decoded), $key);
        }
    }
}
