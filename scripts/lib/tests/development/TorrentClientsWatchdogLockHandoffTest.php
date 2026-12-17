<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * The client watchdogs hold the per-client switch lock on fd 9 while they launch. A daemon that
 * inherits fd 9 keeps that lock for its whole lifetime, and every Configure switch then answers
 * "A ... switch is already running" until the daemon stops.
 */
final class TorrentClientsWatchdogLockHandoffTest extends TestCase
{
    public function testEveryWatchdogLaunchClosesTheSwitchLockDescriptor(): void
    {
        foreach ([
            'scripts/cron/transmissionInstancesCheck.php' => ['transmission --launch >/dev/null 2>&1 9>&-'],
            'scripts/cron/checkDelugeInstances.php' => ['--launch deluged >/dev/null 2>&1) 9>&-', '--launch deluge-web >/dev/null 2>&1) 9>&-'],
            'scripts/cron/checkQbittorrentInstances.php' => ['--launch --held --system 9>&-', 'qbittorrent-nox -d 9>&-'],
        ] as $file => $needles) {
            $this->pmssAssertRepoFileContainsAllStrings($file, array_fill_keys(array_merge(['exec 9>>'], $needles), $file));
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
