<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

class CronInlineCharacterizationTest extends EntrypointFixtureTestCase
{
    public function testLighttpdBusyLockDistinguishesAccountCheckFromMinuteRun(): void
    {
        $lockDir = $this->pmssMakeTempDir('pmss-lighttpd-busy-lock-', 0700);
        $lock = fopen($lockDir.'/pmss-checkLighttpdInstances.lock', 'c');
        $this->assertTrue(is_resource($lock));
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            foreach ([['account', 75], [null, 0]] as [$user, $expectedRc]) {
                $result = $this->pmssRunRepoPhpScriptCommand(
                    'scripts/cron/checkLighttpdInstances.php',
                    $user === null ? [] : [$user],
                    ['PMSS_RUNTIME_LOCK_DIR' => $lockDir]
                );
                $this->assertSame($expectedRc, $result['rc'], $result['output']);
                $this->assertSame(1, substr_count($result['output'], 'checkLighttpdInstances already running; skipping'));
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Run the certificate cron for one requesting account with every host effect recorded; certbot ends with $certbotRc. */
    private function webCertCronEffects(int $certbotRc): array
    {
        $stubs = <<<'STUBS'
namespace WebCertCronFixture;
$GLOBALS['events'] = [];
function note(...$effect) { $GLOBALS['events'][] = $effect; }
function posix_getuid() { return 0; }
function fopen($path, $mode) { return \fopen('php://memory', 'r'); }
function flock($handle, $operation) { return true; }
function shell_exec($command) { return "host.example.invalid\n"; }
function is_dir($path) { return in_array($path, ['/etc/letsencrypt/accounts', '/var/www/acme-challenge', '/home/fixtur01'], true) || \is_dir($path); }
function glob($pattern) { return ['/home/fixtur01/.request-web-certs']; }
function is_file($path) { return $path === '/scripts/util/createNginxConfig.php' ? true : (strpos($path, '/home/fixtur01/') === 0 ? false : \is_file($path)); }
function pmssReadRegularFileContentsVerified($path, $a = null, $b = 0) { return "default\n"; }
function pmssUserBillingIdentityRead($user, $name) { return 12345; }
function pmssWebPublicCertNames(...$arguments) { return ['name.example.invalid']; }
function exec($command, &$output = null, &$rc = null) { $output = []; $rc = strpos($command, 'certbot') === 0 ? $GLOBALS['certbotRc'] : 0; }
function pmssWebCertFlagWrite($user, $home, $name, $content) { note('flagWrite', $user, $home, $name); return true; }
function pmssWebCertFlagsClear($user, $home) { note('flagsClear', $user, $home); return true; }
function unlink($path) { note('unlink', $path); return true; }
function rename($from, $to) { note('rename', $to); return true; }
function copy($from, $to) { note('copy', $to); return true; }
function file_put_contents($path, $data, $flags = 0) { note('write', $path); return strlen((string) $data); }
function pmssReplaceAccountFileWithLegacyFallback(...$arguments) { note('replace'); return true; }
STUBS;
        $run = '$GLOBALS["certbotRc"] = '.$certbotRc.'; register_shutdown_function(function () { echo "\n@@".json_encode($GLOBALS["events"]); });'
            .$this->pmssEntrypointEvalSource('scripts/cron/webPublicCertsProcess.php', 'WebCertCronFixture');
        $result = $this->pmssExecInlinePhp($stubs.$run);
        $this->assertSame(0, $result['rc'], $result['output']);
        return $this->pmssDecodeJsonArray(substr($result['output'], (int) strrpos($result['output'], '@@') + 2), $result['output']);
    }

    /** Root cron never writes, replaces or unlinks an account's flag files itself: every change is made by the account-run helpers. */
    public function testWebPublicCertFlagsUseAccountBoundary(): void
    {
        $issued = $this->webCertCronEffects(0);
        $this->assertSame([['flagsClear', 'fixtur01', '/home/fixtur01']], $issued, 'an issued request clears the account flags as the account');
        $failed = $this->webCertCronEffects(1);
        $this->assertSame([['flagWrite', 'fixtur01', '/home/fixtur01', '.request-web-certs.failed']], $failed, 'a failed request leaves its marker as the account');

        // The helpers never act through a planted link: a symlinked flag is refused, a hard-linked marker loses only its own name.
        $account = (string) $this->pmssCurrentOwner();
        $call = function (string $home, string $helper) use ($account): string {
            return $this->pmssRunRepoInlinePhpRequire('scripts/lib/user/webCertFlags.php', 'var_export('.$helper.'('.var_export($account, true).', '.var_export($home, true)
                .($helper === 'pmssWebCertFlagWrite' ? ', ".request-web-certs", "default\n"' : '').'));', [], '2>&1');
        };
        $linked = $this->pmssMakeTempDir('pmss-cert-flag-symlink-');
        $this->pmssWriteFile($linked.'/target', 'kept');
        $this->assertTrue(symlink($linked.'/target', $linked.'/.request-web-certs'));
        $written = $call($linked, 'pmssWebCertFlagWrite');
        $this->assertSame('kept', file_get_contents($linked.'/target'), 'a symlinked flag is not written through');
        $this->assertSame('false', $written);
        $this->assertTrue(is_link($linked.'/.request-web-certs'));
        $hard = $this->pmssMakeTempDir('pmss-cert-flag-hardlink-');
        $this->pmssWriteFile($hard.'/target', 'kept');
        $this->assertTrue(link($hard.'/target', $hard.'/.request-web-certs.failed'));
        $this->assertSame('true', $call($hard, 'pmssWebCertFlagsClear'));
        $this->assertFalse(file_exists($hard.'/.request-web-certs.failed'));
        $this->assertSame('kept', file_get_contents($hard.'/target'), 'a hard-linked marker is unlinked, not emptied');
    }

    /** Run a shell command with recording stand-ins for the named programs; each records its arguments, one per line. */
    private function recordedArguments(string $command, array $programs): array
    {
        $dir = $this->pmssMakeTempDir('pmss-launch-record-');
        foreach ($programs as $program) {
            $this->pmssWriteExecutableFile($dir.'/bin/'.$program, "#!/bin/sh\nprintf '%s\\n' \"\$@\" > ".escapeshellarg($dir.'/'.$program.'.args')."\n");
        }
        // One shell runs the whole command, so the search path holds for every program in it.
        $this->pmssExecShellCommand('sh -c '.escapeshellarg($command), ['PATH' => $dir.'/bin:'.dirname(PHP_BINARY).':/usr/bin:/bin']);
        $recorded = [];
        foreach ($programs as $program) {
            $recorded[$program] = is_file($dir.'/'.$program.'.args') ? explode("\n", rtrim((string) file_get_contents($dir.'/'.$program.'.args'), "\n")) : null;
        }
        return $recorded;
    }

    /** Run one watchdog cron with its service loop recorded: returns the lock it takes and what each start spec builds for $user. */
    private function watchdogCronStarts(string $cron, string $user): array
    {
        $stubs = 'namespace WatchdogShellFixture; $GLOBALS["out"] = ["lock" => null, "starts" => []]; '
            .'function pmssCronLockAcquire($name, ...$rest) { $GLOBALS["out"]["lock"] = $name; return true; } function pmssUserLog(...$a) {} '
            .'function pmssReadRegularFileNetworkPort($path) { return 12345; } '
            // The rclone start asks the account's own login shell for its rclone version: the probe is answered here, as a release that serves its web UI on a socket.
            .'function pmssUserWatchdogProcessRunning($account, $process) { return false; } function pmssBuildUserShellCommand($account, $inner) { return "probe"; } '
            .'function pmssCommandCapture($command, $timeout = 0) { return ["rc" => 0, "stdout" => $command === "probe" ? "rclone v1.69.1\n" : "", "stderr" => ""]; } '
            .'function pmssBuildUserServiceShellCommand($account, $inner) { return json_encode([$account, $inner]); } '
            .'function pmssUserWatchdogRunService($heading, $marker, $names, $message, $specs, ...$rest) { foreach ($specs as $spec) $GLOBALS["out"]["starts"][$spec["processName"]] = json_decode($spec["command"]('.var_export($user, true).'), true); } ';
        $source = $this->pmssEntrypointEvalSource('scripts/cron/'.$cron, 'WatchdogShellFixture').' echo json_encode($GLOBALS["out"]);';
        return $this->pmssRunInlinePhpJson($stubs.$source, [], '2>&1');
    }

    /** The account name reaches `su` as one argument and the command as another, whatever the name holds; services start inside the account's slice. */
    public function testServiceWatchdogsUseSharedHelpersAndKeepCommands(): void
    {
        $dir = $this->pmssMakeTempDir('pmss-launch-marker-');
        $hostile = "x'; touch ".$dir."/injected; echo '";
        $inner = "cd ~; echo 'a'; touch ".$dir."/injected-inner";
        $built = $this->pmssRunRepoInlinePhpRequire('scripts/lib/runtime/commandShell.php', 'echo pmssBuildUserShellCommand('.var_export($hostile, true).', '.var_export($inner, true).');');
        $this->assertSame(['su' => [$hostile, '-c', $inner]], $this->recordedArguments($built, ['su']));

        // The service launch resolves the account's uid, starts its slice, then runs su inside a transient scope in that slice.
        $account = $this->pmssCurrentOwner();
        $launch = $this->pmssRunRepoInlinePhpRequire('scripts/lib/user/serviceLaunch.php', 'echo pmssBuildUserServiceShellCommand('.var_export($account, true).', '.var_export($inner, true).');');
        $recorded = $this->recordedArguments($launch, ['systemctl', 'systemd-run']);
        $slice = 'user-'.getmyuid().'.slice';
        $this->assertSame(['start', $slice], $recorded['systemctl']);
        $this->assertSame(['--scope', '--collect', '--quiet', '--slice='.$slice, '--', 'su', $account, '-c', $inner], $recorded['systemd-run']);
        $this->assertFalse(file_exists($dir.'/injected') || file_exists($dir.'/injected-inner'), 'nothing in the account name or the command ran as a command');

        // Each cron asks for its lock by name and builds its start shell through that helper, with the account name given as it is.
        foreach (['checkQbittorrentInstances.php' => ['checkQbittorrentInstances', 'qbittorrent-nox'],
            'checkRcloneInstances.php' => ['checkRcloneInstances', 'rclone'], 'checkDelugeInstances.php' => ['checkDelugeInstances', 'deluged']] as $cron => [$lock, $process]) {
            $out = $this->watchdogCronStarts($cron, $hostile);
            $this->assertSame($lock, $out['lock'], $cron);
            $this->assertTrue(isset($out['starts'][$process]), $cron.' starts '.$process.': '.json_encode(array_keys($out['starts'])));
            foreach ($out['starts'] as $name => [$account, $command]) {
                $this->assertSame($hostile, $account, $cron.' '.$name.': the account name is handed over whole');
                $this->assertStringNotContainsString('su ', $command, $cron.' '.$name.': the command does not switch accounts itself');
            }
            if ($process === 'rclone') {
                $this->assertStringContainsString('--rc-addr', $out['starts']['rclone'][1]);
                // This account name is far too long for a socket path, so the start falls back to the loopback port.
                $this->assertStringContainsString('127.0.0.1:12345', $out['starts']['rclone'][1], 'a socket path that does not fit keeps the port');
            }
        }
    }

    /** Run the media-stack watchdog cron with the root guard, account list and per-account checks recorded; the lock is held or free. */
    private function mediaStackCronRun(bool $lockHeld, int $findings): array
    {
        $lockDir = $this->pmssMakeTempDir('pmss-media-cron-lock-', 0700);
        $held = null;
        if ($lockHeld) {
            $held = fopen($lockDir.'/pmss-mediaStackInstancesCheck.lock', 'c');
            $this->assertTrue(is_resource($held) && flock($held, LOCK_EX | LOCK_NB), 'the test must hold the cron lock');
        }
        $stubs = 'namespace MediaStackCronFixture; $GLOBALS["events"] = []; $GLOBALS["findings"] = '.$findings.'; '
            .'function pmssRootGuardAuditAndKill($log) { $GLOBALS["events"][] = "guard"; return $GLOBALS["findings"]; } '
            .'function pmssListManagedUsersResult($script) { $GLOBALS["events"][] = "list"; return ["exitCode" => 0, "users" => ["fixtur01", "fixtur02"]]; } '
            .'function pmssMediaStackWatchdogRunUser($user, $home) { $GLOBALS["events"][] = "media:".$user; } '
            .'function pmssUserSystemdWatchdogRunUser($user, $home) { $GLOBALS["events"][] = "systemd:".$user; } '
            .'register_shutdown_function(function () { echo "\n@@".json_encode($GLOBALS["events"]); }); ';
        $source = $this->pmssEntrypointEvalSource('scripts/cron/mediaStackInstancesCheck.php', 'MediaStackCronFixture');
        $result = $this->pmssExecInlinePhp($stubs.$source, ['PMSS_RUNTIME_LOCK_DIR' => $lockDir]);
        if ($held !== null) fclose($held);
        $events = $this->pmssDecodeJsonArray(substr($result['output'], (int) strrpos($result['output'], '@@') + 2), $result['output']);
        return [$result['rc'], $events];
    }

    /** Root-run ARR apps are found and stopped before anything else, even when another run holds the lock; accounts are checked only by the run that holds it. */
    public function testMediaStackWatchdogKeepsRootGuardAndUserLoopSingleInstance(): void
    {
        $this->assertSame([1, ['guard']], $this->mediaStackCronRun(true, 2), 'a busy lock skips the account loop but not the guard, and reports the finding');
        $this->assertSame([0, ['guard']], $this->mediaStackCronRun(true, 0));
        $accounts = ['guard', 'list', 'media:fixtur01', 'systemd:fixtur01', 'media:fixtur02', 'systemd:fixtur02'];
        $this->assertSame([0, $accounts], $this->mediaStackCronRun(false, 0));
        $this->assertSame([1, $accounts], $this->mediaStackCronRun(false, 2), 'a finding still fails the run after the accounts were checked');
    }
}
