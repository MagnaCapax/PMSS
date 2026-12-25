<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/homeOwnerScan.php';

/** Walk commands, record parsing, diffing, merging and the run loop, driven by injected capture and clock; nothing is walked. */
class HomeOwnerScanTest extends TestCase
{
    private function account(?int $uid = 1000, array $ranges = []): array
    {
        return ['name' => 'acct', 'root' => $uid === null, 'uid' => $uid, 'gid' => $uid, 'uidRanges' => $ranges, 'gidRanges' => $ranges];
    }

    private function record(string $kind, int $uid, string $mode, string $type, string $path, int $gid = 1000): string
    {
        return implode("\t", [$kind, $uid, $gid, $mode, $type, $path])."\0";
    }

    private function idle(): callable
    {
        return self::pmssMakeCallbacks(['capture' => ['rc' => 0, 'stdout' => '', 'stderr' => '']])['capture'];
    }

    public function testOwnerCommandIsBoundedIdleClassAndQuotesTheHome(): void
    {
        $command = \pmssHomeOwnerScanOwnerCommand("/home/we'ird name", 1000, [[100000, 65536]], 1000, []);
        $this->assertStringContainsAllStrings(['ionice -c3 nice -n19 find ', "'/home/we'\\''ird name'", ' -xdev -ignore_readdir_race ',
            '-not \\( -uid 1000 -o \\( -uid +99999 -uid -165536 \\) \\)', '-type f -perm /2000 -not -gid 1000', 'head -z -n 500', 'set -o pipefail;'], $command);
        $this->assertStringContainsString("-printf 'o\\t%U\\t%G\\t%m\\t%y\\t%P\\0'", $command);
        $this->assertStringNotContainsString('-exec', $command);
        $this->assertStringNotContainsString('-delete', $command);
        $this->assertStringNotContainsString('ionice', \pmssHomeOwnerScanOwnerCommand('/home/x', 1000, [], 1000, [], ''));
    }

    public function testAnAccountWithoutAnIdAcceptsNoOwner(): void
    {
        $this->assertStringContainsString('-not -false', \pmssHomeOwnerScanOwnerCommand('/home/x', null, [], null, []));
        $this->assertSame('-false', \pmssHomeOwnerScanIdPredicate('-uid', null, [[100000, 10]]));
    }

    public function testCapabilityCommandReadsOnlyTheAccountsOwnExecutables(): void
    {
        $this->assertStringContainsAllStrings(['-type f -perm /111 -uid 1042 -print0', 'xargs -0 -r getcap', 'head -n 500', 'ionice -c3'],
            \pmssHomeOwnerScanCapsCommand('/home/x', 1042));
    }

    public function testOwnerRecordsKeepTabsInPathsAndDropMalformedRows(): void
    {
        $raw = $this->record('o', 0, '644', 'f', "dir/with\ttab").$this->record('s', 1000, '2755', 'f', 'bin/x')."broken\0o\tx\t1\t644\tf\tp\0"
            .implode("\t", ['o', '5', '6', '70', 'ff', 'two-char-type'])."\0".$this->record('z', 1, '1', 'f', 'p');
        $entries = \pmssHomeOwnerScanParseOwner($raw);
        $this->assertSame(2, count($entries));
        $this->assertSame("dir/with\ttab", $entries[0]['path']);
        $this->assertSame(['s', 1000, '2755'], [$entries[1]['kind'], $entries[1]['uid'], $entries[1]['mode']]);
        $this->assertSame([], \pmssHomeOwnerScanParseOwner(''));
    }

    public function testCapabilityOutputParsesBothLibcapFormats(): void
    {
        $raw = "/home/u/bin/a cap_net_raw=ep\n/home/u/my dir/b = cap_chown,cap_setuid+ep\n/elsewhere/c cap_net_raw=ep\nnoise line\n";
        $entries = \pmssHomeOwnerScanParseCaps($raw, '/home/u', 1000);
        $this->assertSame(['bin/a', 'my dir/b'], array_column($entries, 'path'));
        $this->assertSame('cap_chown,cap_setuid+ep', $entries[1]['caps']);
        $this->assertSame([], \pmssHomeOwnerScanParseCaps('', '/home/u', 1000));
    }

    public function testHomeWalkReportsFindingsAndCompleteness(): void
    {
        $owner = $this->record('o', 0, '4755', 'f', 'bin/su').$this->record('o', 0, '640', 'f', '.quota').$this->record('o', 2000, '600', 'f', 'x');
        $capture = static function (string $cmd, int $timeout) use ($owner): array {
            return strpos($cmd, 'getcap') !== false ? ['rc' => 0, 'stdout' => "/home/acct/bin/magic cap_setuid=ep\n", 'stderr' => '']
                : ['rc' => 0, 'stdout' => $owner, 'stderr' => ''];
        };
        $walk = \pmssHomeOwnerScanHome('/home/acct', $this->account(), \pmssHomeOwnerScanRootPaths(), $capture, 60);
        $this->assertSame(['setuid|bin/su', 'foreign-owned|x', 'filecap|bin/magic'], array_keys($walk['findings']));
        $this->assertSame([true, false, 'ok'], [$walk['complete'], $walk['truncated'], $walk['caps']]);
        $this->assertSame(1000, $walk['findings']['filecap|bin/magic']['uid']);
        $owned = \pmssHomeOwnerScanHome('/home/acct', $this->account(), \pmssHomeOwnerScanRootPaths(), $capture, 60, ['caps' => false]);
        $this->assertSame([['setuid|bin/su', 'foreign-owned|x'], 'skipped'], [array_keys($owned['findings']), $owned['caps']]);
    }

    public function testExitCodesDecideCompletenessAndTheCapabilityProbe(): void
    {
        $run = function (int $ownerRc, int $capRc, string $owner = ''): array {
            $capture = static function (string $cmd, int $t) use ($ownerRc, $capRc, $owner): array {
                return strpos($cmd, 'getcap') !== false ? ['rc' => $capRc, 'stdout' => '', 'stderr' => ''] : ['rc' => $ownerRc, 'stdout' => $owner, 'stderr' => ''];
            };
            return \pmssHomeOwnerScanHome('/home/acct', $this->account(), [], $capture, 60);
        };
        $this->assertTrue($run(0, 0)['complete']);
        $this->assertTrue($run(141, 123)['complete']);
        $this->assertFalse($run(124, 0)['complete']);
        $this->assertFalse($run(1, 0)['complete']);
        $this->assertSame('unavailable', $run(0, 127)['caps']);
        $this->assertFalse($run(0, 127)['complete']);
        $full = str_repeat($this->record('o', 5, '600', 'f', 'p'), PMSS_HOME_OWNER_SCAN_LIMIT);
        // PHP hands its children an ignored SIGPIPE, so a list cut by head ends find with a write error (1) rather than 141.
        foreach ([141, 1] as $cutRc) {
            $cut = $run($cutRc, 0, $full);
            $this->assertSame([true, true], [$cut['truncated'], $cut['complete']], "a list cut at the limit with rc {$cutRc}");
        }
        $this->assertFalse($run(1, 0, $this->record('o', 5, '600', 'f', 'p'))['complete'], 'rc 1 with a short list is a failed walk');
        $this->assertFalse($run(137, 0, $full)['complete']);
        $this->assertSame('skipped', \pmssHomeOwnerScanHome('/home/r', $this->account(null), [], $this->idle(), 60)['caps']);
    }

    public function testDiffKeepsFirstSeenAndSeparatesNewChangedAndResolved(): void
    {
        $row = static function (string $class, string $path, string $fp): array { return ['fp' => $fp, 'first_seen' => 100, 'uid' => 0, 'class' => $class, 'path' => $path]; };
        $known = ['root-owned|a' => $row('root-owned', 'a', '0:1:644:f'), 'root-owned|b' => $row('root-owned', 'b', '0:1:644:f'), 'setgid|c' => $row('setgid', 'c', '1:1:2755:f')];
        $found = ['root-owned|a' => ['class' => 'root-owned', 'path' => 'a', 'uid' => 0, 'fingerprint' => '0:1:4755:f'],
            'setgid|c' => ['class' => 'setgid', 'path' => 'c', 'uid' => 1, 'fingerprint' => '1:1:2755:f'],
            'filecap|d' => ['class' => 'filecap', 'path' => 'd', 'uid' => 1, 'fingerprint' => 'x']];
        $full = \pmssHomeOwnerScanDiff($known, $found, true, 999);
        $this->assertSame([['filecap|d'], ['root-owned|a'], ['root-owned|b']], [array_keys($full['new']), array_keys($full['changed']), array_keys($full['resolved'])]);
        $this->assertSame([999, 100, 100], [$full['known']['filecap|d']['first_seen'], $full['known']['root-owned|a']['first_seen'], $full['known']['setgid|c']['first_seen']]);
        $this->assertSame('0:1:4755:f', $full['known']['root-owned|a']['fp']);
        $partial = \pmssHomeOwnerScanDiff($known, $found, false, 999);
        $this->assertSame([[], 4], [$partial['resolved'], count($partial['known'])]);
        $empty = \pmssHomeOwnerScanDiff([], [], true);
        $this->assertSame([[], [], [], []], [$empty['new'], $empty['changed'], $empty['resolved'], $empty['known']]);
    }

    /** Build a /home with a real account directory, an orphan, a symlink, a uid-0 account and system entries. */
    private function homeFixture(): string
    {
        $root = $this->pmssMakeTempDir('pmss-home-owner-scan-');
        foreach (['acct', 'orphan', 'zero', 'lost+found', 'ftp', '.pmss', 'backup-old'] as $dir) {
            mkdir($root.'/'.$dir, 0755);
        }
        symlink('/tmp', $root.'/linked');
        file_put_contents($root.'/aquota.user', 'x');
        return $root;
    }

    private function runFixture(string $root, array $state, callable $now, ?callable $capture = null, ?string $only = null, array $extra = []): array
    {
        $accounts = ['acct' => $this->account(), 'zero' => $this->account(null)];
        $fixed = self::pmssMakeCallbacks(['psi' => ['avg60' => 1.5, 'total' => 1000000], 'inodes' => 9000, 'sleep' => null]);
        return \pmssHomeOwnerScanRun($extra + ['root' => $root, 'now' => $now, 'state' => $state, 'allowed' => \pmssHomeOwnerScanRootPaths(), 'only' => $only,
            'psi' => $fixed['psi'], 'inodes' => $fixed['inodes'], 'sleep' => $fixed['sleep'],
            'account' => static function (string $name) use ($accounts): ?array { return $accounts[$name] ?? null; },
            'capture' => $capture ?? static function (string $cmd, int $t): array {
                return ['rc' => 0, 'stdout' => strpos($cmd, 'getcap') === false ? "o\t0\t0\t644\tf\tevil\0" : '', 'stderr' => ''];
            }]);
    }

    private function stateAfter(array $state, array $out, int $now): array
    {
        return \pmssHomeOwnerScanMerge($state + ['caps_probe' => 'unknown'], $out, $now);
    }

    public function testRunNamesOrphanSymlinkAndUidZeroHomesAndSkipsSystemEntries(): void
    {
        $out = $this->runFixture($this->homeFixture(), ['homes' => []], self::pmssMakeCallbacks(['now' => 1000000])['now']);
        $classes = [];
        foreach ($out['events'] as $event) {
            $classes[$event['home']][] = $event['class'];
        }
        ksort($classes);
        $this->assertSame(['acct' => ['root-owned'], 'linked' => ['orphan-home'], 'orphan' => ['orphan-home'], 'zero' => ['uid0-account', 'root-owned']], $classes);
        $this->assertSame([4, 4, 0, 5, true, 'ok', true],
            [$out['counts']['homes'], $out['counts']['scanned'], $out['counts']['incomplete'], $out['counts']['new'], $out['counts']['first_run'], $out['caps'], $out['full']]);
        $this->assertSame(['acct', 'linked', 'orphan', 'zero'], $out['names']);
    }

    public function testSecondRunReportsNothingNewAndHealedFindingsGoToResolvedHistory(): void
    {
        $root = $this->homeFixture();
        $first = $this->runFixture($root, ['homes' => []], self::pmssMakeCallbacks(['now' => 1000])['now']);
        $state = $this->stateAfter(['homes' => [], 'resolved' => []], $first, 1000);
        $again = $this->runFixture($root, $state, self::pmssMakeCallbacks(['now' => 2000])['now']);
        $this->assertSame([0, 0, 0, false, []], [$again['counts']['new'], $again['counts']['changed'], $again['counts']['resolved'], $again['counts']['first_run'], $again['events']]);
        $healed = $this->runFixture($root, $state, self::pmssMakeCallbacks(['now' => 3000])['now'], $this->idle());
        $this->assertSame(2, $healed['counts']['resolved']);
        $this->assertSame(['home_owner_resolved'], array_values(array_unique(array_column($healed['events'], 'event'))));
        $this->assertSame(['acct', 'zero'], array_column($healed['resolved'], 'account'));
        $after = $this->stateAfter($state, $healed, 3000);
        $summary = \pmssHomeOwnerScanSummary($after, 3000);
        $this->assertSame([3, 2], [$summary['findings_count'], count($summary['resolved_recent'])]);
        $this->assertSame('evil', $summary['resolved_recent'][0]['path_rel']);
        $this->assertSame(gmdate('c', 1000), $summary['resolved_recent'][0]['first_seen']);
    }

    public function testBudgetDefersUnreachedHomesAndTheOldestScanGoesFirst(): void
    {
        $root = $this->homeFixture();
        $tick = 0;
        $order = [];
        $capture = static function (string $cmd, int $t) use (&$tick, &$order): array {
            $order[] = $cmd;
            $tick += PMSS_HOME_OWNER_SCAN_BUDGET_SECONDS;
            return ['rc' => 0, 'stdout' => '', 'stderr' => ''];
        };
        $state = ['homes' => ['zero' => ['scanned_at' => 5, 'known' => []], 'acct' => ['scanned_at' => 9, 'known' => []]]];
        $out = $this->runFixture($root, $state, static function () use (&$tick): int { return 1000 + $tick; }, $capture);
        $this->assertTrue(strpos($order[0], "'".$root."/zero'") !== false, 'the home scanned longest ago goes first');
        $this->assertSame([1, 3], [$out['counts']['deferred'], $out['counts']['scanned']]);
        $this->assertFalse(isset($out['homes']['acct']), 'a deferred home is not in the result, so its saved entry keeps its scan time');
        $merged = $this->stateAfter($state + ['resolved' => []], $out, 1000 + $tick);
        $this->assertSame(9, $merged['homes']['acct']['scanned_at']);
        $this->assertSame('partial', \pmssHomeOwnerScanSummary($merged, 1000 + $tick)['status']);
    }

    public function testIncompleteWalkKeepsTheOldScanTimeAndMakesTheSummaryPartial(): void
    {
        $root = $this->homeFixture();
        $slow = self::pmssMakeCallbacks(['capture' => ['rc' => 124, 'stdout' => '', 'stderr' => '']])['capture'];
        $state = ['homes' => ['acct' => ['scanned_at' => 77, 'known' => []]]];
        $out = $this->runFixture($root, $state, self::pmssMakeCallbacks(['now' => 90000])['now'], $slow, 'acct');
        $this->assertSame([77, false], [$out['homes']['acct']['scanned_at'], $out['homes']['acct']['complete']]);
        $summary = \pmssHomeOwnerScanSummary($this->stateAfter($state + ['resolved' => []], $out, 90000), 90000);
        $this->assertSame(['partial', 1, 89923], [$summary['status'], $summary['homes_incomplete'], $summary['oldest_scan_age_seconds']]);
    }

    public function testSummaryHasTheFleetReaderShapeAndIsBounded(): void
    {
        $homes = [];
        foreach (range(0, 9) as $a) {
            $known = [];
            for ($i = 0; $i < 30; $i++) {
                $known['root-owned|f'.$i] = ['fp' => 'x', 'first_seen' => 1000 + $i, 'uid' => 0, 'class' => 'root-owned', 'path' => 'f'.$i];
            }
            $homes['acct'.$a] = ['scanned_at' => 500, 'complete' => true, 'truncated' => false, 'known' => $known];
        }
        $state = ['homes' => $homes, 'resolved' => [], 'caps_probe' => 'ok'];
        $summary = \pmssHomeOwnerScanSummary($state, 2000);
        foreach (['generated_at', 'scanned_accounts', 'findings_count', 'findings'] as $key) {
            $this->assertTrue(array_key_exists($key, $summary), "summary key {$key}");
        }
        // 10 accounts x 30 findings: 25 listed per account (250) and 200 of those in the list.
        $this->assertSame([300, 200, true, 10, 'ok', gmdate('c', 2000)],
            [$summary['findings_count'], count($summary['findings']), $summary['findings_truncated'], $summary['scanned_accounts'], $summary['status'], $summary['generated_at']]);
        $this->assertSame(['account', 'path_rel', 'owner_uid', 'kind', 'first_seen'], array_keys($summary['findings'][0]));
        $this->assertSame('f29', $summary['findings'][0]['path_rel'], 'newest first');
        $this->assertSame(['root-owned' => 300], (array) $summary['findings_by_class']);
    }

    public function testOneFloodedHomeCannotHideTheSeriousFindingsOfAnotherOrItsOwn(): void
    {
        $flood = [];
        for ($i = 0; $i < 100; $i++) {
            $flood['root-owned|f'.$i] = ['fp' => 'x', 'first_seen' => 5000, 'uid' => 0, 'class' => 'root-owned', 'path' => 'f'.$i];
        }
        $flood['filecap|bin/magic'] = ['fp' => 'y', 'first_seen' => 100, 'uid' => 1000, 'class' => 'filecap', 'path' => 'bin/magic'];
        $quiet = ['setgid|s' => ['fp' => 'z', 'first_seen' => 50, 'uid' => 1001, 'class' => 'setgid', 'path' => 's']];
        $state = ['homes' => ['flood' => ['scanned_at' => 1, 'known' => $flood], 'quiet' => ['scanned_at' => 1, 'known' => $quiet]], 'resolved' => [], 'caps_probe' => 'ok'];
        $summary = \pmssHomeOwnerScanSummary($state, 9000);
        $this->assertSame(102, $summary['findings_count']);
        $this->assertSame(26, count($summary['findings']), '25 for the flooded home and the one of the quiet one');
        $kinds = [];
        foreach ($summary['findings'] as $row) {
            $kinds[$row['account']][] = $row['kind'];
        }
        $this->assertTrue(in_array('filecap', $kinds['flood'], true), 'the capability finding survives the per-account cut although it is the oldest');
        $this->assertSame(['setgid'], $kinds['quiet']);
        $this->assertTrue($summary['findings_truncated']);
    }

    public function testSetuidRowIsListedFirstAndSurvivesEveryCutWhateverItsAge(): void
    {
        $homes = [];
        foreach (range(0, 11) as $a) {
            $known = [];
            for ($i = 0; $i < 30; $i++) {
                $known['root-owned|f'.$i] = ['fp' => 'x', 'first_seen' => 5000 + $i, 'uid' => 0, 'class' => 'root-owned', 'path' => 'f'.$i];
            }
            $homes['acct'.$a] = ['scanned_at' => 500, 'complete' => true, 'truncated' => false, 'known' => $known];
        }
        // The oldest row of the fleet, in the home that sorts last: neither the 25 per account nor the 200 listed may drop it.
        $homes['zeta'] = ['scanned_at' => 500, 'complete' => true, 'truncated' => false, 'known' => [
            'setuid|bin/su' => ['fp' => '0:0:4755:f', 'first_seen' => 10, 'uid' => 0, 'class' => 'setuid', 'path' => 'bin/su'],
            'filecap|bin/cap' => ['fp' => 'y', 'first_seen' => 11, 'uid' => 1000, 'class' => 'filecap', 'path' => 'bin/cap']]];
        $summary = \pmssHomeOwnerScanSummary(['homes' => $homes, 'resolved' => [], 'caps_probe' => 'ok'], 9000);
        $this->assertSame([362, 200, true], [$summary['findings_count'], count($summary['findings']), $summary['findings_truncated']]);
        $this->assertSame(['setuid', 'filecap', 'root-owned'], [$summary['findings'][0]['kind'], $summary['findings'][1]['kind'], $summary['findings'][2]['kind']]);
        $this->assertSame(['bin/su', 0], [$summary['findings'][0]['path_rel'], $summary['findings'][0]['owner_uid']]);
        $this->assertSame('f29', $summary['findings'][2]['path_rel'], 'newest first inside a kind');
        $this->assertSame(['filecap' => 1, 'root-owned' => 360, 'setuid' => 1], (array) $summary['findings_by_class']);
    }

    public function testSetuidRowSurvivesTheByteBoundWhenEveryOtherRowIsNewerAndLong(): void
    {
        $homes = [];
        foreach (range(0, 39) as $a) {
            $known = [];
            for ($i = 0; $i < 25; $i++) {
                $known['root-owned|'.$i] = ['fp' => 'x', 'first_seen' => 1000 + $i, 'uid' => 0, 'class' => 'root-owned', 'path' => \pmssHomeOwnerScanPathText('bin/'.str_repeat('p', 400).$i)];
            }
            $homes['acct'.$a] = ['scanned_at' => 500, 'complete' => true, 'truncated' => false, 'known' => $known];
        }
        $homes['zeta'] = ['scanned_at' => 500, 'complete' => true, 'truncated' => false, 'known' => [
            'setuid|bin/su' => ['fp' => '0:0:4755:f', 'first_seen' => 1, 'uid' => 0, 'class' => 'setuid', 'path' => 'bin/su']]];
        $summary = \pmssHomeOwnerScanSummary(['homes' => $homes, 'resolved' => [], 'caps_probe' => 'ok'], 2000);
        $this->assertTrue(strlen((string) json_encode($summary, JSON_UNESCAPED_SLASHES)) <= PMSS_HOME_OWNER_SCAN_SUMMARY_MAX_BYTES);
        $this->assertSame([1001, true], [$summary['findings_count'], $summary['findings_truncated']]);
        $this->assertSame(['setuid', 'zeta', 'bin/su'], [$summary['findings'][0]['kind'], $summary['findings'][0]['account'], $summary['findings'][0]['path_rel']]);
        $this->assertSame(1, (int) ((array) $summary['findings_by_class'])['setuid']);
    }

    public function testASetuidFileInAHomeReachesTheSummaryAsItsOwnKindAndResolvesWhenTheBitGoes(): void
    {
        $root = $this->homeFixture();
        $walk = static function (string $mode): callable {
            return static function (string $cmd, int $t) use ($mode): array {
                return ['rc' => 0, 'stdout' => strpos($cmd, 'getcap') === false ? "o\t0\t0\t".$mode."\tf\tbin/su\0o\t0\t0\t640\tf\t.quota\0" : '', 'stderr' => ''];
            };
        };
        $first = $this->runFixture($root, ['homes' => []], self::pmssMakeCallbacks(['now' => 1000])['now'], $walk('4755'), 'acct');
        $state = $this->stateAfter(['homes' => [], 'resolved' => []], $first, 1000);
        $summary = \pmssHomeOwnerScanSummary($state, 1000);
        $this->assertSame([['account' => 'acct', 'path_rel' => 'bin/su', 'owner_uid' => 0, 'kind' => 'setuid', 'first_seen' => gmdate('c', 1000)]], $summary['findings']);
        $this->assertSame(['setuid' => 1], (array) $summary['findings_by_class']);
        $again = $this->runFixture($root, $state, self::pmssMakeCallbacks(['now' => 2000])['now'], $walk('4755'), 'acct');
        $this->assertSame([0, 0, 0], [$again['counts']['new'], $again['counts']['changed'], $again['counts']['resolved']], 'the same setuid file is one stable finding');
        // The bit is cleared (what the permission repair does when it re-owns a file): the finding resolves, the file is not a setuid finding any more.
        $healed = $this->runFixture($root, $state, self::pmssMakeCallbacks(['now' => 3000])['now'], $walk('755'), 'acct');
        $this->assertSame([1, 1], [$healed['counts']['new'], $healed['counts']['resolved']]);
        $after = \pmssHomeOwnerScanSummary($this->stateAfter($state, $healed, 3000), 3000);
        $this->assertSame(['root-owned'], array_column($after['findings'], 'kind'));
        $this->assertSame(['setuid'], array_column($after['resolved_recent'], 'kind'));
    }

    public function testSummaryWithNoLookIsNeverClean(): void
    {
        $empty = \pmssHomeOwnerScanSummary(['homes' => [], 'resolved' => []], 5000);
        $this->assertSame(['partial', 0, 0, null, 'unknown'], [$empty['status'], $empty['scanned_accounts'], $empty['findings_count'], $empty['oldest_scan_age_seconds'], $empty['caps_probe']]);
        $never = ['homes' => ['a' => ['scanned_at' => 0, 'complete' => false, 'known' => []]], 'resolved' => [], 'caps_probe' => 'ok'];
        $this->assertSame(['partial', 0, 5000], array_values(array_intersect_key(\pmssHomeOwnerScanSummary($never, 5000), array_flip(['status', 'scanned_accounts', 'oldest_scan_age_seconds']))));
    }

    public function testMergeKeepsOtherHomesPrunesOldResolvedAndRemembersTheLastCapabilityProbe(): void
    {
        $state = ['homes' => ['a' => ['scanned_at' => 1], 'gone' => ['scanned_at' => 1]], 'caps_probe' => 'ok',
            'resolved' => [['resolved_at' => 10, 'path_rel' => 'old'], ['resolved_at' => 2000000, 'path_rel' => 'recent']]];
        $out = ['homes' => ['b' => ['scanned_at' => 2000000]], 'resolved' => [['resolved_at' => 2000000, 'path_rel' => 'new']], 'caps' => 'skipped', 'names' => ['a', 'b'], 'full' => false,
            'counts' => ['deferred' => 0]];
        $merged = \pmssHomeOwnerScanMerge($state + ['last_run' => ['deferred' => 9]], $out, 2000000);
        $this->assertSame(['a', 'gone', 'b'], array_keys($merged['homes']));
        $this->assertSame(['recent', 'new'], array_column($merged['resolved'], 'path_rel'));
        $this->assertSame(['ok', 9], [$merged['caps_probe'], $merged['last_run']['deferred']], 'a single-account record leaves the last full run alone');
        $full = \pmssHomeOwnerScanMerge($state, ['full' => true, 'caps' => 'unavailable'] + $out, 2000000);
        $this->assertSame([['a', 'b'], 'unavailable', 0], [array_keys($full['homes']), $full['caps_probe'], $full['last_run']['deferred']]);
    }

    public function testHostAboveThePressureLimitIsWaitedForAndWalkedOnceItFalls(): void
    {
        $tick = 0;
        $psi = static function () use (&$tick): array { return ['avg60' => $tick < 600 ? 20.0 : 3.0, 'total' => 0.0]; };
        $sleep = static function (int $seconds) use (&$tick): void { $tick += $seconds; };
        $out = $this->runFixture($this->homeFixture(), ['homes' => []], static function () use (&$tick): int { return 1000 + $tick; }, null, null, ['psi' => $psi, 'sleep' => $sleep]);
        $this->assertSame([600, 4, 0, null, 20.0, 3.0, 15.0], [$out['counts']['waited_seconds'], $out['counts']['scanned'], $out['counts']['deferred'], $out['counts']['skipped_reason'],
            $out['counts']['psi_full_avg60_start'], $out['counts']['psi_full_avg60_end'], $out['counts']['psi_full_avg60_max']]);
    }

    public function testHostThatStaysAboveTheLimitWalksNothingAndTheSummarySaysWhy(): void
    {
        $tick = 0;
        $walks = 0;
        $capture = static function (string $cmd, int $t) use (&$walks): array { $walks++; return ['rc' => 0, 'stdout' => '', 'stderr' => '']; };
        $out = $this->runFixture($this->homeFixture(), ['homes' => []], static function () use (&$tick): int { return 1000 + $tick; }, $capture, null, [
            'psi' => self::pmssMakeCallbacks(['psi' => ['avg60' => 50.0, 'total' => 0.0]])['psi'], 'budget' => 1000,
            'sleep' => static function (int $seconds) use (&$tick): void { $tick += $seconds; }]);
        $this->assertSame([0, 2, 2, 'io-pressure'], [$walks, $out['counts']['scanned'], $out['counts']['deferred'], $out['counts']['skipped_reason']], 'orphans are recorded, accounts are not walked');
        $this->assertTrue($out['counts']['waited_seconds'] >= 300);
        $summary = \pmssHomeOwnerScanSummary($this->stateAfter(['homes' => [], 'resolved' => []], $out, 1000 + $tick), 1000 + $tick);
        $this->assertSame(['partial', 'io-pressure'], [$summary['status'], $summary['reason']]);
    }

    public function testPreRepairRecordIgnoresThePressureGate(): void
    {
        $out = $this->runFixture($this->homeFixture(), ['homes' => []], self::pmssMakeCallbacks(['now' => 1000])['now'], null, 'acct', [
            'psi' => self::pmssMakeCallbacks(['psi' => ['avg60' => 99.0, 'total' => 0.0]])['psi'], 'psi_max' => null]);
        $this->assertSame([1, 0, 0, null], [$out['counts']['scanned'], $out['counts']['deferred'], $out['counts']['waited_seconds'], $out['counts']['psi_full_avg60_max']]);
    }

    public function testRunRecordsItsOwnRuntimeEntryRateAndPressure(): void
    {
        $tick = 0;
        $capture = static function (string $cmd, int $t) use (&$tick): array { $tick += 100; return ['rc' => 0, 'stdout' => '', 'stderr' => '']; };
        $psi = static function () use (&$tick): array { return ['avg60' => 2.0, 'total' => (float) ($tick * 10000)]; };
        $out = $this->runFixture($this->homeFixture(), ['homes' => []], static function () use (&$tick): int { return 1000 + $tick; }, $capture, null, ['psi' => $psi]);
        // acct costs two walks (owner, capability) and zero one: 300 s; 2 of the 3 directory homes were walked.
        $this->assertSame([300, 300, 9000, 20.0, 2.0, 2.0, 1.0], [$out['counts']['runtime_seconds'], $out['counts']['walk_seconds'], $out['counts']['home_inodes_used'],
            $out['counts']['entries_per_second_estimate'], $out['counts']['psi_full_avg60_start'], $out['counts']['psi_full_avg60_end'], $out['counts']['psi_full_pct_over_run']]);
        $single = $this->runFixture($this->homeFixture(), ['homes' => []], self::pmssMakeCallbacks(['now' => 1000])['now'], null, 'acct');
        $this->assertSame(null, $single['counts']['home_inodes_used'], 'the inode read is only for full runs');
    }

    public function testSummaryHoldsNoFindingDetailBeyondTheReaderFieldsAndSkipsTheRootPath(): void
    {
        $root = $this->homeFixture();
        $out = $this->runFixture($root, ['homes' => []], self::pmssMakeCallbacks(['now' => 5000])['now'], null, 'acct');
        $summary = \pmssHomeOwnerScanSummary($this->stateAfter(['homes' => [], 'resolved' => []], $out, 5000), 5000);
        $this->assertFalse(strpos(json_encode($summary), $root) !== false, 'the summary never carries the host home root');
        $this->assertSame([['account' => 'acct', 'path_rel' => 'evil', 'owner_uid' => 0, 'kind' => 'root-owned', 'first_seen' => gmdate('c', 5000)]], $summary['findings']);
        $this->assertSame(['acct'], array_keys($out['homes']));
        $this->assertFalse($out['full']);
    }

    public function testSystemEntriesFollowTheSharedHomeFilter(): void
    {
        require_once dirname(__DIR__, 2).'/user/userFilesystem.php';
        $method = new \ReflectionMethod('userFilesystem', 'homeFilterList');
        $method->setAccessible(true);
        foreach ($method->invoke(null) as $name) {
            $this->assertTrue(\pmssHomeOwnerScanIsSystemEntry($name), "{$name} is a system entry for both enumerations");
        }
        $this->assertFalse(\pmssHomeOwnerScanIsSystemEntry('.hidden'));
        $this->assertFalse(\pmssHomeOwnerScanIsSystemEntry('someuser'));
    }

    public function testEachHostGetsAStableOffsetInsideTheWindow(): void
    {
        $offsets = [];
        foreach (['host-a', 'host-b', 'host-c-1', 'host-d-22', ''] as $host) {
            $offset = \pmssHomeOwnerScanOffsetSeconds($host);
            $this->assertTrue($offset >= 0 && $offset < 10800);
            $this->assertSame($offset, \pmssHomeOwnerScanOffsetSeconds($host));
            $offsets[$offset] = true;
        }
        $this->assertTrue(count($offsets) >= 4, 'hosts spread over the window');
        $this->assertSame(0, \pmssHomeOwnerScanOffsetSeconds('host-a', 0));
    }

    public function testAUidZeroAccountIsItsOwnOwnerSoItsHomeDoesNotFloodTheScan(): void
    {
        $root = \pmssHomeOwnerScanAccount('root');
        $this->assertSame([true, 0, 0, [], []], [$root['root'], $root['uid'], $root['gid'], $root['uidRanges'], $root['gidRanges']]);
        $this->assertStringContainsString('-not -uid 0 -printf', \pmssHomeOwnerScanOwnerCommand('/home/x', 0, [], 0, []));
    }

    public function testPreRepairRecordNeverReportsACapabilityItDidNotLookFor(): void
    {
        $cap = ['filecap|bin/magic' => ['fp' => '1000:0:0:f:cap_net_raw=ep', 'first_seen' => 100, 'uid' => 1000, 'class' => 'filecap', 'path' => 'bin/magic']];
        $state = ['homes' => ['acct' => ['scanned_at' => 100, 'complete' => true, 'truncated' => false, 'known' => $cap]]];
        $record = $this->runFixture($this->homeFixture(), $state, self::pmssMakeCallbacks(['now' => 5000])['now'], $this->idle(), 'acct',
            ['options' => ['caps' => false, 'prefix' => ''], 'psi_max' => null]);
        $this->assertSame([[], ['filecap|bin/magic']], [$record['resolved'], array_keys($record['homes']['acct']['known'])], 'the record skips the capability pass, so the capability stays known');
        $full = $this->runFixture($this->homeFixture(), $state, self::pmssMakeCallbacks(['now' => 6000])['now'], $this->idle(), 'acct');
        $this->assertSame(['acct'], array_column($full['resolved'], 'account'), 'a capability pass that ran and found nothing resolves it');
        $unavailable = $this->runFixture($this->homeFixture(), $state, self::pmssMakeCallbacks(['now' => 7000])['now'], static function (string $cmd, int $t): array {
            return ['rc' => strpos($cmd, 'getcap') === false ? 0 : 127, 'stdout' => '', 'stderr' => ''];
        }, 'acct');
        $this->assertSame([[], 'unavailable'], [$unavailable['resolved'], $unavailable['caps']], 'a missing getcap proves nothing either');
    }

    public function testPathTextIsPrintableBoundedAndStableThroughTheStateRoundTrip(): void
    {
        $this->assertSame('bin/Caf\\xe9.mkv', \pmssHomeOwnerScanPathText("bin/Caf\xe9.mkv"));
        $hidden = \pmssHomeOwnerScanPathText('data/Some Private Name.mkv');
        $this->assertTrue(preg_match('#^data/~[0-9a-f]{8}$#', $hidden) === 1 && $hidden !== \pmssHomeOwnerScanPathText('data/Other Private Name.mkv'), 'a name below data/ is a stable hash, never the name');
        $this->assertSame('data', \pmssHomeOwnerScanPathText('data'));
        $this->assertSame('a\\x0ab\\x5cc', \pmssHomeOwnerScanPathText("a\nb\\c"), 'a newline and a backslash are both escaped');
        $long = \pmssHomeOwnerScanPathText('d/'.str_repeat('x', 400));
        $this->assertTrue(strlen($long) <= PMSS_HOME_OWNER_SCAN_PATH_MAX && preg_match('/~[0-9a-f]{8}$/', $long) === 1);
        $this->assertTrue($long !== \pmssHomeOwnerScanPathText('d/'.str_repeat('x', 399).'y'), 'two long names stay two findings');
        // A name that is not valid UTF-8 used to come back from state.json changed, so it was new and resolved on every run.
        $entry = ['kind' => 'o', 'uid' => 0, 'gid' => 0, 'mode' => '644', 'type' => 'f', 'path' => "bin/Caf\xe9.mkv"];
        $finding = \pmssHomeOwnerScanClassify($entry, []);
        $key = \pmssHomeOwnerScanFindingKey($finding);
        $first = \pmssHomeOwnerScanDiff([], [$key => $finding], true, 1000);
        $saved = json_decode((string) \pmssJsonEncodeSafe(['known' => $first['known']], JSON_UNESCAPED_SLASHES), true)['known'];
        $again = \pmssHomeOwnerScanDiff($saved, [$key => $finding], true, 2000);
        $this->assertSame([0, 0, 0], [count($again['new']), count($again['resolved']), count($again['changed'])]);
    }

    public function testSummaryStaysUnderTheReaderLimitWhateverTheFindings(): void
    {
        $homes = [];
        foreach (range(0, 39) as $a) {
            $known = [];
            for ($i = 0; $i < 25; $i++) {
                $known['root-owned|'.$i] = ['fp' => 'x', 'first_seen' => 1000 + $i, 'uid' => 0, 'class' => 'root-owned', 'path' => \pmssHomeOwnerScanPathText('bin/'.str_repeat('p', 400).$i)];
            }
            $homes['acct'.$a] = ['scanned_at' => 500, 'complete' => true, 'truncated' => false, 'known' => $known];
        }
        $resolved = [];
        for ($i = 0; $i < 100; $i++) {
            $resolved[] = ['account' => 'acct'.$i, 'path_rel' => \pmssHomeOwnerScanPathText('old/'.str_repeat('q', 400).$i), 'owner_uid' => 0, 'kind' => 'root-owned', 'first_seen' => gmdate('c', 10), 'resolved_at' => 20];
        }
        $summary = \pmssHomeOwnerScanSummary(['homes' => $homes, 'resolved' => $resolved, 'caps_probe' => 'ok'], 2000);
        $json = (string) json_encode($summary, JSON_UNESCAPED_SLASHES);
        $this->assertTrue(strlen($json) <= PMSS_HOME_OWNER_SCAN_SUMMARY_MAX_BYTES && PMSS_HOME_OWNER_SCAN_SUMMARY_MAX_BYTES < 32768, 'under the 32768 bytes the account-integrity reader accepts');
        $this->assertSame([1000, true], [$summary['findings_count'], $summary['findings_truncated']], 'the totals stay whole while listed rows are dropped');
        $this->assertSame(['root-owned' => 1000], (array) $summary['findings_by_class']);
        $small = \pmssHomeOwnerScanSummary(['homes' => ['a' => ['scanned_at' => 1, 'known' => ['k' => ['fp' => 'x', 'first_seen' => 5, 'uid' => 0, 'class' => 'root-owned', 'path' => 'f']]]], 'resolved' => array_slice($resolved, 0, 3), 'caps_probe' => 'ok'], 2000);
        $this->assertSame([1, 3, false], [count($small['findings']), count($small['resolved_recent']), $small['findings_truncated']], 'a small summary loses nothing');
    }

    public function testSummaryNamesTheLastFullScanAndATruncatedHomeIsNotOk(): void
    {
        $home = static function (bool $truncated): array { return ['a' => ['scanned_at' => 3000, 'complete' => true, 'truncated' => $truncated, 'known' => []]]; };
        $state = ['homes' => $home(false), 'resolved' => [], 'caps_probe' => 'ok', 'last_run' => ['finished_at' => 1500, 'deferred' => 0]];
        $summary = \pmssHomeOwnerScanSummary($state, 9000);
        $this->assertSame([1500, gmdate('c', 1500), 'ok', 9000], [$summary['last_full_scan_epoch'], $summary['last_full_scan_at'], $summary['status'], $summary['generated_epoch']],
            'a record taken at 3000 refreshes the home and generated_at, never the full-scan time');
        $this->assertSame('partial', \pmssHomeOwnerScanSummary(['homes' => $home(true)] + $state, 9000)['status']);
        $this->assertSame(null, \pmssHomeOwnerScanSummary(['homes' => [], 'resolved' => []], 9000)['last_full_scan_epoch']);
    }

    public function testCommittingRunSavesEachHomeWhenDoneAndDiffsAgainstWhatIsSavedNow(): void
    {
        $parts = [];
        $savedNow = ['scanned_at' => 4000, 'complete' => true, 'truncated' => false,
            'known' => ['root-owned|evil' => ['fp' => '0:0:644:f', 'first_seen' => 123, 'uid' => 0, 'class' => 'root-owned', 'path' => 'evil']]];
        $extra = ['saved' => static function (string $name) use ($savedNow): ?array { return $name === 'acct' ? $savedNow : null; },
            'flush' => static function (array $part) use (&$parts): bool { $parts[] = $part; return true; }];
        $out = $this->runFixture($this->homeFixture(), ['homes' => []], self::pmssMakeCallbacks(['now' => 5000])['now'], null, null, $extra);
        $this->assertSame([[], [], []], [$out['homes'], $out['events'], $out['resolved']], 'saved homes are not carried to the final commit');
        $this->assertSame(['acct', 'linked', 'orphan', 'zero'], array_map(static function (array $p): string { return (string) array_key_first($p['homes']); }, $parts));
        $acct = $parts[0];
        $this->assertSame([false, 123], [$acct['full'], $acct['homes']['acct']['known']['root-owned|evil']['first_seen']], 'the record taken since the run began is the baseline, so evil is not new again');
        $this->assertSame([], array_filter($acct['events'], static function (array $e): bool { return $e['event'] === 'home_owner_new'; }));
        $failing = $this->runFixture($this->homeFixture(), ['homes' => []], self::pmssMakeCallbacks(['now' => 5000])['now'], null, null,
            self::pmssMakeCallbacks(['flush' => false]));
        $this->assertSame(['acct', 'linked', 'orphan', 'zero'], array_keys($failing['homes']), 'a home that could not be saved is left for the final commit');
    }

    public function testRootRunCommitPublishesRootOnlyFilesAndUnknownKeepsTheState(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-home-owner-commit-').'/ownership-scan';
        $out = $this->runFixture($this->homeFixture(), ['homes' => []], self::pmssMakeCallbacks(['now' => 7000])['now']);
        // The commit chowns to root, so it runs as root: for real on a root test machine, else inside a user namespace
        // where the caller maps to root (the files then belong to the caller outside it).
        $script = 'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/homeOwnerScan.php'), true).';'
            .'$dir = '.var_export($dir, true).'; $report = ["committed" => pmssHomeOwnerScanCommit($dir, '.var_export($out, true).', 7000)];'
            .'foreach (["summary.json", "state.json", "events.jsonl"] as $file) { $report["files"][$file] = [fileperms($dir."/".$file) & 0777, fileowner($dir."/".$file)]; }'
            .'$report["dir"] = [fileperms($dir) & 0777, fileowner($dir)]; $before = file_get_contents($dir."/state.json");'
            .'$report["unknown"] = pmssHomeOwnerScanUnknown($dir, 8000, "home-not-mounted");'
            .'$summary = json_decode((string) file_get_contents($dir."/summary.json"), true);'
            .'$report["summary"] = [$summary["status"] ?? null, $summary["reason"] ?? null]; $report["stateKept"] = $before === file_get_contents($dir."/state.json");'
            .'echo json_encode($report);';
        $prefix = function_exists('posix_geteuid') && posix_geteuid() === 0 ? '' : 'unshare -Ur ';
        if ($prefix !== '' && $this->pmssExecShellCommand($prefix.'true')['rc'] !== 0) {
            throw new SkipTest('needs root or a user namespace (unshare -Ur) to create root-owned files');
        }
        // PMSS_HOME_DIR keeps a temp dir that lives under a real /home out of the account-home rules, which are not what is tested here.
        $run = $this->pmssExecShellCommand($prefix.$this->pmssBuildInlinePhpCommand($script), ['PMSS_HOME_DIR' => '/srv/pmss-fixture-home']);
        $report = json_decode((string) end($run['lines']), true);
        $this->assertTrue(is_array($report), 'the commit could not run as root (needs root or a user namespace): '.str_replace("\n", ' // ', substr($run['output'], 0, 600)));
        $this->assertTrue($report['committed'], 'commit refused: '.json_encode($report).' '.str_replace("\n", ' // ', substr($run['output'], 0, 900)));
        foreach (['summary.json', 'state.json', 'events.jsonl'] as $file) {
            $this->assertSame([0600, 0], $report['files'][$file], $file.' is private and root-owned');
        }
        $this->assertSame([0700, 0], $report['dir']);
        $this->assertTrue($report['unknown']);
        $this->assertSame(['unknown', 'home-not-mounted'], $report['summary']);
        $this->assertTrue($report['stateKept'], 'an unknown summary leaves the state alone');
    }
}
