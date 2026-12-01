<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/userLifecycle.php';
require_once dirname(__DIR__, 2).'/user/restart.php';
require_once dirname(__DIR__, 2).'/user/restartLog.php';
require_once dirname(__DIR__, 2).'/mediaStackRecoveryCommand.php';

final class RestartUserTest extends TestCase
{
    /** Write only the proc fields the selector is allowed to inspect. */
    private function process(string $root, int $pid, int $uid, string $comm, string $cmdline = '', string $state = 'S'): void
    {
        $this->pmssWriteFiles($root.'/'.$pid, [
            'status' => "Name:\t{$comm}\nState:\t{$state} (sleeping)\nUid:\t{$uid}\t{$uid}\t{$uid}\t{$uid}\n",
            'comm' => $comm."\n", 'cmdline' => str_replace(' ', "\0", $cmdline),
        ]);
    }

    public function testProcSelectionUsesRealUidAndKeepsTheServiceManager(): void
    {
        $root = $this->pmssMakeTempDir('pmss-restart-proc-');
        $this->process($root, 101, 1001, 'rtorrent main', '/usr/bin/rtorrent');
        $this->process($root, 102, 1001, 'systemd', '/lib/systemd/systemd --user');
        $this->process($root, 103, 1001, '(sd-pam)', '(sd-pam)');
        $this->process($root, 104, 1002, 'rtorrent', '/usr/bin/rtorrent');
        $this->process($root, 105, 1001, 'systemd', '/lib/systemd/systemd');
        $this->process($root, 106, 1001, 'lighttpd', '/usr/sbin/lighttpd', 'Z');
        $this->pmssWriteFiles($root.'/107', ['status' => "Uid:\t1001\n"]);
        $this->process($root, 108, 1002, 'other', '/bin/other');
        $this->pmssWriteFile($root.'/108/status', "State:\tS (sleeping)\nUid:\t1002\t1001\t1001\t1001\n");
        $this->process($root, 109, 1001, 'own', '/bin/own');
        $this->pmssWriteFile($root.'/109/status', "State:\tS (sleeping)\nUid:\t1001\t1002\t1002\t1002\n");

        $this->assertSame([101, 105, 109], \pmssRestartUserProcessPids(1001, $root));
        $this->assertSame([], \pmssRestartUserProcessPids(9999, $root));
        $this->assertSame([], \pmssRestartUserProcessPids(1001, $root.'/missing'));
        $this->assertFalse(\pmssRestartUserServiceRunning(1001, 'lighttpd', $root));
        $this->assertFalse(\pmssRestartUserServiceRunning(1002, 'lighttpd', $root));
    }

    public function testRtorrentWaitAcceptsRenamedComm(): void
    {
        $root = $this->pmssMakeTempDir('pmss-restart-rtorrent-');
        $comm = $this->pmssWriteFile($root.'/comm', "rtorrent main\n");
        $this->pmssWriteExecutableFile($root.'/pgrep', <<<'SH'
#!/bin/sh
if [ "$1" = -u ] && [ "$2" = alice ] && /bin/grep -Eq "$3" "$PMSS_TEST_RESTART_COMM"; then
    printf '201\n'
else
    exit 1
fi
SH
        );
        $this->pmssWithPathPrefixedEnv($root, ['PMSS_TEST_RESTART_COMM' => $comm], function () use ($comm): void {
            $this->assertTrue(\pmssRestartUserRtorrentRunning('alice', 0.02, 0.02));
            $this->pmssWriteFile($comm, "other\n");
            $this->assertFalse(\pmssRestartUserRtorrentRunning('alice', 0.02, 0.02));
        });
    }

    public function testSignalsAreWrappedInAccountShell(): void
    {
        foreach (['TERM', 'KILL'] as $signal) {
            $command = \pmssRestartUserSignalCommandBuild('alice', $signal, [123, 456]);
            $this->assertSame(\pmssBuildUserShellCommand('alice', 'kill -'.$signal.' 123 456'), $command);
            $this->assertStringContainsString("su 'alice' -c", $command);
        }
        $this->assertSame('', \pmssRestartUserSignalCommandBuild('alice', 'TERM', []));
        $this->assertSame('', \pmssRestartUserSignalCommandBuild('alice', 'TERM', [0, -1]));
        $this->assertSame('', \pmssRestartUserSignalCommandBuild('alice', 'HUP', [123]));
        foreach (['scripts/restartUser.php', 'scripts/lib/user/restart.php', 'scripts/lib/user/restartProcesses.php'] as $path) {
            $source = $this->pmssReadRepoFile($path);
            $this->assertStringNotContainsString('pgrep', $source);
            $this->assertStringNotContainsString('pkill', $source);
            $this->assertStringNotContainsString("exec('kill", $source);
        }
    }

    public function testHomeRefusalsCoverSuspensionOwnershipAndSymlink(): void
    {
        $home = $this->pmssMakeTempDir('pmss-restart-home-');
        $uid = (int) fileowner($home);
        $this->assertSame(null, \pmssRestartUserHomeRefusal('alice', $uid, $home));
        $this->pmssEnsureDir($home.'/www-disabled');
        $this->assertSame('account suspended', \pmssRestartUserHomeRefusal('alice', $uid, $home));
        rmdir($home.'/www-disabled');
        $this->assertSame('account home is missing or not owned by the account', \pmssRestartUserHomeRefusal('alice', $uid + 1, $home));
        $link = $home.'-link';
        $this->pmssCreateSymlinkOrSkip($home, $link);
        $this->assertSame('account home is missing or not owned by the account', \pmssRestartUserHomeRefusal('alice', $uid, $link));
        $this->assertSame('account home is missing or not owned by the account', \pmssRestartUserHomeRefusal('alice', $uid, $home.'/missing'));
    }

    public function testRecreateAndRestartLocksRefuseConcurrentRuns(): void
    {
        $user = 'alice';
        $recreatePath = \pmssRuntimeLockPath('pmss-userRecreate-'.$user.'.lock');
        $held = \pmssLockFileAcquire($recreatePath, true);
        $this->assertTrue(is_resource($held));
        try {
            $reason = null;
            $this->assertSame(null, \pmssRestartUserLocksAcquire($user, $reason));
            $this->assertSame('rebuild in progress', $reason);
        } finally {
            fclose($held);
        }
        $reason = null;
        $locks = \pmssRestartUserLocksAcquire($user, $reason);
        $this->assertTrue(is_array($locks));
        try {
            $this->pmssWithTrackedEnv([], function () use ($locks, $user, &$reason): void {
                \pmssRestartUserLocksPrepareChildren($locks);
                $this->assertStringContainsString('>&-', \pmssLockChildClosePrefix());
                $this->assertSame(null, \pmssRestartUserLocksAcquire($user, $reason));
                $this->assertSame('restart already running', $reason);
            }, [\PMSS_UPDATE_LOCK_FDS_ENV]);
        } finally {
            fclose($locks['restart']);
            fclose($locks['recreate']);
        }
    }

    public function testPanelAndRootUseOneUnchangedRecoveryBuilder(): void
    {
        $home = '/srv/pmss-fixture/alice';
        $expected = "cd '/srv/pmss-fixture/alice' && HOME='/srv/pmss-fixture/alice' USER='alice' LOGNAME='alice'"
            ." /bin/bash '/srv/pmss-fixture/alice/install-media-stack.sh' --start-stopped >/dev/null 2>&1"
            ." && printf %s 'pmss-media-stack-started'";
        $this->assertSame($expected, \pmssMediaStackPanelRecoveryCommandBuild($home, 'alice'));
        $panel = $this->pmssReadRepoFile('etc/skel/www/userMediaStackPanel.php');
        $this->assertStringContainsString("pmssWelcomeRequireLocalHelper('mediaStackRecoveryCommand.php');", $panel);
        $this->assertStringNotContainsString('function pmssMediaStackPanelRecoveryCommandBuild(', $panel);
        $this->assertStringContainsString("'www/mediaStackRecoveryCommand.php'", $this->pmssReadRepoFile('scripts/lib/update/users/filesystem.php'));
        $binDir = $this->pmssMakeTempDir('pmss-restart-id-');
        $this->pmssWriteExecutableFile($binDir.'/id', "#!/bin/sh\n[ \"\$1\" = '-u' ] && [ \"\$2\" = 'alice' ] && echo 2002 && exit 0\nexit 1\n");
        $this->pmssWithPathPrefixedEnv($binDir, [], function () use ($home, $expected): void {
            $command = \pmssRestartUserMediaStackCommandBuild('alice', $home);
            $scoped = \pmssBuildUserServiceShellCommand('alice', $expected);
            $this->assertSame(\pmssLockChildClosePrefix().'/usr/bin/timeout --kill-after=10s 300 '
                .\pmssBuildCommand('/bin/sh', ['-c', $scoped]).' 2>/dev/null', $command);
            $this->assertStringContainsAllStrings([
                'systemd-run', '--scope', '--slice=user-2002.slice', '--start-stopped',
                'pmss-media-stack-started',
            ], $command);
            $this->assertFalse(strpos($command, '/usr/bin/timeout --kill-after=10s 300 su ') !== false);
        });
        $this->assertOrderedStrings([
            "pmssRestartUserRootStart('startRtorrent'",
            "if (is_file(\$home.'/.media-stack-status.json'))",
            "pmssRestartUserRootStart('startLighttpd'",
        ], $this->pmssReadRepoFile('scripts/lib/user/restart.php'));
    }

    /**
     * Run the real restart.php functions in a child with its process and launcher boundaries stubbed.
     * Every pmssRestartUser* function the stubs redefine keeps its real body under a "Real" suffix so the stubs win.
     */
    private function restartFixture(string $stubs, string $scenario, array $environment = []): array
    {
        $source = $this->pmssReadRepoFile('scripts/lib/user/restart.php');
        $source = substr($source, strpos($source, '<?php') + 5);
        $source = preg_replace('/^\h*require_once [^\n]+;\n/m', '', $source);
        preg_match_all('/function (pmssRestartUser\w+)\(/', $stubs, $stubbed);
        foreach ($stubbed[1] as $name) {
            $source = str_replace('function '.$name.'(', 'function '.$name.'Real(', $source);
        }
        $code = 'namespace RestartUserFixture; '.$stubs.$source.$scenario;
        $script = 'require '.var_export(dirname(__DIR__, 2).'/runtime.php', true).'; eval('.var_export($code, true).');';
        return $this->pmssRunInlinePhpJson($script, $environment);
    }

    public function testRtorrentOptOutMarkerIsNotStartedAndNotRecordedAsFailed(): void
    {
        $stubs = <<<'PHP'
function pmssRestartUserRootStart($launcher, $user) { $GLOBALS['launched'][] = $launcher; return true; }
function pmssRestartUserRtorrentRunning(...$args) { return true; }
function pmssRestartUserServiceRunning(...$args) { return true; }
PHP;
        $scenario = <<<'PHP'
$GLOBALS['launched'] = [];
$starts = pmssRestartUserServicesStart('alice', getenv('FIXTURE_HOME'), 1234);
echo json_encode(['starts' => $starts, 'launched' => $GLOBALS['launched']]);
PHP;
        $plain = $this->pmssMakeTempDir('pmss-restart-optout-');
        $marker = $this->pmssMakeTempDir('pmss-restart-optout-');
        $this->pmssWriteFile($marker.'/.rtorrentDisable', "disabled\n");
        $linked = $this->pmssMakeTempDir('pmss-restart-optout-');
        $this->pmssCreateSymlinkOrSkip($plain.'/missing-target', $linked.'/.rtorrentDisable');
        $expected = [
            [$plain, ['started' => ['rtorrent', 'lighttpd'], 'failed' => [], 'skipped' => []], ['startRtorrent', 'startLighttpd']],
            [$marker, ['started' => ['lighttpd'], 'failed' => [], 'skipped' => ['rtorrent']], ['startLighttpd']],
            // The marker test is is_link first, as in checkRtorrent.php: a planted link still counts as the opt-out.
            [$linked, ['started' => ['lighttpd'], 'failed' => [], 'skipped' => ['rtorrent']], ['startLighttpd']],
        ];
        foreach ($expected as [$home, $starts, $launched]) {
            $result = $this->restartFixture($stubs, $scenario, ['FIXTURE_HOME' => $home]);
            $this->assertSame(['starts' => $starts, 'launched' => $launched], $result, $home);
        }
    }

    public function testRestartHoldsTheStartRtorrentLockAcrossTheStopAndFreesItBeforeItsOwnStart(): void
    {
        $stubs = <<<'PHP'
function lockPath() { return pmssRuntimeLockPath('pmss-startRtorrent-alice.lock'); }
function lockHeld() {
    $busy = false;
    $handle = pmssLockFileAcquire(lockPath(), true, 'c', false, true, $busy);
    if ($handle === false) return $busy;
    fclose($handle);
    return false;
}
function fdCount() { $fds = getenv('PMSS_UPDATE_LOCK_FDS'); return $fds === false || $fds === '' ? 0 : count(explode(',', $fds)); }
function function_exists($name) { return $name === 'posix_geteuid' ? true : \function_exists($name); }
function posix_geteuid() { return 0; }
function pmssUserAccountLookup($user) { return ['uid' => 1234]; }
function pmssRestartUserHomeRefusal($user, $uid, $home) { return null; }
function pmssRestartUserProcessesStop($user, $uid) {
    $GLOBALS['events'][] = ['stop', 'lockHeld' => lockHeld(), 'fds' => fdCount()];
    return ['term' => 1, 'kill' => 0, 'remaining' => 0];
}
function pmssRestartUserServicesStart($user, $home, $uid) {
    $GLOBALS['events'][] = ['start', 'lockHeld' => lockHeld(), 'fds' => fdCount()];
    return ['started' => ['rtorrent'], 'failed' => [], 'skipped' => []];
}
// An in-flight start finishes while restart waits for it: the first poll sleep releases the external holder.
function usleep($microseconds) {
    $GLOBALS['events'][] = ['wait'];
    if ($GLOBALS['external'] !== null) { fclose($GLOBALS['external']); $GLOBALS['external'] = null; }
}
PHP;
        $scenario = <<<'PHP'
$GLOBALS['events'] = [];
$GLOBALS['external'] = getenv('FIXTURE_INFLIGHT') === '1' ? pmssLockFileAcquire(lockPath(), true) : null;
$record = [];
$locks = null;
[$message, $code] = pmssRestartUserRun(2, 'alice', $record, $locks);
$captured = $GLOBALS['events'];
$timedOut = null;
if (getenv('FIXTURE_INFLIGHT') === '1') {
    // A start that never finishes: the wait is bounded and gives up without a lock.
    $holder = pmssLockFileAcquire(lockPath(), true);
    $timedOut = pmssRestartUserRtorrentStartLockWait('alice', 0.05, 0.01) === null;
}
echo json_encode(['message' => $message, 'code' => $code, 'events' => $captured, 'record' => $record, 'timedOut' => $timedOut]);
PHP;
        foreach (['0', '1'] as $inflight) {
            $lockDir = $this->pmssMakeTempDir('pmss-restart-locks-');
            $result = $this->restartFixture($stubs, $scenario, ['PMSS_RUNTIME_LOCK_DIR' => $lockDir, 'FIXTURE_INFLIGHT' => $inflight]);
            $this->assertSame(['restart completed', 0], [$result['message'], $result['code']], 'inflight='.$inflight);
            // Stop runs with the start lock held and exported to the kill child (3 fds); the start runs with it freed (2 fds).
            $expected = array_merge($inflight === '1' ? [['wait']] : [], [
                ['stop', 'lockHeld' => true, 'fds' => 3],
                ['start', 'lockHeld' => false, 'fds' => 2],
            ]);
            $this->assertSame($expected, $result['events'], 'inflight='.$inflight.' '.substr(json_encode($result), 0, 600));
            $this->assertSame($inflight === '1' ? true : null, $result['timedOut'], 'inflight='.$inflight.' '.substr(json_encode($result), 0, 600));
            $this->assertSame(['rtorrent'], $result['record']['started'] ?? null);
            $this->assertSame([], $result['record']['skipped'] ?? null);
        }
    }

    public function testAuditLogRefusesSymlinkTarget(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-restart-log-');
        $target = $this->pmssWriteFile($dir.'/target', 'unchanged');
        $this->pmssCreateSymlinkOrSkip($target, $dir.'/restartUser.log');
        $this->assertFalse(\pmssRestartUserLogWrite(['outcome' => 'test'], $dir.'/restartUser.log'));
        $this->assertSame('unchanged', file_get_contents($target));
    }

    public function testAuditLogRefusesUnsafeAncestorsAndSegments(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-restart-log-');
        $target = $this->pmssEnsureDir($dir.'/target');
        $this->pmssCreateSymlinkOrSkip($target, $dir.'/alias');
        $this->assertFalse(\pmssRestartUserLogWrite(['outcome' => 'test'], $dir.'/alias/restartUser.log'));
        $this->assertFalse(file_exists($target.'/restartUser.log'));
        $this->assertFalse(\pmssRestartUserLogWrite(['outcome' => 'test'], $dir.'/new/../restartUser.log'));
        $this->assertFalse(is_dir($dir.'/new'));
        foreach (["\n", "\r"] as $control) {
            $this->assertFalse(\pmssRestartUserLogWrite(['outcome' => 'test'], $dir.'/new'.$control.'/restartUser.log'));
        }
        $this->assertFalse(is_dir($dir.'/new'));
    }

    public function testAuditLogAppendsOneJsonLineToExistingRegularFile(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-restart-log-');
        $path = $this->pmssWriteFile($dir.'/restartUser.log', "");
        $record = ['ts' => '2026-10-06T00:00:00+00:00', 'user' => 'alice', 'outcome' => 'success'];
        $this->assertTrue(\pmssRestartUserLogWrite($record, $path));
        $this->assertSame($record, json_decode(trim((string) file_get_contents($path)), true));
        $this->assertSame(1, count(file($path)));
    }

    public function testAuditLogRejectsMalformedInputBeforeCreatingFiles(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-restart-log-');
        $path = $dir.'/nested/restartUser.log';
        $this->assertFalse(\pmssRestartUserLogWrite(['invalid' => "\xB1"], $path));
        $this->assertFalse(is_dir($dir.'/nested'));
        $this->assertFalse(\pmssRestartUserLogWrite(['outcome' => 'test'], $path."\0suffix"));
        $this->assertFalse(is_dir($dir.'/nested'));
        $this->assertFalse(\pmssRestartUserLogWrite(['outcome' => 'test'], ''));
    }
}
