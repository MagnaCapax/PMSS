<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime.php';

class LighttpdSocketCleanupTest extends TestCase
{
    /** Missing directories are made by the account itself and a stale PHP socket is cleared, both before lighttpd is launched. */
    public function testStartScriptCreatesManagedDirectoriesViaSuBeforeLaunch(): void
    {
        foreach ([false, true] as $deflate) {
            $fixture = $this->accountFixture(false, false);
            if ($deflate) {
                $this->pmssWriteFile($fixture['home'].'/.lighttpd.conf', "server.port = 12345\ndeflate.cache-dir = \"/tmp/x\"\n");
            }
            $result = $this->accountFixtureRun($fixture);
            $this->assertSame(0, $result['rc'], $result['output']);
            $lines = $this->orderLines($fixture);
            $this->assertSame('launch socket=absent', array_pop($lines));
            $made = [];
            foreach ($lines as $line) {
                $this->assertSame(1, preg_match("/^su (\\S+) mkdir -p '(.+)'\$/", $line, $m), $line);
                $made[] = [$m[1], $m[2]];
            }
            $expected = ['.lighttpd', '.lighttpd/upload'] + ($deflate ? [2 => '.lighttpd/compress'] : []);
            $this->assertSame(array_map(function (string $relative) use ($fixture): array {
                return [$fixture['user'], $fixture['home'].'/'.$relative];
            }, $expected), $made);
        }

        $fixture = $this->accountFixture(false, true);
        $result = $this->accountFixtureRun($fixture);
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertSame(['launch socket=absent'], $this->orderLines($fixture), 'existing directories are left alone and the stale socket is gone before launch');

        // A link in place of a managed directory is refused: nothing is made behind it and nothing is launched.
        foreach (['.lighttpd', '.lighttpd/upload'] as $linked) {
            $fixture = $this->accountFixture(false, $linked === '.lighttpd/upload');
            $outside = $this->pmssMakeTempDir('pmss-lighttpd-outside-');
            if ($linked === '.lighttpd') {
                $this->pmssCreateSymlinkOrSkip($outside, $fixture['home'].'/.lighttpd');
            } else {
                $this->pmssRemoveTree($fixture['home'].'/.lighttpd/upload');
                $this->pmssCreateSymlinkOrSkip($outside, $fixture['home'].'/.lighttpd/upload');
            }
            $result = $this->accountFixtureRun($fixture);
            $this->assertSame(1, $result['rc'], $linked);
            $this->assertStringContainsString('Unable to prepare lighttpd directory', $result['output'], $linked);
            $this->assertSame(['.', '..'], scandir($outside), $linked);
            $this->assertSame([], $this->orderLines($fixture), $linked);
        }

        // A link in place of the PHP socket is never followed or removed, and nothing is launched.
        $fixture = $this->accountFixture(false, true);
        $target = $this->pmssWriteFile($fixture['root'].'/outside-target', 'keep');
        unlink($fixture['socket']);
        $this->pmssCreateSymlinkOrSkip($target, $fixture['socket']);
        $result = $this->accountFixtureRun($fixture);
        $this->assertSame(1, $result['rc']);
        $this->assertStringContainsString('Unable to remove stale lighttpd socket', $result['output']);
        $this->assertSame(['keep', true, []], [file_get_contents($target), is_link($fixture['socket']), $this->orderLines($fixture)]);
    }

    /** Only a valid account name is accepted, and a home path full of shell syntax reaches the launch command as plain text. */
    public function testStartScriptEntersUserHomeBeforeLaunchingLighttpd(): void
    {
        $fixture = $this->accountFixture(false, true);
        foreach (['../etc', 'a;touch pwned', '$(touch pwned)', 'a b', '-n', ''] as $malformed) {
            $result = $this->accountFixtureRun($fixture, $malformed);
            $this->assertStringContainsString('Invalid username', $result['output'], json_encode($malformed));
        }
        $this->assertSame([[], false], [$this->orderLines($fixture), file_exists('pwned')]);

        $fixture = $this->accountFixture(false, true, "pmss-lighttpd-home \$(touch pwned) 'q' `touch pwned2`;");
        $result = $this->accountFixtureRun($fixture);
        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertSame(['launch socket=absent'], $this->orderLines($fixture));
        // Run the recorded start command with lighttpd replaced by a printer, from an empty directory:
        // it must enter the home and name the config as plain words, and nothing else may run.
        $scratch = $this->pmssMakeTempDir('pmss-lighttpd-scratch-');
        $command = str_replace('/usr/sbin/lighttpd', 'pwd; printf "%s\n"', $this->pmssReadFileOrEmpty($fixture['command']));
        $printed = $this->pmssExecArgvCommand(['sh', '-c', 'cd '.escapeshellarg($scratch).' && '.$command]);
        $this->assertSame([realpath($fixture['home']), '-f', $fixture['home'].'/.lighttpd.conf'], $printed['lines'], $printed['output']);
        $this->assertSame(['.', '..'], scandir($scratch));
    }

    public function testRunningInstanceKeepsItsSocketAndSkipsLaunch(): void
    {
        $fixture = $this->startFixture(true);
        $result = $this->startFixtureRun($fixture);

        $this->assertSame(0, $result['rc'], $result['output']);
        $this->assertStringContainsString('already running', $result['output']);
        $this->assertSame('socket data', file_get_contents($fixture['socket']));
        $this->assertSame('', (string) @file_get_contents($fixture['launchLog']));
    }

    public function testStoppedInstanceRemovesStaleSocketAndAttemptsStart(): void
    {
        $fixture = $this->startFixture(false);
        $result = $this->startFixtureRun($fixture);

        $this->assertSame(0, $result['rc'], $result['output']);
        clearstatcache(true, $fixture['socket']);
        $this->assertFalse(file_exists($fixture['socket']), $result['output']);
        $this->assertTrue(is_dir($fixture['home'].'/.lighttpd/upload'));
        $this->assertStringContainsString('/usr/sbin/lighttpd -f', (string) file_get_contents($fixture['launchLog']));
    }

    /** A starter that finds the account lock held waits for it, then runs and leaves the lock free again. */
    public function testStarterWaitsForAccountLockAndReleasesIt(): void
    {
        $fixture = $this->accountFixture(true, true);
        $env = ['PMSS_RUNTIME_LOCK_DIR' => $fixture['locks'], 'PMSS_HOME_DIR' => $fixture['root'], 'PATH' => $fixture['bin'].':'.getenv('PATH')];
        $this->pmssWithEnv($env, function () use ($fixture): void {
            $path = \pmssRuntimeLockPath('pmss-lighttpdStart-'.$fixture['user'].'.lock');
            $held = $fixture['root'].'/lock-held';
            $release = $fixture['root'].'/lock-release';
            $holder = $starter = null;
            $holderPipes = $starterPipes = [];
            try {
                // A separate holder takes the lock, says so, and keeps it until the test creates the release file.
                $script = '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); touch($argv[2]); for ($i = 0; $i < 3000 && !file_exists($argv[3]); $i++) usleep(10000);';
                $holder = proc_open($this->pmssBuildArgvCommand([PHP_BINARY, '-r', $script, $path, $held, $release]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $holderPipes);
                $this->assertTrue(is_resource($holder));
                for ($attempt = 0; $attempt < 2000 && !file_exists($held); $attempt++) usleep(10000);
                $this->assertTrue(file_exists($held), 'holder must acquire the account lock');

                $starter = proc_open($this->pmssBuildArgvCommand([PHP_BINARY, dirname(__DIR__, 3).'/startLighttpd', $fixture['user']]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $starterPipes);
                $this->assertTrue(is_resource($starter));
                usleep(1000000);
                $this->assertTrue(proc_get_status($starter)['running'], 'the starter must wait while the lock is held');
                touch($release);

                $status = null;
                for ($attempt = 0; $attempt < 2000; $attempt++) {
                    $status = proc_get_status($starter);
                    if (!$status['running']) break;
                    usleep(10000);
                }
                $this->assertFalse($status['running'], 'the starter must continue once the lock is released');
                $this->assertSame([0, true], [$status['exitcode'], strpos((string) stream_get_contents($starterPipes[1]), 'already running') !== false]);
                $this->assertSame('socket data', file_get_contents($fixture['socket']));
                $released = \pmssLockFileAcquire($path, true);
                $this->assertTrue(is_resource($released), 'starter must release its lock');
                if (is_resource($released)) fclose($released);
            } finally {
                foreach ([$holder, $starter] as $process) if (is_resource($process)) proc_terminate($process);
                foreach (array_merge($holderPipes, $starterPipes) as $pipe) if (is_resource($pipe)) fclose($pipe);
                foreach ([$holder, $starter] as $process) if (is_resource($process)) proc_close($process);
            }
        });
    }

    public function testSocketCleanupFailureReleasesAccountLock(): void
    {
        $fixture = $this->startFixture(false);
        unlink($fixture['socket']);
        $this->pmssCreateSymlinkOrSkip($fixture['home'].'/.lighttpd.conf', $fixture['socket']);
        $result = $this->startFixtureRun($fixture);

        $this->assertSame(1, $result['rc']);
        $this->assertStringContainsString('Unable to remove stale lighttpd socket', $result['output']);
        $this->assertTrue(is_link($fixture['socket']));
        $this->assertSame('', (string) @file_get_contents($fixture['launchLog']));
        $this->pmssWithEnv(['PMSS_RUNTIME_LOCK_DIR' => $fixture['locks']], function () use ($fixture): void {
            $path = \pmssRuntimeLockPath('pmss-lighttpdStart-'.$fixture['user'].'.lock');
            $result = $this->pmssExecArgvCommand(['sudo', '-n', 'flock', '-n', $path, 'true']);
            $this->assertSame(0, $result['rc'], 'failed starter must release its lock');
        });
    }

    /**
     * The starter runs as the test account itself, so no root or second account is needed: `su` runs the
     * command it is given and records the account, and `systemd-run` records the launch instead of starting lighttpd.
     */
    private function accountFixture(bool $running, bool $withDirectories, string $rootPrefix = 'pmss-lighttpd-account-'): array
    {
        $user = $this->pmssCurrentOwner();
        $this->assertTrue($user !== '', 'the test needs a POSIX account to run as');
        $root = $this->pmssMakeTempDir($rootPrefix);
        $home = $root.'/'.$user;
        $socket = $home.'/.lighttpd/php.socket-0';
        $this->pmssWriteFile($home.'/.lighttpd.conf', 'server.port = 12345'."\n");
        if ($withDirectories) {
            $this->pmssEnsureDir($home.'/.lighttpd/upload');
            $this->pmssWriteFile($socket, 'socket data');
        }
        $marker = $root.'/running';
        if ($running) $this->pmssWriteFile($marker, '1');
        $order = $root.'/order.log';
        $command = $root.'/command';
        $bin = $this->pmssMakeTempDir('pmss-lighttpd-account-bin-');
        $this->pmssWriteExecutableFiles($bin, [
            'pgrep' => "#!/bin/sh\ntest -f ".escapeshellarg($marker)." || exit 1\nprintf \"12345\\n\"\n",
            'id' => "#!/bin/sh\nprintf '1234\\n'\n",
            'systemctl' => "#!/bin/sh\nexit 0\n",
            'ps' => "#!/bin/sh\nexit 0\n",
            'su' => "#!/bin/sh\nprintf 'su %s %s\\n' \"\$1\" \"\$3\" >> ".escapeshellarg($order)."\nexec sh -c \"\$3\"\n",
            'systemd-run' => "#!/bin/sh\nfor last; do :; done\nprintf '%s' \"\$last\" > ".escapeshellarg($command)."\n"
                .'if [ -e '.escapeshellarg($socket)." ]; then s=present; else s=absent; fi\nprintf 'launch socket=%s\\n' \"\$s\" >> ".escapeshellarg($order)."\n",
        ]);
        return compact('root', 'home', 'user', 'socket', 'bin', 'order', 'command') + ['locks' => $this->pmssMakeTempDir('pmss-lighttpd-account-locks-', 0700)];
    }

    private function accountFixtureRun(array $fixture, ?string $user = null): array
    {
        $result = $this->pmssExecArgvCommand([PHP_BINARY, dirname(__DIR__, 3).'/startLighttpd', $user ?? $fixture['user']], [
            'PATH' => $fixture['bin'].':'.getenv('PATH'), 'PMSS_HOME_DIR' => $fixture['root'], 'PMSS_RUNTIME_LOCK_DIR' => $fixture['locks'],
        ]);
        return ['rc' => $result['rc'], 'output' => $result['output']];
    }

    /** What the stand-ins recorded, in the order it happened. */
    private function orderLines(array $fixture): array
    {
        return array_values(array_filter(explode("\n", $this->pmssReadFileOrEmpty($fixture['order']))));
    }

    /** PATH stubs keep process detection and launch away from live services and /proc. */
    private function startFixture(bool $running): array
    {
        $result = $this->pmssExecArgvCommand(['sudo', '-n', 'true'], [], '2>/dev/null');
        if ($result['rc'] !== 0 || !is_array(posix_getpwnam('nobody'))) {
            throw new SkipTest('Root account fixture unavailable');
        }
        $root = $this->pmssMakeTempDir('pmss-lighttpd-start-home-');
        if (getenv('PMSS_TEST_TEMP_ROOT') === dirname($root)) chmod(dirname($root), 0755);
        $user = 'nobody';
        $home = $root.'/'.$user;
        $this->pmssEnsureDir($home.'/.lighttpd/upload');
        $this->pmssWriteFile($home.'/.lighttpd.conf', 'server.port = 12345'."\n");
        $socket = $home.'/.lighttpd/php.socket-0';
        $this->pmssWriteFile($socket, 'socket data');
        chmod($home, 0777);
        chmod($home.'/.lighttpd', 0777);
        chmod($root, 0711);
        $result = $this->pmssExecArgvCommand(['sudo', '-n', 'chown', 'nobody', $home], [], '');
        $this->assertSame(0, $result['rc']);
        $marker = $root.'/running';
        if ($running) $this->pmssWriteFile($marker, '1');
        $bin = $this->pmssMakeTempDir('pmss-lighttpd-start-bin-');
        $launchLog = $root.'/launch.log';
        $this->pmssWriteFile($launchLog, '');
        chmod($launchLog, 0666);
        $this->pmssWriteExecutableFiles($bin, [
            'pgrep' => '#!/bin/sh' . "\n" . 'test -f '.escapeshellarg($marker).' || exit 1' . "\n" . 'printf "12345\\n"' . "\n",
            'id' => "#!/bin/sh\nprintf '1234\\n'\n",
            'systemctl' => "#!/bin/sh\nexit 0\n",
            'systemd-run' => '#!/bin/sh' . "\n" . 'printf "%s\\n" "$*" >> '.escapeshellarg($launchLog)."\n",
            'ps' => "#!/bin/sh\nexit 0\n",
        ]);
        return compact('root', 'home', 'user', 'socket', 'bin', 'launchLog')
            + ['locks' => $this->pmssMakeTempDir('pmss-lighttpd-start-locks-', 0700)];
    }

    private function startFixtureRun(array $fixture): array
    {
        $result = $this->pmssExecArgvCommand(['sudo', '-n', 'env',
            'PATH='.$fixture['bin'].':'.getenv('PATH'), 'PMSS_HOME_DIR='.$fixture['root'],
            'PMSS_RUNTIME_LOCK_DIR='.$fixture['locks'], PHP_BINARY,
            dirname(__DIR__, 3).'/startLighttpd', $fixture['user']]);
        return ['rc' => $result['rc'], 'output' => $result['output']];
    }

}
