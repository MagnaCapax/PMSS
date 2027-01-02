<?php
/** Account file-watch collection with recorded tools and isolated account lookups. @license GPL-3.0-only */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once __DIR__.'/../../user/accountFileWatch.php';
require_once __DIR__.'/../../accountIntegrity/report.php';

class AccountFileWatchTest extends EntrypointFixtureTestCase
{
    /** A pair with raw key bytes and the formatted bpftool fields. */
    private function pair(int $uid = 1000, int $home = 1001, int $seen = 1, int $last = 200, string $comm = 'rtorrent', int $ino = 501): array
    {
        return ['key' => array_map(static function (int $n): string { return sprintf('0x%02x', $n); },
            array_values(unpack('C*', pack('PV4', $ino, $uid, $home, $seen, 0)))),
            'formatted' => ['key' => ['home_ino' => $ino, 'account' => $uid, 'home_uid' => $home, 'seen' => $seen],
                'value' => ['count' => 3, 'first_ns' => 100000000000, 'last_ns' => $last * 1000000000,
                    'pid' => 42, 'comm' => array_values(unpack('V4', str_pad(substr($comm, 0, 16), 16, "\0"))), 'pad' => 0]]];
    }

    /** Fake bpftool records arguments and the summary present when a row is deleted. */
    private function fixture(array $pairs): array
    {
        $root = $this->pmssMakeTempDir('pmss-file-watch-', 0700);
        $this->pmssEnsureDir($root.'/home', 0700);
        $this->pmssEnsureDir($root.'/state/file-watch', 0700);
        $this->pmssWriteFiles($root, ['btf' => 'x', 'lsm' => 'bpf', 'uptime' => '1000.00 0.00',
            'subuid' => "alpha:100000:65536\n1001:200000:65536\n",
            'pairs.json' => json_encode($pairs), 'counters.json' => json_encode([
                ['formatted' => ['key' => 0, 'value' => 7]], ['formatted' => ['key' => 1, 'value' => 8]], ['formatted' => ['key' => 2, 'value' => 9]]])]);
        $this->pmssWriteExecutablePhpFile($root.'/bin/bpftool', <<<'PHP'
$root = getenv('WATCH_FIXTURE');
$args = array_slice($argv, 1);
$summary = $root.'/state/file-watch/summary.json';
$published = is_file($summary) ? json_decode(file_get_contents($summary), true) : null;
if (is_array($published)) $published['rows'] = array_slice($published['rows'] ?? [], 0, 1);
// A batch file is recorded as the commands it holds.
$sets = $args[0] === 'batch' ? array_map(static function ($line) { return explode(' ', $line); }, file($args[2], FILE_IGNORE_NEW_LINES)) : [$args];
if ($args[0] === 'batch' && is_file($root.'/batch-fail')) exit(1);
foreach ($sets as $args) {
file_put_contents($root.'/calls.jsonl', json_encode(['args' => $args, 'published' => $published])."\n", FILE_APPEND);
if ($args[0] === 'prog') {
    mkdir($args[3], 0700, true);
    foreach (['pairs', 'home_root', 'counters', 'file_held_seen'] as $name) file_put_contents($args[3].'/'.$name, '');
} elseif ($args[1] === 'dump') {
    if (is_file($root.'/dump-fail')) exit(1);
    echo file_get_contents($root.'/'.basename($args[3]).'.json');
} elseif ($args[1] === 'update') {
    if (is_file($root.'/home-fail')) {
        if (is_file($root.'/home-once')) unlink($root.'/home-fail');
        exit(1);
    }
    if (is_file($root.'/home-second')) {
        $count = is_file($root.'/updates') ? (int) file_get_contents($root.'/updates') : 0;
        file_put_contents($root.'/updates', (string) ($count + 1));
        if ($count === 1) exit(1);
    }
} elseif ($args[1] === 'delete') {
    $rows = json_decode(file_get_contents($root.'/pairs.json'), true);
    $key = array_slice($args, 5);
    $rows = array_values(array_filter($rows, static function ($row) use ($key) { return $row['key'] !== $key; }));
    file_put_contents($root.'/pairs.json', json_encode($rows));
}
}
PHP
        );
        return [$root, $this->pmssPathPrefixedEnvironment($root.'/bin', [
            'WATCH_FIXTURE' => $root, 'PMSS_TEST_MODE' => '1', 'PMSS_STATE_DIR' => $root.'/state',
            'PMSS_HOME_DIR' => $root.'/home', 'PMSS_FILE_WATCH_PIN' => $root.'/pin',
            'PMSS_BTF_PATH' => $root.'/btf', 'PMSS_SECURITY_LSM_PATH' => $root.'/lsm',
            'PMSS_SUBUID_PATH' => $root.'/subuid', 'PMSS_FILE_WATCH_UPTIME_PATH' => $root.'/uptime',
            'PMSS_JSON_LOG' => $root.'/events.jsonl', 'PMSS_TIMEOUT_FIRE_LOG' => $root.'/timeouts.jsonl',
        ])];
    }

    /** Execute the real collection code with only account lookups and clocks replaced. */
    private function runWatch(array $pairs, string $actions = '$ok = pmssAccountFileWatchPass();', array $options = []): array
    {
        [$root, $env] = $this->fixture($pairs);
        if (!empty($options['missing'])) $this->pmssWriteFile($root.'/lsm', 'capability');
        if (isset($options['pairs_text'])) $this->pmssWriteFile($root.'/pairs.json', $options['pairs_text']);
        if (isset($options['counters_text'])) $this->pmssWriteFile($root.'/counters.json', $options['counters_text']);
        foreach (['dump-fail', 'home-fail', 'batch-fail'] as $flag) {
            if (!empty($options[$flag])) $this->pmssWriteFile($root.'/'.$flag, '1');
        }
        $setup = 'require_once '.var_export($this->pmssRepoPath('scripts/lib/user/accountFileWatch.php'), true).';'
            .'$root = '.var_export($root, true).';'.<<<'PHP'
$GLOBALS['names'] = [1000 => 'alpha', 1001 => 'bravo'];
$GLOBALS['homes'] = ['/fixture/alpha' => 500, '/fixture/bravo' => 501];
$GLOBALS['timeouts'] = [];
function posix_getpwuid($uid) {
    if ($uid < 1000) return \posix_getpwuid($uid);
    $name = $GLOBALS['names'][$uid] ?? null;
    return $name === null ? false : ['uid' => $uid, 'name' => $name, 'dir' => '/fixture/'.$name];
}
function posix_getpwnam($name) {
    $uid = array_search($name, $GLOBALS['names'], true);
    return $uid === false ? false : posix_getpwuid($uid);
}
function lstat($path) {
    return isset($GLOBALS['homes'][$path]) ? ['ino' => $GLOBALS['homes'][$path], 'uid' => 1000] : \lstat($path);
}
function time() { return 1700000000; }
function microtime($float = false) { return 1700000000.5; }
function pmssCommandCapture($command, $timeout) {
    $GLOBALS['timeouts'][] = $timeout;
    return \pmssCommandCapture($command, $timeout);
}
function pmssPrepareCliEntrypoint($rootRequired) { $GLOBALS['rootRequired'] = $rootRequired; }
function pmssRunCliEntrypointWithArgv(...$args) {}
PHP;
        $script = $this->pmssLibraryFixture('FileWatchFixture', [
            'scripts/lib/user/accountFileWatchRows.php', 'scripts/lib/user/accountFileWatch.php'], $setup);
        $script .= $this->pmssEntrypointFileSource('scripts/cron/accountFileWatch.php');
        $script .= 'ob_start();'.$actions.<<<'PHP'
$output = ob_get_clean();
clearstatcache();
$path = $root.'/state/file-watch/summary.json';
$raw = is_file($path) ? file_get_contents($path) : '';
$calls = is_file($root.'/calls.jsonl') ? array_map(static function ($line) { return json_decode($line, true); }, file($root.'/calls.jsonl', FILE_IGNORE_NEW_LINES)) : [];
echo json_encode(['ok' => $ok, 'summary' => json_decode($raw, true), 'raw' => $raw, 'output' => $output, 'calls' => $calls,
    'mode' => is_file($path) ? fileperms($path) & 0777 : null, 'dir_mode' => fileperms(dirname($path)) & 0777,
    'uid' => is_file($path) ? fileowner($path) : null, 'current_uid' => \posix_geteuid(),
    'pin' => is_dir($root.'/pin'), 'timeouts' => $GLOBALS['timeouts'], 'extra' => $extra ?? ['home' => stat($root.'/home')]]);
PHP;
        return $this->pmssExecInlinePhpJson($script, $env);
    }

    private function deletes(array $run): array
    {
        return array_values(array_filter($run['calls'], static function (array $call): bool { return $call['args'][1] === 'delete'; }));
    }

    public function testCrossingPublishesExactRowCountersModesAndThenDeletes(): void
    {
        $pair = $this->pair();
        $run = $this->runWatch([$pair]);
        $expected = ['account' => 'alpha', 'account_uid' => 1000, 'home' => 'bravo', 'home_uid' => 1001,
            'how' => 'open', 'kind' => 'crossing', 'count' => 3, 'first_epoch' => 1699999100,
            'last_epoch' => 1699999200, 'pid' => 42, 'program' => 'rtorrent'];
        $this->assertSame(true, $run['ok']);
        $this->assertSame([$expected], $run['summary']['rows']);
        $this->pmssAssertArraySubsetSame(['schema' => 1, 'status' => 'on', 'reason' => null, 'checked_epoch' => 1700000000,
            'pass_ms' => 0, 'not_stored' => 7, 'too_deep' => 8, 'own_seen' => 9, 'rows_total' => 1], $run['summary']);
        $this->assertMatches('/^[0-9a-f]{64}$/', $run['summary']['object']);
        $this->assertSame([0600, 0700, $run['current_uid']], [$run['mode'], $run['dir_mode'], $run['uid']]);
        $delete = $this->deletes($run);
        $this->assertSame(1, count($delete));
        $this->assertSame([$expected], $delete[0]['published']['rows']);
        $this->assertSame($pair['key'], array_slice($delete[0]['args'], 5));
        $this->assertSame('file-watch status=on new=1 rows=1 crossing=1 home-owner=0'."\n", $run['output']);
        foreach ($run['timeouts'] as $timeout) $this->assertTrue($timeout > 0);
        // The home-root update carries a 64-bit inode, the converted device and four zero bytes.
        $update = $run['calls'][1]['args'];
        $this->assertSame(['map', 'update', 'pinned'], array_slice($update, 0, 3));
        $this->assertSame(['key', '0', '0', '0', '0', 'value'], array_slice($update, 4, 6));
        $this->assertSame(16, count(array_slice($update, 10)));
        $this->assertSame(['0x00', '0x00', '0x00', '0x00'], array_slice($update, -4));
        $packed = implode('', array_map(static function (string $byte): string { return chr(hexdec($byte)); }, array_slice($update, 10)));
        $decoded = unpack('Vlow/Vhigh/Vdev/Vpad', $packed);
        $this->assertSame($run['extra']['home']['ino'], ($decoded['high'] << 32) | $decoded['low']);
        $this->assertSame(\pmssAccountFileWatchDevice($run['extra']['home']['dev']), $decoded['dev']);
    }

    public function testOpenAndHeldRemainSeparate(): void
    {
        $run = $this->runWatch([$this->pair(), $this->pair(1000, 1001, 2, 201)]);
        $this->assertSame(['held', 'open'], array_column($run['summary']['rows'], 'how'));
        $this->assertSame([3, 3], array_column($run['summary']['rows'], 'count'));
    }

    public function testTwoPassesAddCountsAndRetainTheLatestProcess(): void
    {
        $next = $this->pair(1000, 1001, 1, 300, 'rclone');
        $next['formatted']['value']['pid'] = 99;
        $next['formatted']['value']['first_ns'] = 150000000000;
        $run = $this->runWatch([$this->pair()], '$ok = pmssAccountFileWatchPass();'
            .'file_put_contents($root."/pairs.json", '.var_export(json_encode([$next]), true).');'
            .'$ok = pmssAccountFileWatchPass() && $ok;');
        $row = $run['summary']['rows'][0];
        $this->assertSame([6, 1699999100, 1699999300, 99, 'rclone'], [$row['count'], $row['first_epoch'], $row['last_epoch'], $row['pid'], $row['program']]);
        $this->assertSame(1, substr_count($run['output'], "\n"));
    }

    public function testReusedIdKeepsTheOldNameAndCreatesANewRow(): void
    {
        $run = $this->runWatch([$this->pair()], '$ok = pmssAccountFileWatchPass();'
            .'$GLOBALS["names"][1000] = "charlie";'
            .'file_put_contents($root."/pairs.json", '.var_export(json_encode([$this->pair(1000, 1001, 1, 201)]), true).');'
            .'$ok = pmssAccountFileWatchPass() && $ok;');
        $this->assertSame(['charlie', 'alpha'], array_column($run['summary']['rows'], 'account'));
        $this->assertSame([3, 3], array_column($run['summary']['rows'], 'count'));
    }

    public function testSubordinateNameAndNumericOwnerResolveAndOwnRowsAreDropped(): void
    {
        $run = $this->runWatch([$this->pair(100002), $this->pair(200001), $this->pair(300000, 1001, 1, 199)]);
        $this->assertSame(['alpha', '#300000'], array_column($run['summary']['rows'], 'account'));
        $this->assertSame([1000, 300000], array_column($run['summary']['rows'], 'account_uid'));
        $this->assertSame(3, count($this->deletes($run)));
    }

    public function testOwnHomeUnderAnotherOwnerIsHomeOwnerAlsoAfterItsOwnerIsPutRight(): void
    {
        // Folder 500 is alpha's own home; the fixture's lstat already shows the right owner again.
        $run = $this->runWatch([$this->pair(1000, 1001, 1, 200, 'rtorrent', 500)]);
        $this->assertSame(['home-owner'], array_column($run['summary']['rows'], 'kind'));
        $this->assertSame('file-watch status=on new=1 rows=1 crossing=0 home-owner=1'."\n", $run['output']);
    }

    public function testCrossingStaysItsOwnRowBesideANewerHomeOwnerRow(): void
    {
        $run = $this->runWatch([$this->pair()], '$ok = pmssAccountFileWatchPass();'
            .'file_put_contents($root."/pairs.json", '.var_export(json_encode([$this->pair(1000, 1001, 1, 300, 'rtorrent', 500)]), true).');'
            .'$ok = pmssAccountFileWatchPass() && $ok;');
        $this->assertSame(['home-owner', 'crossing'], array_column($run['summary']['rows'], 'kind'));
        $this->assertSame([3, 3], array_column($run['summary']['rows'], 'count'));
        $this->assertSame(1699999200, $run['summary']['rows'][1]['last_epoch']);
    }

    public function testProcessBytesAreNeverPublished(): void
    {
        $raw = "rtorrent\x01\xff";
        $run = $this->runWatch([$this->pair(1000, 1001, 1, 200, $raw)]);
        $this->assertSame('other', $run['summary']['rows'][0]['program']);
        $this->assertStringNotContainsString($raw, $run['raw'].$run['output']);
        $this->assertStringNotContainsString('rtorrent', $run['raw'].$run['output']);
    }

    public function testNewestHundredRowsFitTheReaderBound(): void
    {
        $pairs = [];
        for ($i = 0; $i < 110; $i++) $pairs[] = $this->pair(2000 + $i, 1001, 1, 200 + $i);
        $run = $this->runWatch($pairs);
        $this->assertSame([100, 110], [count($run['summary']['rows']), $run['summary']['rows_total']]);
        $this->assertSame('#2109', $run['summary']['rows'][0]['account']);
        $this->assertSame('#2010', $run['summary']['rows'][99]['account']);
        $this->assertTrue(strlen($run['raw']) < 32768);
        $this->assertSame(110, count($this->deletes($run)));
    }

    public function testLongNamesKeepTheEncodedSummaryWithinTheByteBound(): void
    {
        $pairs = [];
        for ($i = 0; $i < 100; $i++) $pairs[] = $this->pair(2000 + $i, 1001, 1, 200 + $i);
        $run = $this->runWatch($pairs, 'for ($i = 0; $i < 100; $i++) $GLOBALS["names"][2000 + $i] = str_repeat("a", 200).$i; $ok = pmssAccountFileWatchPass();');
        $this->assertSame(true, $run['ok']);
        $this->assertSame(100, $run['summary']['rows_total']);
        $this->assertTrue(count($run['summary']['rows']) < 100);
        $this->assertTrue(strlen($run['raw']) <= 32768);
        $this->assertSame(str_repeat('a', 200).'99', $run['summary']['rows'][0]['account']);
    }

    public function testMalformedAndFailedDumpsKeepSavedRowsAndDeleteNothingMore(): void
    {
        foreach (['not-json', '{}', 'null', '[false]'] as $bad) {
            $run = $this->runWatch([$this->pair()], '$ok = pmssAccountFileWatchPass();'
                .'file_put_contents($root."/pairs.json", '.var_export($bad, true).'); $ok = pmssAccountFileWatchPass();');
            $this->assertSame(false, $run['ok']);
            $this->assertSame(['unavailable', 'read-failed', 1], [$run['summary']['status'], $run['summary']['reason'], count($run['summary']['rows'])]);
            $this->assertSame(1, count($this->deletes($run)));
        }
        foreach ([['dump-fail' => true], ['counters_text' => '{}'], ['counters_text' => '[]']] as $options) {
            $run = $this->runWatch([$this->pair()], '$ok = pmssAccountFileWatchPass();', $options);
            $this->assertSame([false, 'read-failed', []], [$run['ok'], $run['summary']['reason'], $this->deletes($run)]);
        }
    }

    public function testMissingToolOrLoaderPrerequisitePublishesLoadFailed(): void
    {
        $run = $this->runWatch([], 'unlink($root."/bin/bpftool");'
            .'foreach (["sh" => "/bin/sh", "dirname" => "/usr/bin/dirname", "rm" => "/bin/rm"] as $name => $target) symlink($target, $root."/bin/".$name);'
            .'putenv("PATH=".$root."/bin"); $ok = pmssAccountFileWatchPass();');
        $this->assertSame([false, 'unavailable', 'load-failed'], [$run['ok'], $run['summary']['status'], $run['summary']['reason']]);
        $run = $this->runWatch([], '$ok = pmssAccountFileWatchPass();', ['missing' => true]);
        $this->assertSame('load-failed', $run['summary']['reason']);
    }

    public function testHomeStatOrMapUpdateFailureIsUnavailable(): void
    {
        $run = $this->runWatch([], 'putenv("PMSS_HOME_DIR=".$root."/absent"); $ok = pmssAccountFileWatchPass();');
        $this->assertSame([false, 'home-unreadable'], [$run['ok'], $run['summary']['reason']]);
        $run = $this->runWatch([], '$ok = pmssAccountFileWatchPass();', ['home-fail' => true]);
        $this->assertSame([false, 'home-unreadable'], [$run['ok'], $run['summary']['reason']]);
    }

    public function testIteratorReadFailureKeepsThePreviousRows(): void
    {
        $run = $this->runWatch([$this->pair()], '$ok = pmssAccountFileWatchPass();'
            .'unlink($root."/pin/file_held_seen"); $ok = pmssAccountFileWatchPass();');
        $this->assertSame([false, 'unavailable', 'read-failed', 1],
            [$run['ok'], $run['summary']['status'], $run['summary']['reason'], count($run['summary']['rows'])]);
        $this->assertSame(1, count($this->deletes($run)));
    }

    public function testFailedPublishDeletesNothing(): void
    {
        $run = $this->runWatch([$this->pair()], 'mkdir($root."/state/file-watch/summary.json"); $ok = pmssAccountFileWatchPass();');
        $this->assertSame(false, $run['ok']);
        $this->assertSame([], $this->deletes($run));
    }

    public function testFailedDeleteKeepsTheSummaryFailsThePassAndLeavesNoBatchFile(): void
    {
        foreach ([[['batch-fail' => true], false], [[], true]] as [$options, $ok]) {
            $run = $this->runWatch([$this->pair()], '$ok = pmssAccountFileWatchPass(); $extra = glob($root."/state/file-watch/*");', $options);
            $this->assertSame([$ok, 1], [$run['ok'], count($run['summary']['rows'])]);
            $this->assertSame(['summary.json'], array_map('basename', $run['extra']));
        }
    }

    public function testChangedRecordedObjectHashReloads(): void
    {
        $run = $this->runWatch([], '$ok = pmssAccountFileWatchPass();'
            .'$old = json_decode(file_get_contents($root."/state/file-watch/summary.json"), true);'
            .'$old["object"] = str_repeat("0", 64); file_put_contents($root."/state/file-watch/summary.json", json_encode($old));'
            .'$ok = pmssAccountFileWatchPass() && $ok;');
        $loads = array_filter($run['calls'], static function ($call) { return $call['args'][0] === 'prog'; });
        $this->assertSame(2, count($loads));
        $this->assertSame(true, $run['ok']);
    }

    public function testStopRemovesPinsKeepsRowsAndPublishesOff(): void
    {
        $run = $this->runWatch([$this->pair()], '$ok = pmssAccountFileWatchPass(); $ok = pmssAccountFileWatchStop() && $ok;');
        $this->assertSame([true, false, 'off', null, 1], [$run['ok'], $run['pin'], $run['summary']['status'], $run['summary']['reason'], count($run['summary']['rows'])]);
    }

    public function testDamagedSummaryIsAFirstPass(): void
    {
        foreach (['not json', '{"schema":1,"rows":[false]}', '{"schema":1,"rows":[{"account":[]}]}'] as $saved) {
            $run = $this->runWatch([$this->pair()], 'file_put_contents($root."/state/file-watch/summary.json", '.var_export($saved, true).'); $ok = pmssAccountFileWatchPass();');
            $this->assertSame([true, 1, 3], [$run['ok'], count($run['summary']['rows']), $run['summary']['rows'][0]['count']]);
        }
    }

    public function testCronRunsTwoPassesAndUsesTheLastResult(): void
    {
        $run = $this->runWatch([$this->pair()], '$ok = pmssAccountFileWatchMain(["accountFileWatch.php"]); $extra = $GLOBALS["rootRequired"];');
        $this->assertSame([0, true], [$run['ok'], $run['extra']]);
        $dumps = array_filter($run['calls'], static function ($call) { return $call['args'][1] === 'dump'; });
        $this->assertSame(4, count($dumps));
        $this->assertSame(3, $run['summary']['rows'][0]['count']);
        $run = $this->runWatch([], '$ok = pmssAccountFileWatchMain(["accountFileWatch.php"]);', ['dump-fail' => true]);
        $this->assertSame(1, $run['ok']);
        $run = $this->runWatch([], 'file_put_contents($root."/home-once", "1"); $ok = pmssAccountFileWatchMain(["accountFileWatch.php"]);', ['home-fail' => true]);
        $this->assertSame([0, 'on'], [$run['ok'], $run['summary']['status']]);
        $run = $this->runWatch([], 'file_put_contents($root."/home-second", "1"); $ok = pmssAccountFileWatchMain(["accountFileWatch.php"]);');
        $this->assertSame([1, 'unavailable'], [$run['ok'], $run['summary']['status']]);
    }

    public function testHeldLockLeavesQuietlyWithoutChangingState(): void
    {
        [$root, $env] = $this->fixture([]);
        $lock = \pmssHomeOwnerScanLock($root.'/state/file-watch', 0);
        $this->assertTrue(is_resource($lock));
        $this->pmssWriteFile($root.'/state/file-watch/summary.json', 'unchanged');
        try {
            // The real lock helper runs in the child, without its one-second pause.
            $script = $this->pmssLibraryFixture('FileWatchBusy', 'scripts/lib/user/homeOwnerScanState.php',
                'function sleep($seconds) {}'
                .'function pmssPrepareCliEntrypoint($root) {} function pmssRunCliEntrypointWithArgv(...$args) {}');
            $script .= $this->pmssEntrypointFileSource('scripts/cron/accountFileWatch.php')
                .'exit(pmssAccountFileWatchMain(["accountFileWatch.php"]));';
            $run = $this->pmssExecInlinePhp($script, $env);
            $this->assertSame([0, ''], [$run['rc'], $run['output']]);
            $this->assertSame('unchanged', file_get_contents($root.'/state/file-watch/summary.json'));
            $this->assertTrue(!file_exists($root.'/calls.jsonl'));
        } finally {
            fclose($lock);
        }
    }

    public function testHelpAndStopUseTheCommandInterface(): void
    {
        $run = $this->runWatch([], '$ok = pmssAccountFileWatchMain(["accountFileWatch.php", "--help"]);');
        $this->assertSame([0, "Usage: accountFileWatch.php [--stop|--help]\n", []], [$run['ok'], $run['output'], $run['calls']]);
        $run = $this->runWatch([], '$ok = pmssAccountFileWatchMain(["accountFileWatch.php", "--stop"]);');
        $this->assertSame([0, 'off'], [$run['ok'], $run['summary']['status']]);
    }

    public function testDeviceEncodingIncludesLargeMinorAndMajorFields(): void
    {
        foreach ([[0, 0], [0x801, 0x800001], [0x103, 0x100003], [0x100001, 257],
            [0x123abc45, 0xabc12345], [0xffffffff, 0xffffffff], [0x100000000000, 0]] as $case) {
            $this->assertSame($case[1] & 0xffffffff, \pmssAccountFileWatchDevice($case[0]));
        }
    }

    public function testReportCarriesTheOptionalBoundedSummaryAndTextLine(): void
    {
        [$root] = $this->fixture([]);
        $options = ['file_watch_path' => $root.'/file-watch.json', 'passwd_path' => $root.'/passwd',
            'user_log_dir' => $root.'/users', 'shared_log_dir' => $root.'/logs', 'auth_logs' => [],
            'ownership_path' => $root.'/ownership.json', 'consistency' => static function (): array { return []; }];
        $this->assertSame(null, \pmssAccountIntegrityReport($options)['file_watch']);
        $this->pmssWriteFile($root.'/file-watch.json', '{"schema":1,"status":"off","rows":[]}');
        touch($root.'/file-watch.json', 1700000000);
        $report = \pmssAccountIntegrityReport($options);
        $this->assertSame(['mtime' => 1700000000, 'summary' => ['schema' => 1, 'status' => 'off', 'rows' => []]], $report['file_watch']);
        $this->assertSame(1, $report['schema']);
        $this->assertStringContainsString('file watch: present', \pmssAccountIntegrityRenderText($report));
        foreach (['not json' => 'not_json', str_repeat('x', 32769) => 'too_large'] as $text => $error) {
            $this->pmssWriteFile($root.'/file-watch.json', $text);
            $this->assertSame(['error' => $error], \pmssAccountIntegrityReport($options)['file_watch']['summary']);
        }
    }

    public function testPresentUnreadableSummaryAddsFileWatchToPartial(): void
    {
        [$root, $env] = $this->fixture([]);
        $this->pmssWriteFile($root.'/file-watch.json', '{}');
        $setup = 'require_once '.var_export($this->pmssRepoPath('scripts/lib/accountIntegrity/report.php'), true).';'.<<<'PHP'
function pmssAccountIntegrityTailRead($path, $cap) {
    if ($path === getenv('WATCH_FIXTURE').'/file-watch.json') return null;
    return \pmssAccountIntegrityTailRead($path, $cap);
}
PHP;
        $script = $this->pmssLibraryFixture('FileWatchReport', [
            'scripts/lib/accountIntegrity/collection.php', 'scripts/lib/accountIntegrity/report.php'], $setup);
        $script .= <<<'PHP'
$root = getenv('WATCH_FIXTURE');
echo json_encode(pmssAccountIntegrityReport(['file_watch_path' => $root.'/file-watch.json',
    'ownership_path' => $root.'/ownership.json', 'passwd_path' => $root.'/passwd',
    'user_log_dir' => $root.'/users', 'shared_log_dir' => $root.'/logs', 'auth_logs' => [],
    'consistency' => static function () { return []; }]));
PHP;
        $report = $this->pmssExecInlinePhpJson($script, $env);
        $this->assertSame(null, $report['file_watch']);
        $this->assertTrue(in_array('file_watch', $report['partial'], true));
    }

    public function testReportTestRootReadsFileWatchBesideOwnership(): void
    {
        [$root] = $this->fixture([]);
        $this->pmssWriteFile($root.'/file-watch.json', '{"schema":1,"status":"on","rows":[]}');
        $this->pmssWithEnv(['PMSS_TEST_MODE' => '1', 'PMSS_ACCOUNT_INTEGRITY_TEST_ROOT' => $root], function (): void {
            $report = \pmssAccountIntegrityReport();
            $this->assertSame(['schema' => 1, 'status' => 'on', 'rows' => []], $report['file_watch']['summary']);
        });
    }

    public function testLoaderDefaultInvocationKeepsItsExactArguments(): void
    {
        [$root, $env] = $this->fixture([]);
        $bpf = dirname(__DIR__, 2).'/update/systemPrep/bpf';
        foreach (['socket-privacy-load.sh', 'sockdiag_filter.bpf.o', 'sockdiag_filter.bpf.o.sha256'] as $file) {
            $this->pmssWriteFile($root.'/bpf/'.$file, file_get_contents($bpf.'/'.$file));
        }
        $env['PMSS_SOCKET_PRIVACY_PIN'] = $root.'/pin';
        $run = $this->pmssExecArgvCommand(['sh', $root.'/bpf/socket-privacy-load.sh'], $env);
        $this->assertSame(0, $run['rc']);
        $calls = file($root.'/calls.jsonl', FILE_IGNORE_NEW_LINES);
        $this->assertSame(1, count($calls));
        $this->assertSame(['prog', 'loadall', $root.'/bpf/sockdiag_filter.bpf.o', $root.'/pin', 'autoattach', 'pinmaps', $root.'/pin'], json_decode($calls[0], true)['args']);
    }
}
