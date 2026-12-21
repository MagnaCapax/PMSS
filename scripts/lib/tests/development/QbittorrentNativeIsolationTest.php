<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/update.php';
require_once dirname(__DIR__, 2).'/update/users.php';
require_once dirname(__DIR__, 2).'/user/torrentPort.php';
require_once dirname(__DIR__, 2).'/torrentClients/identity.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/scriptsIncAppProcess.php';

/** Regressions for #984: rootless Docker shares the account UID and process name. */
final class QbittorrentNativeIsolationTest extends LibraryFixtureTestCase
{
    /** Replace proc observations so neither process enumeration nor signals reach the host. */
    private function identityOps(array $executables, array $namespaces = []): array
    {
        return self::pmssMakeCallbacks(['account' => ['uid' => 1000], 'pids' => array_keys($executables)]) + [
            'namespace' => static function (int $pid) use ($namespaces) {
                return array_key_exists($pid, $namespaces) ? $namespaces[$pid] : 'mnt:[host]';
            },
            'read' => static function (string $path): string {
                return substr($path, -5) === '/comm' ? "qbittorrent-nox\n" : "Uid:\t1000 1000 1000 1000\n";
            },
            'exe' => static function (int $pid) use ($executables) { return $executables[$pid]; },
        ];
    }

    public function testNativePidsKeepSystemAndReplacedBinariesButRejectContainerAndUnreadableExe(): void
    {
        $ops = $this->identityOps([
            101 => '/usr/bin/qbittorrent-nox',
            102 => '/usr/local/bin/qbittorrent-nox',
            103 => '/opt/qBittorrent/5.1.0/qbittorrent-nox',
            104 => '/usr/bin/qbittorrent-nox (deleted)',
            105 => '/usr/local/bin/qbittorrent-nox (deleted)',
            106 => '/app/qbittorrent-nox',
            107 => false,
            108 => '/usr/bin/qbittorrent-nox-helper',
        ]);
        // Even with an identical UID and namespace, the guest executable is never native.
        $this->assertSame([101, 102, 103, 104, 105], \pmssTorrentClientNativeStopPids('fixtur01', 'qbittorrent', $ops));
    }

    public function testNativeStopRetainsEachRequestedSignalWithoutTouchingContainer(): void
    {
        foreach ([9, 15] as $signal) {
            $signals = [];
            $ops = $this->identityOps([101 => '/usr/bin/qbittorrent-nox', 102 => '/app/qbittorrent-nox']);
            $ops['signal'] = static function (int $pid, int $value) use (&$signals): bool {
                $signals[] = [$pid, $value];
                return true;
            };
            $this->assertSame(1, \pmssTorrentClientNativeStop('fixtur01', 'qbittorrent', $signal, $ops));
            $this->assertSame([[101, $signal]], $signals);
        }
    }

    public function testPortRepairStopsTheNativeClientAndLeavesAContainerAlone(): void
    {
        // Process 102 runs in the account's own container: same user and process name, another binary.
        foreach (['exits' => [[101, 15]], 'hangs' => [[101, 15], [101, 9]]] as $case => $expected) {
            $root = $this->pmssMakeTempDir('pmss-qbt-port-repair-');
            $user = 'user'.bin2hex(random_bytes(2));
            $this->pmssTrackEnvOverrides(['PMSS_HOME_DIR' => $root]);
            $conf = $this->pmssWriteFile($root.'/'.$user.'/.config/qBittorrent/qBittorrent.conf', "[Preferences]\nWebUI\\Port=12345\n");
            $this->pmssWriteFile($root.'/'.$user.'/.qbittorrentPort', "45678\n");
            $alive = [101 => true, 102 => true];
            $signals = [];
            $ops = [
                'pids' => static function () use (&$alive): array { return array_keys($alive); },
                'signal' => static function (int $pid, int $value) use (&$alive, &$signals, $case): bool {
                    $signals[] = [$pid, $value];
                    if ($case === 'exits' || $value === 9) unset($alive[$pid]);
                    return true;
                },
                'pause' => static function (): void {},
                'attempts' => 2,
            ] + $this->identityOps([101 => '/usr/bin/qbittorrent-nox', 102 => '/app/qbittorrent-nox']);
            $this->assertTrue(\pmssQbittorrentPortEnsure($user, $root.'/'.$user, null, $ops), $case);
            $this->assertSame($expected, $signals, $case);
            $this->assertSame([102], array_keys($alive), $case);
            $this->assertStringContainsString("WebUI\\Port=45678\n", (string) file_get_contents($conf), $case);
        }
    }

    public function testDockerOnlyDoesNotSatisfyWatchdogLiveness(): void
    {
        foreach ([[], [101 => '/usr/bin/qbittorrent-nox']] as $native) {
            $ops = $this->identityOps($native + [102 => '/app/qbittorrent-nox'], [102 => 'mnt:[container]']);
            $this->assertSame(array_keys($native), \pmssTorrentClientLauncherLivenessPids('fixtur01', 'qbittorrent', $ops));
        }
        // Namespace read failures must not turn an unidentifiable guest into a live native daemon.
        foreach ([false, ''] as $namespace) {
            $ops = $this->identityOps([102 => '/app/qbittorrent-nox'], [102 => $namespace]);
            $this->assertSame([], \pmssTorrentClientLauncherLivenessPids('fixtur01', 'qbittorrent', $ops));
        }
    }

    public function testPanelSignalsOnlyNativeBinariesIncludingDeletedProcSuffix(): void
    {
        $root = $this->pmssMakeTempDir('pmss-qbt-isolation-');
        $native = $this->pmssWriteFile($root.'/usr/bin/qbittorrent-nox', 'native');
        $local = $this->pmssWriteFile($root.'/usr/local/bin/qbittorrent-nox', 'native');
        $container = $this->pmssWriteFile($root.'/app/qbittorrent-nox', 'container');
        $proc = $root.'/proc';
        // Root-run CI gives only the synthetic proc entries a non-root fixture owner.
        $uid = posix_geteuid() === 0 ? 1000 : posix_geteuid();
        $this->pmssWriteSymlinks($proc.'/self', ['ns/mnt' => 'mnt:[host]']);
        foreach ([101 => $native, 102 => $local, 103 => $native.' (deleted)',
            104 => $local.' (deleted)', 105 => $container, 106 => $native, 107 => null] as $pid => $exe) {
            $this->pmssWriteSymlinks($proc.'/'.$pid, ['ns/mnt' => $pid === 106 ? 'mnt:[container]' : 'mnt:[host]']);
            // An absent exe represents an unreadable or exited process and must fail closed.
            if ($exe !== null) $this->pmssWriteSymlinks($proc.'/'.$pid, ['exe' => $exe]);
            if (posix_geteuid() === 0) $this->assertTrue(chown($proc.'/'.$pid, $uid));
        }
        clearstatcache();
        $this->assertSame([101, 102, 103, 104], \pmssCustomerNativePidsRead([$native, $local], $proc, $uid));
        foreach ([9, 15] as $signal) {
            $signals = [];
            $sender = static function (int $pid, int $value) use (&$signals): bool {
                $signals[] = [$pid, $value];
                return true;
            };
            $this->assertSame(4, \pmssCustomerNativeSignal([$native, $local], $signal, $proc, $uid, $sender));
            $this->assertSame([[101, $signal], [102, $signal], [103, $signal], [104, $signal]], $signals);
        }
    }

    /** The watchdogs stop the native client by identity and an account that is suspended or moved loses every client process. */
    public function testStopSitesUseScopedIdentityWhileSuspensionKeepsAllClientStop(): void
    {
        $stubs = 'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'.<<<'PHP'
$GLOBALS['events'] = [];
function pmssTorrentClientNativeStop($user, $client, $signal) { $GLOBALS['events'][] = ['scoped stop', $user, $client, $signal]; return 1; }
function pmssTorrentClientLauncherLivenessPids($user, $client) { $GLOBALS['events'][] = ['liveness', $client]; return array_shift($GLOBALS['alive']) ?? []; }
function pmssUserWatchdogTerminateProcesses($user, $names, $signal) { $GLOBALS['events'][] = ['terminate', $user, $names, $signal]; }
function pmssUserLog() {}
function exec() { $GLOBALS['events'][] = ['unscoped kill']; }
function shell_exec() { $GLOBALS['events'][] = ['unscoped kill']; }
function system() { $GLOBALS['events'][] = ['unscoped kill']; }
function passthru() { $GLOBALS['events'][] = ['unscoped kill']; }
function proc_open() { $GLOBALS['events'][] = ['unscoped kill']; return false; }
function posix_kill() { $GLOBALS['events'][] = ['unscoped kill']; return true; }
PHP;
        $libraries = $this->pmssLibraryFixture('QbtStopFixture', ['scripts/lib/user/qbittorrentThrottleWatchdog.php',
            'scripts/lib/user/qbittorrentWatchdog.php', 'scripts/lib/user/watchdog.php'], "\n".$stubs);
        $run = <<<'PHP'
$yes = static function () { return true; };
$GLOBALS['alive'] = [[101]];
pmssQbittorrentThrottleWatchdog('fixtur01', '/fixture/home', true, ['read' => static function () { return 250; }, 'account' => $yes, 'running' => static function () { return true; }]);
$throttle = $GLOBALS['events']; $GLOBALS['events'] = [];
$GLOBALS['alive'] = [[101], [], []];
pmssQbittorrentWatchdogRunning('fixtur01', '/fixture/home', ['portResolve' => static function () { return 31000; }, 'portRepairNeeded' => $yes, 'portCollision' => static function () {},
    'account' => $yes, 'port' => $yes, 'auth' => static function () { return false; }, 'managed' => static function () {}, 'proxy' => $yes, 'throttle' => static function () { return false; }]);
$repair = $GLOBALS['events']; $GLOBALS['events'] = [];
\pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssUserWatchdogHandleSuspended', ['fixtur01', ['qbittorrent-nox', 'transmission-daemon'], 'stopped', getenv('FIXTURE_HOMES')]);
echo json_encode([$throttle, $repair, $GLOBALS['events']]);
PHP;
        // The account's web root is switched off, which is how a suspended account looks.
        $homes = $this->pmssMakeTempDir('pmss-qbt-suspended-');
        $this->pmssEnsureDir($homes.'/fixtur01/www-disabled');
        $run = $this->pmssExecInlinePhp($libraries.$run, ['FIXTURE_HOMES' => $homes]);
        $this->assertSame(0, $run['rc'], $run['output']);
        [$throttle, $repair, $suspended] = $this->pmssDecodeJsonArray($run['output']);
        $this->assertSame([['scoped stop', 'fixtur01', 'qbittorrent', 15]], $throttle, 'a throttle change stops only the native client, gently');
        $this->assertSame([['liveness', 'qbittorrent'], ['scoped stop', 'fixtur01', 'qbittorrent', 15], ['liveness', 'qbittorrent']], array_slice($repair, 0, 3),
            'a port repair reads liveness by identity, stops the native client and reads it again');
        $this->assertSame([['terminate', 'fixtur01', ['qbittorrent-nox', 'transmission-daemon'], 9]], $suspended, 'a suspended account loses every client process');
        $this->assertSame([], array_filter(array_merge($throttle, $repair, $suspended), static function (array $event): bool { return $event[0] === 'unscoped kill'; }));

        // These two entry points are scripts without a process seam; their delegation is the executable text.
        $sites = [
            'scripts/changePw.php' => "pmssTorrentClientNativeStop(\$username, 'qbittorrent', 9);",
            'etc/skel/www/qbittorrent.php' => "pmssCustomerNativeStop(pmssCustomerManagedAppDefinitions()['qBittorrent']['binaries']);",
        ];
        foreach ($sites as $path => $call) {
            $this->assertStringContainsAndOmitsStrings([$call], ['killall', 'pkill'], $this->pmssReadRepoExecutableSource($path), $path);
        }
    }
}
