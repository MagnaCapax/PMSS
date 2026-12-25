<?php
/** Guard scripts/lib/user/watchdogSnapshot.php and its two cron consumers with temporary proc fixtures. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

class WatchdogProcessSnapshotTest extends EntrypointFixtureTestCase
{
    /** @param array<int,array{0:string,1?:int,2?:string,3?:string}> $tasks PID => name, euid, state, cmdline. */
    private function procFixture(array $tasks): string
    {
        $proc = $this->pmssMakeTempDir('watchdog-snapshot-proc-');
        foreach ($tasks as $pid => $task) $this->procTask($proc, $pid, ...$task);
        return $proc;
    }

    private function procTask(string $proc, int $pid, string $name, int $euid = 1001, string $state = 'S (sleeping)', string $cmdline = ''): void
    {
        if (!is_dir($proc.'/'.$pid)) mkdir($proc.'/'.$pid);
        // Real and effective uid differ on purpose: pgrep -u selects the effective one.
        $this->pmssWriteFile($proc.'/'.$pid.'/status', "Name:\t".$name."\nUmask:\t0022\nState:\t".$state."\nTgid:\t".$pid
            ."\nUid:\t0\t".$euid."\t".$euid."\t".$euid."\nGid:\t0\t0\t0\t0\n");
        $this->pmssWriteFile($proc.'/'.$pid.'/cmdline', $cmdline);
    }

    /** Run one expression against the real module with account fixtur01 as uid 1001. */
    private function observe(string $expression, array $values)
    {
        return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('WatchdogSnapshotFixture', 'scripts/lib/rtorrent/processInspection.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'.<<<'PHP'
function pmssValidateUsername($name) { return $name === 'fixtur01' || $name === 'missing1'; }
function pmssUserAccountLookup($name) { return $name === 'fixtur01' ? ['uid' => 1001] : null; }
function file_get_contents(...$args) {
    $data = \file_get_contents(...$args);
    if ($args[0] === ($GLOBALS['reuse'][0] ?? '')) \file_put_contents($GLOBALS['reuse'][1], $GLOBALS['reuse'][2]);
    return $data;
}
function exec(...$args) { throw new \RuntimeException('snapshot helpers must not start a process'); }
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/user/watchdogSnapshot.php', 'WatchdogSnapshotFixture'), ['processRows.php'])
            .'extract('.var_export($values, true).');echo json_encode(['.$expression.']);')[0];
    }

    public function testReadGroupsByEffectiveUidAndSkipsMalformedTasks(): void
    {
        $proc = $this->procFixture([7 => ['lighttpd'], 8 => ['rtorrent main'], 9 => ['php-cgi', 1002],
            // The kernel escapes a newline in the name; it must not be read as another field.
            10 => ['x\nUid:\t0\t0\t'], 11 => ["bad\0name"], 12 => ['short']]);
        file_put_contents($proc.'/12/status', "Name:\tshort\nState:\tS (sleeping)\n");
        mkdir($proc.'/13');
        mkdir($proc.'/self');
        mkdir($proc.'/0');
        $this->assertSame([1001 => [7 => 'lighttpd', 8 => 'rtorrent main', 10 => 'x\nUid:\t0\t0\t'], 1002 => [9 => 'php-cgi']],
            array_map(static function (array $rows): array { ksort($rows); return $rows; },
                $this->observe('pmssUserWatchdogSnapshotRead($proc)', ['proc' => $proc])));
        $this->assertSame([], $this->observe('pmssUserWatchdogSnapshotRead($proc)', ['proc' => $proc.'/absent']));
    }

    public function testMatchesCountOnlyWhileEveryPidIsStillTheSameLiveTask(): void
    {
        $snapshot = [1001 => [7 => 'php-cgi', 8 => 'php-cgi', 9 => 'rtorrent main'], 1002 => [20 => 'lighttpd']];
        foreach ([
            'unchanged' => [[], '/php-cgi/', [7, 8]],
            'name with a space' => [[], '/^rtorrent/', [9]],
            'exact name' => [[], '/^rtorrent$/D', []],
            'other account only' => [[], '/^lighttpd$/D', []],
            'one vanished' => [[8 => null], '/php-cgi/', []],
            'one zombie' => [[8 => ['php-cgi', 1001, 'Z (zombie)']], '/php-cgi/', []],
            'pid reused by another account' => [[8 => ['php-cgi', 1002]], '/php-cgi/', []],
            'pid reused under another name' => [[8 => ['bash']], '/php-cgi/', []],
            'uninterruptible is live' => [[8 => ['php-cgi', 1001, 'D (disk sleep)']], '/php-cgi/', [7, 8]],
            'unmatched zombie is ignored' => [[9 => ['rtorrent main', 1001, 'Z (zombie)']], '/php-cgi/', [7, 8]],
        ] as $name => [$changes, $pattern, $expected]) {
            $proc = $this->procFixture([7 => ['php-cgi'], 8 => ['php-cgi'], 9 => ['rtorrent main'], 20 => ['lighttpd', 1002]]);
            foreach ($changes as $pid => $task) {
                if ($task === null) unlink($proc.'/'.$pid.'/status');
                else $this->procTask($proc, $pid, ...$task);
            }
            $values = ['snapshot' => $snapshot, 'pattern' => $pattern, 'proc' => $proc];
            $this->assertSame($expected, $this->observe('pmssUserWatchdogSnapshotPids($snapshot, "fixtur01", $pattern, $proc)', $values), $name);
        }
        foreach (['missing1', '../root', ''] as $user) {
            $this->assertSame([], $this->observe('pmssUserWatchdogSnapshotPids($snapshot, $user, "/./", $proc)',
                ['snapshot' => $snapshot, 'user' => $user, 'proc' => $proc]), $user);
        }
    }

    public function testRtorrentSnapshotAnswersOnlyForTheHealthyShape(): void
    {
        $healthy = [5 => ['screen', 1001, 'S', "SCREEN\0-S\0rtorrent\0-fa\0-d\0-m\0./.rtorrentExecute.php\0"],
            6 => ['php', 1001, 'S', "php\0./.rtorrentExecute.php\0"], 7 => ['rtorrent main', 1001, 'S', "rtorrent\0"],
            8 => ['php-cgi', 1001, 'S', "/usr/bin/php-cgi\0"]];
        $executor = ['php' => [6], 'screen' => [5], 'all' => [5, 6]];
        foreach ([
            'healthy' => [[], ['executor' => $executor, 'rtorrent' => [7]]],
            'second rTorrent' => [[9 => ['rtorrent main']], null],
            'no rTorrent' => [[7 => ['bash']], null],
            'zombie rTorrent' => [[7 => ['rtorrent main', 1001, 'Z (zombie)']], null],
            'second executor' => [[9 => ['php', 1001, 'S', "php\0./.rtorrentExecute.php\0"]], null],
            'no executor' => [[6 => ['php', 1001, 'S', "php\0other.php\0"]], null],
            'no screen' => [[5 => ['bash']], null],
            // A command that only names the script is no executor (ADR 0251 amendment).
            'unrelated php' => [[9 => ['php', 1001, 'S', "php\0x.php\0--exclude=/.rtorrentExecute.php\0"]],
                ['executor' => $executor, 'rtorrent' => [7]]],
            // ps prints a blank name as nothing, so the decoder reads the first argument as the name.
            'second executor without a name' => [[9 => ['', 1001, 'S', "php\0./.rtorrentExecute.php\0"]], null],
            'second executor with a padded name' => [[9 => [' php', 1001, 'S', "php\0./.rtorrentExecute.php\0"]], null],
            'long command line' => [[9 => ['php', 1001, 'S', "php\0".str_repeat('x', 4092)]], null],
            'command line below the limit' => [[9 => ['php', 1001, 'S', "php\0".str_repeat('x', 4091)]],
                ['executor' => $executor, 'rtorrent' => [7]]],
            'another account' => [[9 => ['rtorrent main', 1002]], ['executor' => $executor, 'rtorrent' => [7]]],
        ] as $name => [$changes, $expected]) {
            $proc = $this->procFixture($changes + $healthy);
            $actual = $this->observe('rtorrentProcessHealthyFromSnapshot(pmssUserWatchdogSnapshotRead($proc), "fixtur01", $proc)', ['proc' => $proc]);
            // Directory order decides row order; only the PID sets matter.
            if (is_array($actual)) sort($actual['executor']['all']);
            $this->assertSame($expected, $actual, $name);
        }
    }

    public function testCommandLineReadsAreBoundedAndTiedToTheSameTask(): void
    {
        $tasks = [5 => ['screen', 1001, 'S', "SCREEN\0./.rtorrentExecute.php\0"], 6 => ['php', 1001, 'S', "php\0./.rtorrentExecute.php\0"],
            7 => ['rtorrent main'], 9 => ['php']];
        $proc = $this->procFixture($tasks);
        // The read stops at its limit whatever the size; a sparse file keeps the fixture small.
        $handle = fopen($proc.'/9/cmdline', 'c');
        ftruncate($handle, 1 << 30);
        fclose($handle);
        $this->assertSame([null, true], $this->observe('[rtorrentProcessHealthyFromSnapshot(pmssUserWatchdogSnapshotRead($proc), "fixtur01", $proc), '
            .'memory_get_peak_usage() < 64 << 20]', ['proc' => $proc]));

        // The PID passes to another account while its command line is read.
        unset($tasks[9]);
        $proc = $this->procFixture($tasks);
        $status = str_replace('1001', '1002', file_get_contents($proc.'/6/status'));
        $this->assertSame(null, $this->observe('rtorrentProcessHealthyFromSnapshot(pmssUserWatchdogSnapshotRead($proc), "fixtur01", $proc)',
            ['proc' => $proc, 'reuse' => [$proc.'/6/cmdline', $proc.'/6/status', $status]]));
    }

    /** Run one whole cron for account fixtur01 with its helpers recorded; returns the live probes and the actions taken. */
    private function cronRun(string $path, array $values, string $stubs): array
    {
        $run = $this->pmssExecInlinePhp('namespace WatchdogSnapshotCronFixture;extract('.var_export($values, true).');'.<<<'PHP'
$live = $actions = [];
register_shutdown_function(static function () { echo "\n@@".json_encode([$GLOBALS['live'], $GLOBALS['actions']]); });
function pmssCronLockAcquire(...$args) { return true; }
function pmssUserServicesParked(...$args) { return false; }
function pmssUserWatchdogBackoffActive(...$args) { return false; }
function pmssUserLog(...$args) {}
function is_dir($path) { return true; }
function is_link($path) { return false; }
function pmssUserWatchdogSnapshotRead() { return $GLOBALS['snapshot']; }
PHP
            .$stubs.'eval('.var_export('namespace WatchdogSnapshotCronFixture;'.$this->pmssEntrypointFileSource($path), true).');',
            // The lighttpd cron reads the backoff markers of its accounts: keep that read in a temporary runtime directory.
            ['PMSS_RUNTIME_DIR' => $this->pmssMakeTempDir('pmss-snapshot-cron-runtime-')]);
        $this->assertSame(0, $run['rc'], $run['output']);
        return $this->pmssDecodeJsonArray(substr($run['output'], (int) strrpos($run['output'], '@@') + 2), $run['output']);
    }

    public function testLighttpdCronStartsOnlyWhatALiveProbeConfirmsMissing(): void
    {
        $all = ['php-cgi' => [8, 9], 'lighttpd' => [7, 6]];
        foreach ([
            'healthy asks nothing' => [$all, false, 0.0, [[], [['socket check', true], ['ensure', true]]]],
            // The oldest snapshot start time (6.5) decides, as with the live probe.
            'config newer than the oldest process' => [$all, false, 6.8, [[], [['socket check', true], ['restart'], ['ensure', false]]]],
            'config older than every process' => [$all, false, 6.2, [[], [['socket check', true], ['ensure', true]]]],
            'php-cgi missing' => [['lighttpd' => [7]], false, 0.0,
                [['running php-cgi', 'pids php-cgi'], [['socket check', false], ['ensure', true]]]],
            'lighttpd missing' => [['php-cgi' => [8]], false, 0.0,
                [['running lighttpd'], [['socket check', true], ['ensure', false]]]],
            'lighttpd missed but running' => [['php-cgi' => [8]], true, 0.0,
                [['running lighttpd', 'start lighttpd'], [['socket check', true], ['ensure', true]]]],
            'nothing running' => [[], false, 0.0,
                [['running php-cgi', 'running lighttpd'], [['socket check', false], ['ensure', false]]]],
        ] as $name => [$snapshot, $liveRunning, $configTime, $expected]) {
            $this->assertSame($expected, $this->cronRun('scripts/cron/checkLighttpdInstances.php',
                ['snapshot' => $snapshot, 'liveRunning' => $liveRunning, 'configTime' => $configTime, 'argv' => ['cron', 'fixtur01']], <<<'PHP'
function pmssManagedUsersSelectFromCommand(...$args) { return ['exitCode' => 0, 'users' => ['fixtur01']]; }
function pmssUserLighttpdEnabled($user) { return true; }
function pmssUserWatchdogHandleSuspended(...$args) { return false; }
function pmssHermesUiConverge(...$args) {}
function pmssLighttpdTransmissionRouteConverge(...$args) {}
function pmssLighttpdProxyRouteConverge(...$args) {}
function pmssUserHtpasswdRestoreIfMissing(...$args) { return false; }
function file_exists($path) { return true; }
function is_file($path) { return false; }
function pmssUserWatchdogSnapshotPids($snapshot, $user, $pattern) {
    foreach ($snapshot as $name => $pids) if (preg_match($pattern, $name) === 1) return $pids;
    return [];
}
function pmssUserWatchdogOldestStartTime($pids) { return $pids === [] ? null : min($pids) + 0.5; }
function pmssUserWatchdogProcessRunning($user, $name) { $GLOBALS['live'][] = 'running '.$name; return $GLOBALS['liveRunning']; }
function pmssUserWatchdogProcessStartTime($user, $name) { $GLOBALS['live'][] = 'start '.$name; return 50.5; }
function pmssUserWatchdogProcessPids($user, $name, $options) { $GLOBALS['live'][] = 'pids '.$name; return []; }
function pmssLighttpdWatchdogSocketPaths(...$args) { return []; }
function pmssLighttpdWatchdogSocketRestartRequired($user, $home, $paths, $running) { $GLOBALS['actions'][] = ['socket check', $running]; return false; }
function pmssLighttpdConfigNewerThanProcess($home, $config, $start) { return $GLOBALS['configTime'] > $start; }
function pmssLighttpdWatchdogPhpCgiBinaryReplaced($user, $options) { $options['pids']($user); return false; }
function pmssLighttpdWatchdogDetectReason(...$args) { return 'fixture'; }
function pmssLighttpdWatchdogUnhealthyReport(...$args) {}
function pmssLighttpdWatchdogDeleteErrorPage(...$args) {}
function pmssAccountRestartSpaceAllows(...$args) { return true; }
function pmssUserWatchdogRestartProcessesIf($user, $running, $names, $needed) {
    if ($running && $needed()) { $GLOBALS['actions'][] = ['restart']; return false; }
    return $running;
}
function pmssUserWatchdogEnsureServices($user, $specs, $states) { $GLOBALS['actions'][] = ['ensure', $states['lighttpd']]; }
function pmssLighttpdWatchdogCustomConfigRecover(...$args) { return false; }
function pmssLighttpdWatchdogRestartVerify(...$args) { return ['status' => 'healthy']; }
PHP
            ), $name);
        }
    }

    public function testRtorrentCronActsOnLiveObservationsUnlessTheSnapshotIsHealthy(): void
    {
        $healthy = ['executor' => ['php' => [6], 'screen' => [5], 'all' => [5, 6]], 'rtorrent' => [7]];
        foreach ([
            'healthy asks nothing' => [$healthy, [], [[], [['alive', [5, 6]]]]],
            'miss, live is healthy' => [null, [17], [['executor', 'rtorrent'], [['alive', [15, 16]]]]],
            'miss, live is missing' => [null, [], [['executor', 'rtorrent'], [['missing', true, [15, 16]]]]],
            'miss, live is doubled' => [null, [17, 18], [['executor', 'rtorrent'], [['restart', [17, 18], [15, 16]]]]],
        ] as $name => [$observed, $liveRtorrent, $expected]) {
            $this->assertSame($expected, $this->cronRun('scripts/cron/checkRtorrent.php',
                ['snapshot' => [], 'healthy' => $observed, 'liveRtorrent' => $liveRtorrent, 'argv' => ['cron']], <<<'PHP'
function pmssCheckRtorrentLog(...$args) {}
function pmssCheckRtorrentLogBoth(...$args) {}
function pmssListManagedUsersResult($path) { return ['exitCode' => 0, 'users' => ['fixtur01']]; }
function pmssDirEnsureExists(...$args) { return true; }
function is_file($path) { return substr($path, -4) !== 'able'; }
function posix_getpwuid($uid) { return ['name' => 'root']; }
function fileowner($path) { return 0; }
function rtorrentProcessHealthyFromSnapshot($snapshot, $user) { return $GLOBALS['healthy']; }
function rtorrentProcessExecutorPids($user) { $GLOBALS['live'][] = 'executor'; return ['php' => [16], 'screen' => [15], 'all' => [15, 16]]; }
function pmssUserWatchdogProcessPids($user, $pattern) { $GLOBALS['live'][] = 'rtorrent'; return $GLOBALS['liveRtorrent']; }
function rtorrentProcessWatchdogStatePaths(...$args) { return []; }
function rtorrentProcessClearResolvedWatchdogState(...$args) {}
function rtorrentProcessRestart($user, $rtorrent, $executor, ...$rest) { $GLOBALS['actions'][] = ['restart', $rtorrent, $executor]; }
function pmssCheckRtorrentHandleMissingProcess($user, $home, $present, $executor, ...$rest) { $GLOBALS['actions'][] = ['missing', $present, $executor]; }
function pmssCheckRtorrentHandleAliveProcess($user, $executor, ...$rest) { $GLOBALS['actions'][] = ['alive', $executor]; }
function pmssCheckRtorrentPublishChangedConfigReport(...$args) {}
PHP
            ), $name);
        }
    }
}
