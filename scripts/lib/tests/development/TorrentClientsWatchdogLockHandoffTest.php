<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

/**
 * The client watchdogs hold the per-client switch lock on fd 9 while they launch. A daemon that
 * inherits fd 9 keeps that lock for its whole lifetime, and every Configure switch then answers
 * "A ... switch is already running" until the daemon stops.
 */
final class TorrentClientsWatchdogLockHandoffTest extends TestCase
{
    /** The start commands one watchdog script builds for an account called fixtur01, captured by running the script with its host calls replaced. */
    private function watchdogLaunchCommands(string $cron, string $stubs): array
    {
        $source = $this->pmssReadRepoFile($cron);
        $source = str_replace('__DIR__', var_export($this->pmssRepoPath(dirname($cron)), true), substr($source, strpos($source, '<?php') + 5));
        return $this->pmssRunInlinePhpJson('namespace WatchdogLaunchFixture;function pmssCronLockAcquire(...$args) { return true; }'
            .'function pmssBuildUserServiceShellCommand($user, $command) { return $command; }'.$stubs
            .'eval('.var_export('namespace WatchdogLaunchFixture;'.$source, true).');');
    }

    public function testEveryWatchdogLaunchClosesTheSwitchLockDescriptor(): void
    {
        if (trim((string) shell_exec('command -v flock')) === '') {
            throw new SkipTest('flock(1) is required for the descriptor hand-off check');
        }
        $services = 'function pmssUserWatchdogRunService($label, $flag, $processes, $message, $specs, ...$rest) {'
            .FunctionObservationTestCase::pmssObservationRowsSource('foreach ($specs as $spec) $rows[$spec["processName"]] = $spec["command"]("fixtur01");').'}';
        $deluge = $this->watchdogLaunchCommands('scripts/cron/checkDelugeInstances.php', $services);
        $qbittorrent = $this->watchdogLaunchCommands('scripts/cron/checkQbittorrentInstances.php', $services);
        $transmission = $this->watchdogLaunchCommands('scripts/cron/transmissionInstancesCheck.php', 'function pmssListManagedUsersResult() { return null; }'
            .'function pmssListManagedUsersFromResult($result) { return array("fixtur01"); } function pmssUserServicesParked($user) { return false; }'
            .'function pmssUserWatchdogBackoffActive($user, $name) { return false; } function pmssLighttpdTransmissionSelected($user, $home) { return true; }'
            .'function pmssTransmissionAccountEnabled($home) { return true; } function pmssTorrentClientLauncherLivenessPids($user, $client) { return array(); }'
            .'function pmssTransmissionSocketPathIsSymlink($path) { return false; } function stream_socket_client(...$args) { return false; }'
            .'function pmssTransmissionSettingsApply($user, $home) { return true; } function pmssUserLog($user, $message) {}'
            .'function pmssUserWatchdogCommandRun($command, $timeout, $user, $name) { echo json_encode(array("transmission" => $command)); return array("rc" => 0); }');
        // Each launch runs against a daemon that stays up; the switch lock must be free once the watchdog's shell has exited.
        foreach ([
            'transmission' => [$transmission['transmission'], 'transmission', []],
            'deluged' => [$deluge['deluged'], 'deluge', []], 'deluge-web' => [$deluge['deluge-web'], 'deluge', []],
            'deluged launcher' => [$deluge['deluged'], 'deluge', ['bin/deluge/default']],
            'deluge-web launcher' => [$deluge['deluge-web'], 'deluge', ['bin/deluge/default']],
            'qbittorrent' => [$qbittorrent['qbittorrent-nox'], 'qbittorrent', []],
            'qbittorrent launcher' => [$qbittorrent['qbittorrent-nox'], 'qbittorrent', ['www/qbittorrentStart.php']],
        ] as $label => [$command, $client, $present]) {
            $root = $this->pmssMakeTempDir('pmss-watchdog-launch-');
            $this->pmssEnsureDir($root.'/home/.config/pmss/torrentClients');
            foreach ($present as $path) {
                if ($path === 'bin/deluge/default') {
                    $this->pmssEnsureDir($root.'/home/bin/deluge/target');
                    symlink($root.'/home/bin/deluge/target', $root.'/home/bin/deluge/default');
                } else {
                    $this->pmssWriteFile($root.'/home/'.$path, "<?php\n");
                }
            }
            foreach (['php', 'deluged', 'deluge-web', 'transmission-daemon', 'qbittorrent-nox'] as $tool) {
                $this->pmssWriteExecutableFile($root.'/bin/'.$tool, "#!/bin/sh\nsleep 20 >/dev/null 2>&1 </dev/null &\necho \$! >> ".escapeshellarg($root.'/pids')."\n", 0777);
            }
            $command = str_replace('/home/fixtur01', $root.'/home', $command);
            $run = $this->pmssExecShellCommand('sh -c '.escapeshellarg($command), ['HOME' => $root.'/home', 'PATH' => $root.'/bin:'.getenv('PATH')], '2>&1');
            $this->assertSame(0, $run['rc'], $label.': '.$run['output']);
            $this->assertTrue(is_file($root.'/pids'), $label.': the daemon was started');
            $lock = $this->pmssExecShellCommand('flock -n '.escapeshellarg($root.'/home/.config/pmss/torrentClients/'.$client.'.lock').' true', [], '');
            foreach (preg_split('/\s+/', trim((string) file_get_contents($root.'/pids'))) as $pid) {
                if ((int) $pid > 1) posix_kill((int) $pid, 9);
            }
            $this->assertSame(0, $lock['rc'], $label.': the daemon holds the switch lock');
        }
    }
    public function testBackgroundDaemonStartedWithTheDescriptorClosedDoesNotHoldTheLock(): void
    {
        if (trim((string) shell_exec('command -v flock')) === '') {
            throw new SkipTest('flock(1) is required for the descriptor hand-off check');
        }
        $dir = $this->pmssMakeTempDir('pmss-watchdog-lock-');
        $lock = $dir.'/transmission.lock';
        $pidFile = $dir.'/daemon.pid';
        $daemon = 'sleep 5 >/dev/null 2>&1 </dev/null & echo $! >'.escapeshellarg($pidFile);
        foreach (['leaks' => $daemon, 'closed' => '{ '.$daemon.'; } 9>&-'] as $label => $launch) {
            $result = $this->pmssExecShellCommand('sh -c '.escapeshellarg('exec 9>>'.escapeshellarg($lock).'; flock -n 9 || exit 3; '.$launch), [], '');
            $this->assertSame(0, $result['rc'], $label);
            $result = $this->pmssExecShellCommand('flock -n '.escapeshellarg($lock).' true', [], '');
            $this->assertSame($label === 'closed' ? 0 : 1, $result['rc'], $label.': lock state after the watchdog shell exits');
            $pid = (int) trim((string) @file_get_contents($pidFile));
            if ($pid > 1) posix_kill($pid, 9);
            usleep(100000);
        }
    }
}
