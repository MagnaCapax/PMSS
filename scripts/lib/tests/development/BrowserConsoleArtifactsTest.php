<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/update.php';
require_once dirname(__DIR__, 2).'/update/users.php';

/**
 * Hermetic guards for the GH #326 browser console (ADR 0031).
 *
 * Source inspection and local socket fixtures, without spawning ttyd.
 * Asserts the security and provisioning invariants that must not regress:
 * pinned-binary install, loopback-socket proxy, customer-tree separation,
 * no-root / no-request-data-in-command, and disabled-path fail-soft behaviour.
 */
class BrowserConsoleArtifactsTest extends TestCase
{
    public function testInstallerUsesPinnedChecksumPath(): void
    {
        // The download is a stand-in that is not the pinned binary: the installer must refuse it and install nothing.
        $dir = $this->pmssMakeTempDir('pmss-ttyd-install-', 0700);
        $log = $dir.'/commands.log';
        $this->pmssWriteExecutableFiles($dir.'/bin', [
            'wget' => "#!/bin/sh\nout=''\nwhile [ \"\$#\" -gt 0 ]; do [ \"\$1\" = '-O' ] && out=\"\$2\"; echo \"fetch \$1\" >> \"\$CMD_LOG\"; shift; done\nprintf 'not the pinned ttyd binary' > \"\$out\"\n",
            'install' => "#!/bin/sh\necho \"install \$*\" >> \"\$CMD_LOG\"\n",
        ]);
        // The installer runs as written; only the check for an already installed ttyd is skipped, since the testing machine has one.
        $installer = $this->pmssRepoPath('scripts/lib/update/apps/ttyd.php');
        $source = str_replace('__DIR__', var_export(dirname($installer), true), preg_replace('/\A<\?php\n/', '', (string) file_get_contents($installer)));
        $script = $this->pmssWriteFile($dir.'/install.php', "<?php\nnamespace PMSS\\TtydFixture;\nrequire_once ".var_export(dirname(__DIR__, 2).'/update/runtime/commands.php', true).";\n"
            ."function pmssPinnedRemoteBinaryPrepareInstall(...\$arguments) { return true; }\n".$source);
        $env = $this->pmssPathPrefixedEnvironment($dir.'/bin', ['CMD_LOG' => $log, 'PMSS_DRY_RUN' => '0']);
        $run = $this->pmssExecShellCommand($this->pmssBuildArgvCommand([PHP_BINARY, $script]), $env);

        $commands = (string) @file_get_contents($log);
        $this->assertStringContainsString('fetch https://github.com/tsl0922/ttyd/releases/download/', $commands, 'the pinned release is requested: '.$run['output']);
        $this->assertStringContainsString('checksum mismatch; refusing install', $run['output']);
        $this->assertStringNotContainsString('install ', $commands, 'a download that fails the pinned checksum is never installed');
    }

    public function testLauncherKeepsCustomerTreeSeparation(): void
    {
        $src = $this->pmssReadRepoFile('etc/skel/www/console.php');
        // AGENTS.md INVIOLABLE: customer-facing PHP must never require/include from
        // the operator-only /scripts/ tree. console.php is designed self-contained,
        // so assert it carries no include/require statement at all (strongest form).
        $this->assertFalse(
            (bool) preg_match('/^[^\S\r\n]*(require|require_once|include|include_once)\b/m', $src),
            'console.php must contain no include/require statement (customer-tree separation)'
        );
    }

    public function testLauncherExportsHomeForTheSpawnedShell(): void
    {
        // A home path with a space and a quote must reach the spawned shell as both its HOME and its working directory.
        $fixture = $this->consoleFixture();
        $home = $fixture['dir']."/it's a home";
        $this->pmssEnsureDir($home.'/.lighttpd');
        $run = $this->pmssExecShellCommand($this->consoleLaunchCommand($fixture, $home));
        $this->assertStringContainsString('<iframe id="terminal"', $run['output']);
        $this->assertSame($home, (string) @file_get_contents($fixture['dir'].'/home'));
        $this->assertSame($home, trim((string) @file_get_contents($fixture['dir'].'/cwd')));
    }

    public function testLauncherSocketProbeDistinguishesStaleFromLive(): void
    {
        $src = $this->pmssReadRepoFile('etc/skel/www/console.php');
        $this->assertTrue(
            preg_match('/^function pmssConsoleSocketLive\(.*?^\}$/ms', $src, $match) === 1,
            'console.php must define a standalone pmssConsoleSocketLive function'
        );
        if (!function_exists('pmssConsoleSocketLive')) {
            eval($match[0]);
        }

        $dir = $this->pmssMakeTempDir('pmss-console-');
        $sock = $dir.'/socket';
        $this->assertTrue(strlen($sock) < 100, 'UNIX socket path must fit the platform limit');
        $this->assertFalse(\pmssConsoleSocketLive($sock), 'missing socket must be dead');

        $listener = @stream_socket_server('unix://'.$sock);
        $this->assertTrue($listener !== false, 'expected local UNIX socket listener');
        fclose($listener);
        $this->assertTrue(file_exists($sock), 'closed listener must leave a stale socket fixture');
        $this->assertFalse(\pmssConsoleSocketLive($sock), 'stale socket must be dead');

        @unlink($sock);
        $listener = @stream_socket_server('unix://'.$sock);
        $this->assertTrue($listener !== false, 'expected live UNIX socket listener');
        $this->assertTrue(\pmssConsoleSocketLive($sock), 'live listener must accept connections');
        fclose($listener);
        @unlink($sock);
    }

    public function testLauncherIsUnprivilegedAndInjectionSafe(): void
    {
        $fixture = $this->consoleFixture();
        $home = $fixture['dir'].'/home';
        $this->pmssEnsureDir($home.'/.lighttpd');
        $hostile = "x'; touch ".$fixture['dir'].'/injected; echo \'';
        foreach (['' => 'bash', $hostile => 'bash', 'persist' => 'tmux new -A -s console'] as $mode => $shell) {
            @unlink($fixture['dir'].'/spawns');
            @unlink($home.'/.lighttpd/console.sock');
            $run = $this->pmssExecShellCommand($this->consoleLaunchCommand($fixture, $home, (string) $mode));
            $argv = explode("\n", rtrim((string) @file_get_contents($fixture['dir'].'/argv'), "\n"));
            $this->assertTrue(in_array('--check-origin', $argv, true) && in_array('--once', $argv, true), 'origin check and single use: '.$run['output']);
            $this->assertTrue(in_array($home.'/.lighttpd/console.sock', $argv, true), 'the terminal listens on a UNIX socket inside the account');
            $this->assertSame([], array_intersect(['sudo', 'su', '-p', '--port'], $argv), 'no TCP port and no privilege change');
            $this->assertMatches('/^trap : INT QUIT; '.preg_quote($shell, '/').'; : > /', (string) end($argv), 'the mode only selects a fixed shell');
            $this->assertFalse(file_exists($fixture['dir'].'/injected'), 'request text never runs as a command');
            $this->assertSame((string) getmyuid(), trim((string) @file_get_contents($fixture['dir'].'/uid')), 'the shell runs as the account that served the page');
        }
    }

    public function testEphemeralLabelSaysClosingTheTabStopsRunningPrograms(): void
    {
        // The ephemeral session ends with the tab (ttyd --once, SIGHUP to the shell): a
        // long job that cleans up only at exit leaves its scratch behind and counts against quota.
        $this->pmssAssertRepoFileContainsAllStrings('etc/skel/www/console.php', [
            'closing or reloading the tab stops running programs', 'long jobs', 'Persistent (tmux)',
        ]);
    }

    public function testProxyBlockUsesLoopbackSocketUpgrade(): void
    {
        $this->pmssAssertRepoFileContainsAllStrings('etc/seedbox/config/template.lighttpd', ['^/user-##username/console/', 'console.sock', '"upgrade" => "enable"']);
    }

    /** The information page offers the console only where the launcher is delivered and the terminal program is installed. */
    public function testConsoleButtonRequiresLocalAndBackendArtifacts(): void
    {
        // The page may be healed before console.php reaches the account: it must then offer nothing that would answer 404.
        $offered = function (bool $launcherDelivered): bool {
            $page = $this->pmssWithCustomerPanelRender(function (string $home, callable $render) use ($launcherDelivered): string {
                $this->assertTrue(is_file($home.'/www/console.php'), 'the rendering fixture delivers the launcher');
                // An account whose page predates the configure page: only there does the information page carry the console block itself.
                $this->assertTrue(unlink($home.'/www/configure.php'));
                if (!$launcherDelivered) $this->assertTrue(unlink($home.'/www/console.php'));
                return $render('info.php', ['minBytes' => 1000, 'query' => ''])['stdout'];
            });
            return strpos($page, 'id="pmss-console"') !== false;
        };
        $this->assertFalse($offered(false), 'no console without the launcher');
        // Without the terminal program on this machine the console is hidden whatever is delivered.
        $this->assertSame(is_file('/usr/bin/ttyd'), $offered(true), 'the console follows the terminal program');
    }
    public function testConsolePhpRegisteredForExistingUserDistribution(): void
    {
        // Regression guard (2026-07-11): a NEW skel www file reaches EXISTING users
        // only if it is listed in pmssUserApplySkeletonFiles()'s distribution
        // allowlist. Without this, the info.php "Open console" button 404s for every
        // current customer (caught on first fleet deploy to arkstream).
        $homeRoot = $this->pmssMakeTempDir('pmss-console-home-');
        $skel = $this->pmssMakeTempDir('pmss-console-skel-');
        $this->pmssEnsureDir($homeRoot.'/fixtur01');
        $this->pmssTrackEnvKeys(['HOME']);
        $this->pmssTrackEnvOverrides(['PMSS_HOME_DIR' => $homeRoot, 'PMSS_SKEL_DIR' => $skel]);
        $source = $this->pmssReadRepoFile('etc/skel/www/console.php');
        $this->pmssWriteRelativeFile($skel, 'www/console.php', $source);

        \pmssUserApplySkeletonFiles($this->pmssUserHomeContext($homeRoot, 'fixtur01'));

        $this->assertSame($source, (string) @file_get_contents($homeRoot.'/fixtur01/www/console.php'), 'the launcher is delivered to an existing account');
    }

    private function loadLifecycleHelpers(): void
    {
        $src = $this->pmssReadRepoFile('etc/skel/www/console.php');
        foreach (array('pmssConsoleTtydProcesses', 'pmssConsoleSpawnAllowed', 'pmssConsoleShellCommand',
            'pmssConsoleSessionEnded', 'pmssConsolePage') as $function) {
            $this->assertTrue(preg_match('/^function '.$function.'\(.*?^\}$/ms', $src, $match) === 1);
            if (!function_exists($function)) eval($match[0]);
        }
    }

    public function testConsoleProcessIdentityAndIdleState(): void
    {
        $this->loadLifecycleHelpers();
        $root = $this->pmssMakeTempDir('pmss-console-proc-');
        $sock = '/fixture/console.sock';
        $command = "/usr/bin/ttyd\0-W\0--once\0-i\0".$sock."\0bash\0";
        // All process observations are fixture files; no host process is read or signalled.
        $cases = array(
            101 => array(12345, 12345, 'ttyd', '/usr/bin/ttyd', $command, '', true),
            102 => array(12345, 12345, 'ttyd', '/usr/bin/ttyd', $command, '999 ', false),
            103 => array(12345, 12345, 'ttyd', '/usr/bin/ttyd', $command, null, false),
            104 => array(12345, 12345, 'ttyd', '/usr/bin/ttyd (deleted)', $command, '', true),
            105 => array(12345, 12345, 'ttyd', '/other/ttyd', $command, '', null),
            106 => array(12345, 12345, 'ttyd', '/usr/bin/ttyd', str_replace($sock, $sock.'.other', $command), '', null),
            107 => array(12345, 12345, 'ttyd', '/usr/bin/ttyd', str_replace("--once\0", '', $command), '', null),
            108 => array(54321, 54321, 'ttyd', '/usr/bin/ttyd', $command, '', 'absent'),
            109 => array(12345, 0, 'ttyd', '/usr/bin/ttyd', $command, '', 'absent'),
            110 => array(12345, 12345, 'sh', '/bin/sh', $command, '', 'absent'),
            111 => array(12345, 12345, 'ttyd', null, $command, '', false),
            112 => array(12345, 12345, 'ttyd', '/usr/bin/ttyd', null, '', false),
        );
        $expected = array();
        foreach ($cases as $pid => $case) {
            list($real, $effective, $comm, $exe, $cmdline, $children, $state) = $case;
            $dir = $root.'/'.$pid;
            mkdir($dir.'/task/'.$pid, 0700, true);
            $files = ['status' => "Uid:\t$real\t$effective\t$effective\t$effective\n", 'comm' => $comm."\n"];
            if ($cmdline !== null) $files['cmdline'] = $cmdline;
            if ($children !== null) $files['task/'.$pid.'/children'] = $children;
            $this->pmssWriteFiles($dir, $files, 0700);
            if ($exe !== null) $this->pmssWriteSymlinks($dir, ['exe' => $exe], 0700);
            if ($state !== 'absent') $expected[$pid] = $state;
        }
        $this->assertSame($expected, \pmssConsoleTtydProcesses(12345, '/usr/bin/ttyd', $sock, $root));
        $this->assertSame(array(101 => true), \pmssConsoleTtydProcesses(12345, '/usr/bin/ttyd', $sock, $root, 101));
        foreach (array(null, 0, -1, '12345') as $uid) {
            $this->assertSame(null, \pmssConsoleTtydProcesses($uid, '/usr/bin/ttyd', $sock, $root));
        }
    }

    public function testConsoleCleanupWaitsForExitBeforeAllowingSpawn(): void
    {
        $this->loadLifecycleHelpers();
        $state = array(101 => true, 102 => null);
        $signals = array();
        $pauses = 0;
        $allowed = \pmssConsoleSpawnAllowed(12345, '/usr/bin/ttyd', '/fixture/console.sock', array(
            'processes' => static function () use (&$state) { return $state; },
            'signal' => static function ($pid) use (&$signals) { $signals[] = $pid; return true; },
            'pause' => static function () use (&$state, &$pauses) { unset($state[101]); $pauses++; },
        ));
        $this->assertTrue($allowed);
        $this->assertSame(array(101), $signals);
        $this->assertSame(1, $pauses, 'successful TERM alone is not proof that ttyd has exited');
    }

    public function testConsoleSpawnLimitAndCleanupFailures(): void
    {
        $this->loadLifecycleHelpers();
        $cases = array(
            array(array(), true, true, 0),
            array(array(101 => null, 102 => null), true, true, 0),
            array(array(101 => null, 102 => null, 103 => null), true, false, 0),
            array(array(101 => false), true, false, 0),
            array(array(101 => true), false, false, 1),
            array(array(101 => true), true, false, 1), // TERM accepted, process still present.
            array(null, true, false, 0),
        );
        foreach ($cases as $case) {
            list($state, $signalResult, $expected, $signalCount) = $case;
            $signals = array();
            $actual = \pmssConsoleSpawnAllowed(12345, '/usr/bin/ttyd', '/fixture/console.sock', array(
                'signal' => static function ($pid) use (&$signals, $signalResult) {
                    $signals[] = $pid;
                    return $signalResult;
                },
            ) + self::pmssMakeCallbacks(['processes' => $state, 'pause' => null]));
            $this->assertSame($expected, $actual);
            $this->assertSame($signalCount, count($signals));
        }
    }

    public function testConsoleRechecksIdleStateBeforeSignalling(): void
    {
        $this->loadLifecycleHelpers();
        foreach (array(array(101 => false), array(), null) as $changed) {
            $reads = 0;
            $signals = array();
            $allowed = \pmssConsoleSpawnAllowed(12345, '/usr/bin/ttyd', '/fixture/console.sock', array(
                'processes' => static function () use (&$reads, $changed) {
                    return ++$reads === 1 ? array(101 => true) : $changed;
                },
                'signal' => static function ($pid) use (&$signals) { $signals[] = $pid; return true; },
            ) + self::pmssMakeCallbacks(['pause' => null]));
            $this->assertSame($changed === array(), $allowed);
            $this->assertSame(array(), $signals);
        }
    }

    public function testConsoleSerializesProbeCleanupAndSpawn(): void
    {
        // The first page load is still starting ttyd when a second one arrives: the second must wait, not start another.
        $fixture = $this->consoleFixture();
        $home = $fixture['dir'].'/home';
        $this->pmssEnsureDir($home.'/.lighttpd');
        $first = proc_open('exec '.$this->consoleLaunchCommand($fixture, $home, '', 2), [['file', '/dev/null', 'r'], ['file', $fixture['dir'].'/first.out', 'w'], ['file', '/dev/null', 'w']], $pipes);
        $this->assertTrue(is_resource($first), 'the first page load must start');
        for ($i = 0; $i < 500 && !is_file($fixture['dir'].'/spawns'); $i++) {
            usleep(10000);
        }
        $this->assertTrue(is_file($fixture['dir'].'/spawns'), 'the first load reached its ttyd start');
        $second = $this->pmssExecShellCommand($this->consoleLaunchCommand($fixture, $home));
        proc_close($first);

        $this->assertStringContainsString('Console is starting', $second['output']);
        $this->assertSame(1, count(file($fixture['dir'].'/spawns')), 'exactly one ttyd was started');
        $this->assertStringContainsString('<iframe id="terminal"', (string) file_get_contents($fixture['dir'].'/first.out'));
    }

    /** Run the launcher's wrapped command with a stand-in shell; optionally SIGHUP the wrapper like ttyd does.
     * The leading exec makes the wrapper itself the signalled process, not an outer shell. */
    private function runConsoleWrapper(string $shellCmd, string $marker, bool $hangup, string $ready = ''): void
    {
        $process = proc_open('exec '.\pmssConsoleShellCommand($shellCmd, $marker), array(array('file', '/dev/null', 'r'),
            array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')), $pipes);
        $this->assertTrue(is_resource($process), 'wrapper must start');
        if ($hangup) {
            // Signal only once the stand-in shell runs, so the wrapper's trap and marker line are already in place.
            for ($i = 0; $i < 500 && !is_file($ready); $i++) {
                usleep(10000);
            }
            $this->assertTrue(is_file($ready), 'the stand-in shell must be running before the connection drops');
            proc_terminate($process, 1);
        }
        proc_close($process);
    }

    public function testConsoleMarkerIsWrittenOnlyWhenTheShellItselfEnds(): void
    {
        $this->loadLifecycleHelpers();
        $dir = $this->pmssMakeTempDir('pmss-console-end-');
        // The marker path has a space and a quote: it must survive both shell quoting layers.
        $marker = $dir."/it's here/console.ended";
        mkdir(dirname($marker), 0700, true);
        // A shell that returns with status 0, and one that returns with a failing status.
        foreach (array("sh -c 'exit 0'", "sh -c 'exit 3'") as $shell) {
            $this->runConsoleWrapper($shell, $marker, false);
            $this->assertTrue(is_file($marker), 'exit ('.$shell.') must leave the session-ended marker');
            unlink($marker);
        }
        // A dropped connection: ttyd signals the wrapper with SIGHUP while the shell still runs.
        $ready = $dir.'/shell-running';
        $this->runConsoleWrapper('touch '.escapeshellarg($ready).'; sleep 2', $marker, true, $ready);
        $this->assertFalse(is_file($marker), 'a dropped connection must not leave the session-ended marker');
    }

    public function testConsoleEndedSessionIsReportedOnce(): void
    {
        $this->loadLifecycleHelpers();
        $marker = $this->pmssMakeTempDir('pmss-console-once-').'/console.ended';
        $this->assertFalse(\pmssConsoleSessionEnded($marker), 'no marker means the session did not end on purpose');
        touch($marker);
        $this->assertTrue(\pmssConsoleSessionEnded($marker));
        $this->assertFalse(is_file($marker), 'the marker is consumed so the next load starts a session');
        $this->assertFalse(\pmssConsoleSessionEnded($marker));
    }

    public function testConsolePageShowsEndedNoticeInsteadOfRelaunching(): void
    {
        $this->loadLifecycleHelpers();
        $ended = \pmssConsolePage(false, true);
        $this->assertStringContainsAllStrings(['Session ended', 'Start a new session', 'href="console.php"'], $ended);
        $this->assertStringNotContainsString('window.location.reload()', $ended);
        $this->assertStringNotContainsString('<iframe', $ended);
        $this->assertStringContainsString('href="console.php?mode=persist"', \pmssConsolePage(true, true));
        $live = \pmssConsolePage(false, false);
        $this->assertStringContainsAllStrings(['<iframe id="terminal"', 'Press ⏎ to Reconnect', 'window.location.reload()'], $live);
    }

    public function testConsoleLauncherChecksEndMarkerBeforeSpawning(): void
    {
        // A session that ended on purpose leaves its marker: the next load says so and starts nothing.
        $fixture = $this->consoleFixture();
        $home = $fixture['dir'].'/home';
        $this->pmssWriteFile($home.'/.lighttpd/console.ended', '');
        $ended = $this->pmssExecShellCommand($this->consoleLaunchCommand($fixture, $home));
        $this->assertStringContainsString('Session ended', $ended['output']);
        $this->assertFalse(file_exists($fixture['dir'].'/spawns'), 'an ended session is not relaunched');
        $this->assertFalse(file_exists($home.'/.lighttpd/console.ended'), 'the marker is consumed');

        $next = $this->pmssExecShellCommand($this->consoleLaunchCommand($fixture, $home));
        $this->assertStringContainsString('<iframe id="terminal"', $next['output']);
        $this->assertSame(1, count(file($fixture['dir'].'/spawns')), 'the load after the notice starts a new session');
    }

    /** Stand-in ttyd, plus the real launcher wrapped so its few host paths point into the fixture. */
    private function consoleFixture(): array
    {
        $dir = $this->pmssMakeTempDir('pmss-console-run-', 0700);
        $this->pmssWriteExecutableFile($dir.'/ttyd', <<<'SH'
#!/bin/sh
echo started >> "$CONSOLE_DIR/spawns"
printf '%s\n' "$@" > "$CONSOLE_DIR/argv"
printf '%s' "$HOME" > "$CONSOLE_DIR/home"
pwd > "$CONSOLE_DIR/cwd"
id -u > "$CONSOLE_DIR/uid"
sock=''; prev=''
for arg in "$@"; do [ "$prev" = '-i' ] && sock="$arg"; prev="$arg"; done
[ -n "$CONSOLE_DELAY" ] && sleep "$CONSOLE_DELAY"
: > "$sock"
SH
        );
        $source = preg_replace('/\A<\?php\n/', '', $this->pmssReadRepoFile('etc/skel/www/console.php'));
        $this->pmssWriteFile($dir.'/launch.php', <<<'PHP'
<?php
namespace {
    // The launcher names its process reader by string, which PHP resolves in the global namespace.
    function pmssConsoleTtydProcesses(...$arguments) { return \PMSS\ConsoleFixture\pmssConsoleTtydProcesses(...$arguments); }
}
namespace PMSS\ConsoleFixture {
function posix_getpwuid($uid) { return ['name' => 'fixtur01', 'dir' => getenv('CONSOLE_HOME')]; }
function is_file($path) { return $path === '/usr/bin/ttyd' ? true : \is_file($path); }
function is_executable($path) { return $path === '/usr/bin/ttyd' ? true : \is_executable($path); }
function exec($command) { \exec(str_replace('/usr/bin/ttyd', getenv('CONSOLE_DIR').'/ttyd', $command)); }
if (getenv('CONSOLE_MODE') !== false && getenv('CONSOLE_MODE') !== '') $_GET['mode'] = getenv('CONSOLE_MODE');
PHP
            ."\n".$source."\n}\n");
        return ['dir' => $dir];
    }

    /** Shell command that loads the launcher once as the fixture account; the ttyd stand-in is slowed by $delay seconds. */
    private function consoleLaunchCommand(array $fixture, string $home, string $mode = '', int $delay = 0): string
    {
        return 'env CONSOLE_DIR='.escapeshellarg($fixture['dir']).' CONSOLE_HOME='.escapeshellarg($home).' CONSOLE_MODE='.escapeshellarg($mode)
            .' CONSOLE_DELAY='.escapeshellarg($delay > 0 ? (string) $delay : '').' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg($fixture['dir'].'/launch.php').' 2>&1';
    }
}
