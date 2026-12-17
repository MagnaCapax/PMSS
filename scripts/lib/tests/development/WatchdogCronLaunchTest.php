<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/**
 * The qBittorrent, Deluge and Transmission watchdog crons start a client as the account through one shell command each.
 * The real cron scripts run here with recorders for the account list and the service loop; the shell command each one
 * builds runs under bash with stub clients on PATH. While the client switch lock is held nothing starts, and a started
 * client never keeps the lock descriptor (or it would hold the lock for its whole life). The Deluge cron's restart
 * fallback runs with a stub killall and pgrep: a daemon that exits on SIGTERM is never sent SIGKILL.
 */
final class WatchdogCronLaunchTest extends TestCase
{
    private const USER = 'fixtur01';

    /** The child script: a cron script evaluated in a namespace whose stubs record what it asks for, then the $after code. */
    private function cronScript(string $cron, string $stubs, string $after): string
    {
        $path = $this->pmssRepoPath('scripts/cron/'.$cron);
        $script = 'namespace WatchdogLaunchFixture; function pmssCronLockAcquire(...$a) { return true; } function pmssUserLog(...$a) {} '
            .'function pmssBuildUserServiceShellCommand($user, $inner) { return $inner; } $GLOBALS["out"] = []; '.$stubs
            .'eval("namespace WatchdogLaunchFixture;".str_replace("__DIR__", '.var_export(var_export(dirname($path), true), true)
            .', substr(\file_get_contents('.var_export($path, true).'), strpos(\file_get_contents('.var_export($path, true).'), "<?php") + 5))); '.$after;
        return $script;
    }

    private function runCron(string $cron, string $stubs, string $after): array
    {
        return $this->pmssRunInlinePhpJson($this->cronScript($cron, $stubs, $after), [], '2>&1');
    }

    /** @return array<string,string> label => the start shell the cron builds for the fixture account */
    private function startShells(): array
    {
        $service = 'function pmssUserWatchdogRunService($h, $m, $n, $l, $specs, ...$r) { foreach ($specs as $s) $GLOBALS["out"][$s["processName"]] = $s["command"]("'.self::USER.'"); } ';
        $shells = $this->runCron('checkQbittorrentInstances.php', $service, 'echo json_encode($GLOBALS["out"]);')
            + $this->runCron('checkDelugeInstances.php', $service, 'echo json_encode($GLOBALS["out"]);');
        $transmission = $this->runCron('transmissionInstancesCheck.php',
            'function pmssListManagedUsersResult(...$a) { return []; } function pmssListManagedUsersFromResult($r) { return ["'.self::USER.'"]; } '
            .'function pmssUserServicesParked($u) { return false; } function pmssUserWatchdogBackoffActive($u, $s) { return false; } '
            .'function pmssLighttpdTransmissionSelected($u, $h) { return true; } function pmssTransmissionAccountEnabled($h) { return true; } '
            .'function pmssTorrentClientLauncherLivenessPids($u, $c) { return []; } function pmssTransmissionSocketPathIsSymlink($p) { return false; } '
            .'function stream_socket_client(...$a) { return false; } function pmssTransmissionSettingsApply($u, $h) { return true; } '
            .'function pmssUserWatchdogCommandRun($command, $s, $u, $svc) { $GLOBALS["out"]["transmission"] = $command; return ["rc" => 0]; } ',
            'echo json_encode($GLOBALS["out"]);');
        $this->assertSame(['qbittorrent-nox', 'deluged', 'deluge-web'], array_keys($shells));
        return $shells + $transmission;
    }

    /** Run one start shell in a fresh account home with stub clients; returns what was launched. */
    private function runStart(string $label, string $shell, bool $lockHeld, bool $selectedBuild): array
    {
        $home = realpath($this->pmssMakeTempDir('pmss-start-lock-'));
        $log = $home.'/launch.log';
        // Each stub records its name, arguments and whether it still holds descriptor 9 (the switch lock).
        $stub = "#!/bin/sh\nprintf '%s %s%s\\n' \"\$(basename \"\$0\")\" \"\$*\" \"\$([ -e /proc/\$\$/fd/9 ] && echo ' [holds lock]')\" >> ".escapeshellarg($log)."\n";
        $this->pmssWriteExecutableFiles($home.'/stubs', ['php' => $stub, 'qbittorrent-nox' => $stub, 'deluged' => $stub, 'deluge-web' => $stub]);
        $this->pmssEnsureDir($home.'/.config/pmss/torrentClients');
        if ($selectedBuild) {
            $this->pmssWriteFile($home.'/www/qbittorrentStart.php', '<?php');
            $this->pmssEnsureDir($home.'/bin/deluge');
            $this->assertTrue(symlink('v1', $home.'/bin/deluge/default'));
        }
        $held = null;
        if ($lockHeld) {
            $held = fopen($home.'/.config/pmss/torrentClients/'.($label === 'qbittorrent-nox' ? 'qbittorrent' : (strpos($label, 'deluge') === 0 ? 'deluge' : 'transmission')).'.lock', 'c');
            $this->assertTrue($held !== false && flock($held, LOCK_EX | LOCK_NB), 'the test must hold the switch lock');
        }
        $run = $this->pmssExecArgvCommand(['/bin/bash', '-c', str_replace('/home/'.self::USER, $home, $shell)], ['HOME' => $home, 'PATH' => $home.'/stubs:'.getenv('PATH')]);
        if ($held !== null) fclose($held);
        $this->assertSame(0, $run['rc'], $label.': '.$run['output']);
        $launched = is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
        return array_map(static function (string $line) use ($home): string { return str_replace($home, '%HOME%', $line); }, $launched);
    }

    public function testNoClientStartsWhileItsSwitchLockIsHeld(): void
    {
        foreach ($this->startShells() as $label => $shell) {
            foreach ([true, false] as $selectedBuild) {
                $this->assertSame([], $this->runStart($label, $shell, true, $selectedBuild), $label.' must not start while the switch lock is held');
            }
        }
    }

    public function testClientStartsOnceTheLockIsFreeAndDoesNotKeepTheLock(): void
    {
        $expected = [
            ['qbittorrent-nox', true, 'php %HOME%/www/torrentClientsResolve.php qbittorrent --launch --held --system'],
            ['qbittorrent-nox', false, 'qbittorrent-nox -d'],
            ['deluged', true, 'php %HOME%/www/torrentClientsResolve.php deluge --launch deluged'],
            ['deluged', false, 'deluged -l %HOME%/.delugeLog -L info'],
            ['deluge-web', true, 'php %HOME%/www/torrentClientsResolve.php deluge --launch deluge-web'],
            ['deluge-web', false, 'deluge-web -l %HOME%/.delugeWebLog -L info'],
            ['transmission', true, 'php %HOME%/www/torrentClientsResolve.php transmission --launch'],
        ];
        $shells = $this->startShells();
        foreach ($expected as [$label, $selectedBuild, $line]) {
            $this->assertSame([$line], $this->runStart($label, $shells[$label], false, $selectedBuild), $label.($selectedBuild ? ' (selected build)' : ' (default build)'));
        }
    }

    public function testDelugeRestartFallbackSendsTermAndNoKillWhenTheDaemonExits(): void
    {
        $state = $this->pmssMakeTempDir('pmss-deluge-fallback-');
        // pgrep reports a running process until killall has been called once; killall records its arguments.
        $this->pmssWriteExecutableFiles($state.'/bin', [
            'pgrep' => "#!/bin/sh\n[ -e ".escapeshellarg($state.'/killed')." ] && exit 1\nprintf '99999999\\n'\n",
            'killall' => "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> ".escapeshellarg($state.'/killall.log')."\n: > ".escapeshellarg($state.'/killed')."\n",
        ]);
        $stubs = 'function pmssUserWatchdogRunService($h, $m, $n, $l, $specs, $builder = null) { $GLOBALS["out"] = $builder("'.self::USER.'"); } '
            .'function pmssUserWatchdogServiceSpec(...$a) { return $a; } function pmssDelugeCredentialReadyForStart($u) { return true; } '
            .'function pmssDelugeUploadThrottleNeedsUpdate($u) { return true; } function pmssDelugeHostlistSyncLocalclientPassword($u) { return false; } '
            .'function pmssUserWatchdogApplyManagedConfigWhenStopped($u, $running, $f) {} '
            .'require '.var_export($this->pmssRepoPath('scripts/lib/user/delugeUploadThrottle.php'), true).'; ';
        $script = $this->cronScript('checkDelugeInstances.php', $stubs, 'echo json_encode($GLOBALS["out"]);');
        $result = $this->pmssExecInlinePhp($script, ['PATH' => $state.'/bin:'.getenv('PATH')], '2>&1');
        $this->assertStringContainsString('{"deluged":false}', $result['output']);
        $this->assertSame(['-15 -u '.self::USER.' -- deluged', '-15 -u '.self::USER.' -- deluge-web'],
            array_values(array_filter(explode("\n", (string) @file_get_contents($state.'/killall.log')))));
    }
}
