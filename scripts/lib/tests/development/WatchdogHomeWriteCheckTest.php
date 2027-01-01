<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

define('PMSS_HOME_WRITE_LIBRARY', true);
require_once dirname(__DIR__, 4).'/etc/seedbox/config/template.watchdog.home-write-check.php';

/** ADR 0301: the watchdog reboots for a stuck /home write path, never for load. */
class WatchdogHomeWriteCheckTest extends EntrypointFixtureTestCase
{
    private const LOGIC = 'etc/seedbox/config/template.watchdog.home-write-check.php';
    private const SHIM = 'etc/seedbox/config/template.watchdog.home-write-check.sh';
    private const HOME_MOUNTS = "/dev/md1 / ext4 rw,relatime 0 0\n/dev/md2 /home ext4 rw,noatime,commit=60 0 0\n";
    // Two real-shaped rows: major minor name reads merged sectors ms writes ...
    private const DISKSTATS = " 259 0 nvme0n1 933751 307654 14377812 113348 795037 2829505 35626871 849833 0 103108 974468\n"
        ."   9 2 md2 2591158 0 966324466 256471364 1107279 0 874236848 3371487188 1104 5688708 3627958552\n"
        ."   9 20 md20 1 0 8 1 55 0 8 1 0 1 2\n";

    public function testConfigHasNoLoadThresholdAndKeepsTheHeartbeat(): void
    {
        $conf = $this->pmssAssertRepoFileContainsAndOmitsStrings('etc/seedbox/config/template.watchdog.conf', [
            'watchdog-device = /dev/watchdog',
            'watchdog-timeout = 60',
            'interval = 10',
            'retry-timeout = 3600',
            'min-memory = 1',
            'test-directory = /etc/watchdog.d',
            "\nrealtime = yes\n",
        ], ['max-load', 'priority =']);
        // Comments may explain the removal, but no active directive may mention load.
        foreach (explode("\n", $conf) as $line) {
            $this->assertFalse(preg_match('/^\s*max-load/', $line) === 1, 'No load directive may remain: '.$line);
        }
    }

    public function testLogicNeverNamesAPathUnderHome(): void
    {
        // Run the check on a stuck fixture inside a jail: PHP may open only the fixture root, the check itself and the guard.
        // The guard records every refused access, including the ones the check silences with @.
        $root = $this->fixtureRoot();
        $this->pmssWriteRelativeFile($root, 'run/pmss-watchdog-home-write', '500 1107279 0');
        $jail = $this->pmssMakeTempDir('pmss-home-write-jail-');
        $guard = $this->pmssWriteFile($jail.'/guard.php', '<?php set_error_handler(static function ($no, $message) {'
            .' if (strpos($message, "open_basedir") !== false) file_put_contents(getenv("PMSS_HOME_WRITE_ROOT")."/violations", $message."\n", FILE_APPEND); return false; });');
        $logic = $this->pmssRepoPath(self::LOGIC);
        $result = $this->pmssExecArgvCommand([PHP_BINARY, '-n', '-d', 'open_basedir='.$root.':'.$logic.':'.$guard,
            '-d', 'auto_prepend_file='.$guard, $logic, 'test'], ['PMSS_HOME_WRITE_ROOT' => $root]);
        $this->assertSame(5, $result['rc'], 'The fixture is stuck, so the check must report it: '.$result['output']);
        $this->assertStringContainsString('STUCK', (string) file_get_contents($root.'/var/log/pmss/checkHomeWriteWatchdog.log'));
        $this->assertFalse(file_exists($root.'/violations'), 'The check reached outside its root: '.$this->pmssReadFileOrEmpty($root.'/violations'));
    }

    public function testMountSourcePrefersTheLastHomeEntryAndFallsBackToRoot(): void
    {
        $this->assertSame('/dev/md2', pmssHomeWriteMountSource(self::HOME_MOUNTS));
        $this->assertSame('/dev/md1', pmssHomeWriteMountSource("/dev/md1 / ext4 rw 0 0\n"));
        // A later mount shadows an earlier one at the same mountpoint.
        $this->assertSame('/dev/md3', pmssHomeWriteMountSource(self::HOME_MOUNTS."/dev/md3 /home ext4 rw 0 0\n"));
        // A mount below /home (a tenant's fuse mount) is another path and never selected.
        $this->assertSame('/dev/md2', pmssHomeWriteMountSource(self::HOME_MOUNTS."rclone /home/user/remote fuse.rclone rw 0 0\n"));
        // /home mounted from something that is not a /dev node: nothing to observe, no fallback to /.
        $this->assertSame('', pmssHomeWriteMountSource("/dev/md1 / ext4 rw 0 0\ntank/home /home zfs rw 0 0\n"));
        $this->assertSame('', pmssHomeWriteMountSource(''));
        $this->assertSame('', pmssHomeWriteMountSource("rootfs / rootfs rw 0 0\n"));
    }

    public function testCountersParseExactlyAndRejectMalformedInput(): void
    {
        $this->assertSame(1107279, pmssHomeWriteCompleted(self::DISKSTATS, 'md2'));
        // md20 is not md2, and a name absent from the table is null.
        $this->assertSame(55, pmssHomeWriteCompleted(self::DISKSTATS, 'md20'));
        $this->assertSame(null, pmssHomeWriteCompleted(self::DISKSTATS, 'md3'));
        $this->assertSame(null, pmssHomeWriteCompleted("9 2 md2 1 2 3\n", 'md2'));
        $this->assertSame(null, pmssHomeWriteCompleted("9 2 md2 1 2 3 4 x 6 7 8\n", 'md2'));

        $this->assertSame(617, pmssHomeWriteInflight("      33      617\n"));
        $this->assertSame(0, pmssHomeWriteInflight("       0        0\n"));
        foreach (['', '5', '1 2 3', 'a b', '-1 -2'] as $malformed) {
            $this->assertSame(null, pmssHomeWriteInflight($malformed), 'Malformed in-flight: '.$malformed);
        }
        $this->assertSame(5697, pmssHomeWriteUptime("5697.87 107.33\n"));
        $this->assertSame(null, pmssHomeWriteUptime('abc'));
        $this->assertSame(null, pmssHomeWriteUptime(''));

        $this->assertSame(['since' => 10, 'writes' => 20, 'logged' => 1], pmssHomeWriteParseState('10 20 1'));
        foreach (['', '10 20', '10 20 2', 'a 20 0', '10 20 0 9'] as $malformed) {
            $this->assertSame(null, pmssHomeWriteParseState($malformed), 'Malformed state: '.$malformed);
        }
    }

    public function testDecisionProgressingIdleAndStuck(): void
    {
        $open = ['since' => 100, 'writes' => 500, 'logged' => 0];

        // A trickle does not end a stall; only more than 300 completions does.
        $this->assertSame([['since' => 900, 'writes' => 501, 'logged' => 1], 5], pmssHomeWriteDecide($open, 900, 501, 40));
        $this->assertSame([['since' => 400, 'writes' => 800, 'logged' => 1], 5], pmssHomeWriteDecide($open, 400, 800, 40));
        $this->assertSame([['since' => 400, 'writes' => 801, 'logged' => 0], 0], pmssHomeWriteDecide($open, 400, 801, 40));
        // Idle: nothing in flight closes any window, however long it was open.
        $this->assertSame([null, 0], pmssHomeWriteDecide($open, 900, 500, 0));
        // First sight of pending writes opens a window and never fails.
        $this->assertSame([['since' => 900, 'writes' => 500, 'logged' => 0], 0], pmssHomeWriteDecide(null, 900, 500, 3));
        // Stuck with in-flight writes: fails at the window boundary, not one second before.
        $this->assertSame([$open, 0], pmssHomeWriteDecide($open, 100 + PMSS_HOME_WRITE_WINDOW - 1, 500, 3));
        $this->assertSame([['since' => 400, 'writes' => 500, 'logged' => 1], 5], pmssHomeWriteDecide($open, 100 + PMSS_HOME_WRITE_WINDOW, 500, 3));
        $this->assertSame([['since' => 1000, 'writes' => 500, 'logged' => 1], 5], pmssHomeWriteDecide($open, 100 + 3 * PMSS_HOME_WRITE_WINDOW, 500, 1));
        // A stuck device that drains its queue (nothing in flight) is no longer stuck.
        $this->assertSame([null, 0], pmssHomeWriteDecide($open, 100 + 3 * PMSS_HOME_WRITE_WINDOW, 500, 0));
        // Uptime going backwards means a new boot: the old window is void.
        $this->assertSame([['since' => 10, 'writes' => 500, 'logged' => 0], 0], pmssHomeWriteDecide($open, 10, 500, 3));
        // A counter that wrapped or reset is a change, not a stall.
        $this->assertSame([['since' => 5000, 'writes' => 3, 'logged' => 0], 0], pmssHomeWriteDecide($open, 5000, 3, 3));
    }

    public function testDeviceResolutionFollowsLinksAndRejectsNonBlockNames(): void
    {
        $root = $this->fixtureRoot();
        $this->pmssWriteFiles($root, ['dev/dm-3' => '', 'sys/class/block/dm-3/inflight' => "0 0\n"]);
        $this->pmssWriteSymlinks($root, ['dev/mapper/vg-home' => '../dm-3']);

        $this->assertSame('md2', pmssHomeWriteDeviceName('/dev/md2', $root));
        $this->assertSame('dm-3', pmssHomeWriteDeviceName('/dev/mapper/vg-home', $root), 'A dm link resolves to the kernel name.');
        $this->assertSame('', pmssHomeWriteDeviceName('/dev/missing', $root), 'A missing device node.');
        $this->assertSame('', pmssHomeWriteDeviceName('', $root));
        // A node with no matching sysfs entry cannot be observed.
        $this->pmssWriteFiles($root, ['dev/sdz' => '']);
        $this->assertSame('', pmssHomeWriteDeviceName('/dev/sdz', $root));
        // A link that leaves /dev is not a device name.
        $this->pmssWriteFiles($root, ['elsewhere/md2' => '']);
        $this->pmssWriteSymlinks($root, ['dev/escape' => '../elsewhere/md2']);
        $this->assertSame('', pmssHomeWriteDeviceName('/dev/escape', $root));
    }

    public function testDecisionTrickleSequenceKeepsFailingBeyondTheRetryTimeout(): void
    {
        // Completion bursts at the issue's recorded offsets from the first sample.
        $bursts = [10 => 2, 610 => 32, 1010 => 18, 1050 => 2, 1800 => 4, 1810 => 2];
        $state = null;
        $writes = 500;
        for ($seconds = 0; $seconds <= 4800; $seconds += 10) {
            // Continue with occasional 32-write bursts beyond the daemon's retry hour.
            $writes += $bursts[$seconds] ?? ($seconds >= 2410 && ($seconds - 2410) % 300 === 0 ? 32 : 0);
            [$state, $status] = pmssHomeWriteDecide($state, $seconds, $writes, 408);
            $this->assertSame($seconds < 300 ? 0 : 5, $status, 'Trickle at '.$seconds.' seconds.');
        }
    }

    public function testDecisionHealthyRatesAlwaysPassWithWritesInFlight(): void
    {
        // 1.8/s is the slowest working review sample; 168/s is the issue's busy host.
        foreach ([18, 1680] as $perSample) {
            $state = null;
            for ($seconds = 0; $seconds <= 4200; $seconds += 10) {
                [$state, $status] = pmssHomeWriteDecide($state, $seconds, 500 + intdiv($seconds, 10) * $perSample, 408);
                $this->assertSame(0, $status, $perSample.' completions per sample at '.$seconds.' seconds.');
            }
        }
    }

    public function testDecisionStallClearsWhenNormalWritesResume(): void
    {
        $state = null;
        for ($seconds = 0; $seconds <= 4200; $seconds += 10) {
            // Normal work resumes at 2000 s, inside the stuck window opened at 1800 s.
            $writes = 500 + ($seconds < 2000 ? 0 : (intdiv($seconds - 2000, 10) + 1) * 1680);
            [$state, $status] = pmssHomeWriteDecide($state, $seconds, $writes, 408);
            $this->assertSame($seconds >= 300 && $seconds < 2000 ? 5 : 0, $status, 'Recovery at '.$seconds.' seconds.');
        }
    }

    public function testDecisionIdleSequenceAlwaysPasses(): void
    {
        $state = ['since' => 0, 'writes' => 500, 'logged' => 1];
        for ($seconds = 0; $seconds <= 4200; $seconds += 10) {
            [$state, $status] = pmssHomeWriteDecide($state, $seconds, 500, 0);
            $this->assertSame([null, 0], [$state, $status], 'Idle at '.$seconds.' seconds.');
        }
    }

    public function testRunStuckLogCountsCompletionsAndSecondsFromTheJudgedWindow(): void
    {
        $root = $this->fixtureRoot();
        $this->pmssWriteRelativeFile($root, 'run/pmss-watchdog-home-write', '600 1107229 0');
        $this->assertSame(5, $this->runCheck($root));
        $this->assertSame('1000 1107279 1', file_get_contents($root.'/run/pmss-watchdog-home-write'));
        $this->assertStringContainsString('STUCK: 50 writes completed in 400s with writes in flight;',
            file_get_contents($root.'/var/log/pmss/checkHomeWriteWatchdog.log'));
        // Another full trickle window holds the verdict without repeating the episode log.
        $this->pmssWriteFiles($root, ['proc/uptime' => "1300.00 900.25\n",
            'proc/diskstats' => str_replace(' 1107279 ', ' 1107281 ', self::DISKSTATS)]);
        $this->assertSame(5, $this->runCheck($root));
        $this->assertSame('1300 1107281 1', file_get_contents($root.'/run/pmss-watchdog-home-write'));
        $this->assertSame(1, substr_count(file_get_contents($root.'/var/log/pmss/checkHomeWriteWatchdog.log'), 'STUCK'));
    }

    public function testRunStuckLogsOnceAndRecoversWhenWritesComplete(): void
    {
        $root = $this->fixtureRoot();
        $this->pmssWriteRelativeFile($root, 'run/pmss-watchdog-home-write', '500 1107279 0');
        $this->assertSame(5, $this->runCheck($root), 'Writes in flight, none completed for 500 s of uptime.');
        $this->assertSame('1000 1107279 1', file_get_contents($root.'/run/pmss-watchdog-home-write'));
        $this->assertSame(5, $this->runCheck($root));
        $log = file_get_contents($root.'/var/log/pmss/checkHomeWriteWatchdog.log');
        $this->assertSame(1, substr_count($log, 'STUCK'), 'Evidence is logged once per stuck episode.');
        $this->assertStringContainsAllStrings(['device=md2', 'writes_completed=1107279', 'write_inflight=617', 'psi_io=[some avg10=96.90'], $log);

        $this->pmssWriteRelativeFile($root, 'proc/diskstats', str_replace(' 1107279 ', ' 1107280 ', self::DISKSTATS));
        $this->assertSame(5, $this->runCheck($root), 'One completed write must not clear the retry timer.');
        $this->assertSame('1000 1107279 1', file_get_contents($root.'/run/pmss-watchdog-home-write'));
        $this->pmssWriteRelativeFile($root, 'proc/diskstats', str_replace(' 1107279 ', ' 1107580 ', self::DISKSTATS));
        $this->assertSame(0, $this->runCheck($root), '301 completed writes end it even inside the window.');
        $this->assertSame('1000 1107580 0', file_get_contents($root.'/run/pmss-watchdog-home-write'));
        $this->assertSame(1, substr_count(file_get_contents($root.'/var/log/pmss/checkHomeWriteWatchdog.log'), 'recovered'));
    }

    public function testRunBusyHostWithHugeLoadIsNeverStuck(): void
    {
        $root = $this->fixtureRoot();
        // The failure the load rule caused: load far over the old thresholds, writes still completing.
        $this->pmssWriteRelativeFile($root, 'proc/loadavg', "905.00 400.00 300.00 12/3000 1\n");
        $this->pmssWriteRelativeFile($root, 'run/pmss-watchdog-home-write', '10 1106000 0');
        $this->assertSame(0, $this->runCheck($root));
        $this->assertSame('1000 1107279 0', file_get_contents($root.'/run/pmss-watchdog-home-write'));
        $this->assertFalse(file_exists($root.'/var/log/pmss/checkHomeWriteWatchdog.log'), 'A healthy check writes no evidence.');
    }

    public function testRunIdleAndCorruptStateNeverFail(): void
    {
        $root = $this->fixtureRoot();
        $this->pmssWriteRelativeFile($root, 'sys/class/block/md2/inflight', "       0        0\n");
        $this->pmssWriteRelativeFile($root, 'run/pmss-watchdog-home-write', '1 1107279 0');
        $this->assertSame(0, $this->runCheck($root), 'Idle device: nothing pending, nothing stuck.');
        $this->assertFalse(file_exists($root.'/run/pmss-watchdog-home-write'), 'Idle closes the window.');

        $this->pmssWriteRelativeFile($root, 'sys/class/block/md2/inflight', "0 9\n");
        $this->pmssWriteRelativeFile($root, 'run/pmss-watchdog-home-write', 'garbage');
        $this->assertSame(0, $this->runCheck($root), 'Corrupt state restarts the window.');
        $this->assertSame('1000 1107279 0', file_get_contents($root.'/run/pmss-watchdog-home-write'));
    }

    public function testRunMissingDeviceAndUnreadableCountersFailOpenAndLogOncePerEpisode(): void
    {
        $root = $this->fixtureRoot();
        $this->pmssWriteRelativeFile($root, 'proc/mounts', "/dev/gone / ext4 rw 0 0\n/dev/gone /home ext4 rw 0 0\n");
        $this->pmssWriteRelativeFile($root, 'run/pmss-watchdog-home-write', '1 1107279 1');
        $this->assertSame(0, $this->runCheck($root));
        $this->assertSame(0, $this->runCheck($root));
        $log = file_get_contents($root.'/var/log/pmss/checkHomeWriteWatchdog.log');
        $this->assertSame(1, substr_count($log, 'cannot decide, treating as not stuck'), 'A repeated reason is logged once.');
        $this->assertStringContainsString('/dev/gone does not resolve to a block device', $log);

        // The reason changes: it is logged again.
        $this->pmssWriteRelativeFile($root, 'proc/mounts', self::HOME_MOUNTS);
        $this->pmssWriteRelativeFile($root, 'proc/diskstats', " 259 0 nvme0n1 1 1 1 1 1 1 1 1\n");
        $this->assertSame(0, $this->runCheck($root));
        $this->assertSame(2, substr_count(file_get_contents($root.'/var/log/pmss/checkHomeWriteWatchdog.log'), 'cannot decide'));

        foreach (['proc/uptime' => 'x', 'sys/class/block/md2/inflight' => '??'] as $file => $broken) {
            $fixed = $this->fixtureRoot();
            $this->pmssWriteRelativeFile($fixed, $file, $broken);
            $this->assertSame(0, $this->runCheck($fixed), $file.' unreadable must not fail the check.');
        }
    }

    public function testRunUsesTheRootDeviceWhenHomeIsNotSeparate(): void
    {
        $root = $this->fixtureRoot();
        $this->pmssWriteFiles($root, ['proc/mounts' => "/dev/md1 / ext4 rw 0 0\n", 'dev/md1' => '', 'sys/class/block/md1/inflight' => "0 4\n",
            'proc/diskstats' => " 9 1 md1 5 0 5 5 77 0 5 5\n", 'run/pmss-watchdog-home-write' => '100 77 0']);
        $this->assertSame(5, $this->runCheck($root));
        $this->assertStringContainsString('device=md1', file_get_contents($root.'/var/log/pmss/checkHomeWriteWatchdog.log'));
    }

    public function testShimPassesOnlyStatusFiveAndMapsEveryInterpreterFailureToSuccess(): void
    {
        $root = $this->pmssMakeTempDir('pmss-watchdog-shim-');
        $php = escapeshellarg(PHP_BINARY);
        foreach ([
            [5, '<?php exit(5);'],
            [0, '<?php exit(0);'],
            [0, '<?php exit(255);'],
            [0, '<?php undefined_function_call();'],
            [0, '<?php this is a parse error'],
            [0, '<?php exit(1);'],
            [0, '<?php exit(253);'],
        ] as $i => [$expected, $logic]) {
            $this->pmssWriteRelativeFile($root, 'logic'.$i.'.php', $logic);
            $this->assertSame($expected, $this->shim($root, $php, $root.'/logic'.$i.'.php', 'test'), 'Logic: '.$logic);
        }
        $this->assertSame(0, $this->shim($root, $php, $root.'/no-such-logic.php', 'test'), 'A missing script exits 1 under php.');
        $this->assertSame(0, $this->shim($root, escapeshellarg($root.'/no-php'), $root.'/logic0.php', 'test'), 'A missing interpreter exits 127.');
        $this->assertSame(5, $this->shim($root, $php, $root.'/logic1.php', 'repair 5'), 'A repair call must keep the reboot.');
    }

    public function testInstallerShipsTheCheckAndRestartsOnlyWhenSomethingChanged(): void
    {
        // The daemon reads its configuration and test directory only at start: stop then start (restart is cancelled by
        // wd_keepalive on Debian), and only when a file it loads changed.
        $stale = $this->observeWatchdogInstaller(['active' => true, 'installed' => ['etc/watchdog.d/home-write-check.sh' => "old\n"]]);
        $this->assertSame(['systemctl stop watchdog.service', 'systemctl start watchdog.service'], array_slice($stale['commands'], -2));
        $this->assertSame(1, count(array_keys($stale['commands'], 'systemctl enable --now watchdog.service', true)));
        $this->assertTrue(array_search('systemctl enable --now watchdog.service', $stale['commands'], true) < array_search('systemctl stop watchdog.service', $stale['commands'], true));
        $this->assertSame($stale['templates']['template.watchdog.home-write-check.sh'], $stale['installed']['etc/watchdog.d/home-write-check.sh'], 'the check is installed');
        $unchanged = $this->observeWatchdogInstaller(['active' => true, 'installed' => $stale['installed']]);
        $this->assertSame([], array_values(preg_grep('/^systemctl (stop|start|restart) /', $unchanged['commands'])), 'nothing changed, so the daemon is left alone');
        $inactive = $this->observeWatchdogInstaller(['active' => false, 'installed' => []]);
        $this->assertSame([], array_values(preg_grep('/^systemctl (stop|start|restart) /', $inactive['commands'])), 'enable --now starts an inactive daemon');
        $missingLogic = $this->observeWatchdogInstaller(['active' => false, 'installed' => [], 'withoutLogic' => true]);
        $this->assertSame([], $missingLogic['commands'], 'without the PHP logic the shim could only pass, so nothing is installed or enabled');
    }

    /** A fixture tree shaped like the kernel files the check reads: a healthy busy md2 under /home. */
    private function fixtureRoot(): string
    {
        $root = $this->pmssMakeTempDir('pmss-home-write-');
        $this->pmssWriteFiles($root, [
            'proc/mounts' => self::HOME_MOUNTS,
            'proc/diskstats' => self::DISKSTATS,
            'proc/uptime' => "1000.50 900.25\n",
            'proc/loadavg' => "107.00 163.00 161.00 4/900 1\n",
            'proc/pressure/io' => "some avg10=96.90 avg60=90.00 avg300=80.00 total=1\nfull avg10=50.00 avg60=40.00 avg300=30.00 total=1\n",
            'dev/md1' => '', 'dev/md2' => '',
            'sys/class/block/md2/inflight' => "      33      617\n",
            'sys/class/block/md1/inflight' => "       0        0\n",
            'run/.keep' => '', 'var/log/pmss/.keep' => '',
        ]);
        return $root;
    }

    /** Run the real script file as the daemon's shim does, against a fixture tree. */
    private function runCheck(string $root): int
    {
        $command = escapeshellarg(PHP_BINARY).' -n '.escapeshellarg($this->pmssRepoPath(self::LOGIC)).' test';
        $result = $this->pmssExecShellCommand($command, ['PMSS_HOME_WRITE_ROOT' => $root]);
        // `php -n` is how the shim runs it: a fatal here (a missing extension function) would be hidden by the
        // shim as "not stuck" and the check would never fire, so a run must end cleanly and print nothing.
        $this->assertSame('', $result['output'], 'The check must run silently under php -n.');
        $this->assertTrue(in_array($result['rc'], [0, 5], true), 'Unexpected status '.$result['rc']);
        return $result['rc'];
    }

    /** Run the shim template with the interpreter and logic paths swapped for fixtures. */
    private function shim(string $root, string $php, string $logic, string $args): int
    {
        $script = str_replace(['/usr/bin/php', '/etc/seedbox/config/template.watchdog.home-write-check.php'],
            [trim($php, "'"), $logic], $this->pmssReadRepoFile(self::SHIM));
        $this->pmssWriteRelativeFile($root, 'shim.sh', $script);
        return $this->pmssExecShellCommand('sh '.escapeshellarg($root.'/shim.sh').' '.$args, [], '>/dev/null 2>&1')['rc'];
    }

    /** Run the real watchdog installer against a fixture config dir and /etc; systemctl and install are recorded and simulated. */
    private function observeWatchdogInstaller(array $case): array
    {
        $root = $this->pmssMakeTempDir('pmss-watchdog-install-');
        $templates = ['template.watchdog.conf' => "conf\n", 'template.watchdog.network-check.sh' => "net\n", 'template.watchdog.home-write-check.sh' => "home\n",
            'template.watchdog.home-write-check.php' => "<?php\n"];
        if (!empty($case['withoutLogic'])) unset($templates['template.watchdog.home-write-check.php']);
        $this->pmssWriteFiles($root.'/config', $templates);
        $this->pmssWriteFiles($root, $case['installed']);
        $source = $this->pmssEntrypointSource($this->pmssReadRepoFile('scripts/lib/update/apps/watchdog.php'), '/^\h*require_once [^\n]+;\n/m');
        $script = 'namespace WatchdogInstallFixture;$GLOBALS["case"] = '.var_export($case, true).';$GLOBALS["root"] = '.var_export($root, true).';'.<<<'PHP'
function m($path) { return strpos($path, '/etc/') === 0 ? $GLOBALS['root'].$path : $path; }
function file_exists($path) { return $path === '/dev/watchdog' || \file_exists(m($path)); }
function filetype($path) { return $path === '/dev/watchdog' ? 'char' : \filetype(m($path)); }
function file_get_contents($path) { return \file_get_contents(m($path)); }
function pmssResolvePathFromEnv($name, $default) { return $GLOBALS['root'].'/config'; }
function pmssSystemdUnitState($operation, $unit) { return $operation === 'is-active' ? (!empty($GLOBALS['case']['active']) ? 'active' : 'inactive') : 'enabled'; }
function logMessage($message) {}
function pmssBuildCommand($command, array $arguments) { return $command.' '.implode(' ', $arguments); }
function runStep($description, $command) {
    if (strpos($command, 'install ') === 0) {
        [, , , $source, $target] = explode(' ', $command);
        if (!is_dir(dirname(m($target)))) mkdir(dirname(m($target)), 0755, true);
        copy($source, m($target));
    }
    $GLOBALS['commands'][] = $command;
    return 0;
}
$GLOBALS['commands'] = [];
PHP;
        $script .= 'eval('.var_export('namespace WatchdogInstallFixture;'.$source, true).');'
            .'echo json_encode(["commands" => $GLOBALS["commands"]]);';
        $result = $this->pmssDecodeFinalJsonArray($this->pmssExecInlinePhp($script), 'watchdog installer fixture run failed: ');
        $result['commands'] = array_values(array_filter($result['commands'], static function ($command): bool { return is_string($command) && strpos($command, 'systemctl') === 0; }));
        $result['templates'] = $templates;
        $result['installed'] = [];
        foreach (['etc/watchdog.conf', 'etc/watchdog.d/network-check.sh', 'etc/watchdog.d/home-write-check.sh'] as $path) {
            if (is_file($root.'/'.$path)) $result['installed'][$path] = (string) file_get_contents($root.'/'.$path);
        }
        return $result;
    }
}
