<?php
/** Verify boot cron restores preserve complete files, the update hold and final ordering. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';
require_once dirname(__DIR__, 2).'/update/services/systemd.php';

class RootCronUpdateHoldTest extends TestCase
{
    use UpdateStep2FlowTrait;

    public function testRcLocalRestoresCronOnlyWithoutAnUpdateHold(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.rc.local');
        // Execute only the cron block, with every host path redirected to private fixtures.
        $this->assertSame(1, preg_match(
            '~^if \[ -f /etc/seedbox/config/root\.cron \].*?^fi$~ms',
            $template,
            $matches
        ));
        $this->assertSame(1, preg_match("~^ExecStartPre=-/bin/sh -c '(.*)'$~m",
            \pmssCronRestartDropinContent(4), $start));

        $updated = "# updated cron fixture\n";
        // Installed-file states as [content, mode, second hard link]. Debian cron skips a crontab that is group or other
        // writable or has a second link, whatever its content, so those two states must be replaced although they match.
        $states = [null, ['', 0644, false], ["# existing cron fixture\n", 0644, false], [$updated, 0644, false],
            [$updated, 0666, false], [$updated, 0644, true]];
        foreach ([['bash', $matches[0]], ['sh', $start[1]]] as [$shell, $command]) {
            foreach ([[false, false], [false, true], [true, false], [true, true]] as [$hasTemplate, $hasHold]) {
                foreach ($states as $state) {
                    $previous = $state[0] ?? null;
                    foreach ([false, true] as $installFails) {
                        $root = $this->pmssMakeTempDir('pmss-cron-update-hold-');
                        $paths = [
                            '/etc/seedbox/config/root.cron' => $root.'/root.cron',
                            '/run/pmss-root-cron-disabled' => $root.'/hold',
                            '/etc/cron.d/pmss' => $root.'/cron',
                            '/etc/cron.d/.pmss.new' => $root.'/.pmss.new',
                            '/etc/cron.d/.pmss.start' => $root.'/.pmss.start',
                        ];
                        if ($hasTemplate) {
                            $this->pmssWriteFile($root.'/root.cron', "# updated cron fixture\n");
                        }
                        if ($hasHold) {
                            $this->pmssWriteFile($root.'/hold', "update\n");
                        }
                        $inodeBefore = null;
                        if ($state !== null) {
                            $this->pmssWriteFile($root.'/cron', $previous);
                            chmod($root.'/cron', $state[1]);
                            if ($state[2]) {
                                $this->assertTrue(link($root.'/cron', $root.'/cron.link'));
                            }
                            touch($root.'/cron', 946684800);
                            $inodeBefore = fileinode($root.'/cron');
                        }
                        if ($installFails) {
                            // A failed copy can truncate its destination; it must never touch the live file.
                            $this->pmssWriteExecutableFile($root.'/install', "#!/bin/sh\n: > \"\$4\"\nexit 1\n");
                        }

                        $script = strtr($command, array_map('escapeshellarg', $paths));
                        foreach (array_keys($paths) as $hostPath) {
                            $this->assertStringNotContainsString($hostPath, $script);
                        }
                        $run = $this->pmssExecArgvCommand([$shell, '-c', $script], ['PATH' => $root.':'.getenv('PATH')]);
                        // A matching file that cron accepts is left alone; anything else is replaced.
                        $acceptable = $state !== null && $previous === $updated && $state[1] === 0644 && !$state[2];
                        $attempted = $hasTemplate && !$hasHold && !$acceptable;
                        // ExecStartPre ignores failure via its '-' prefix; rc.local already masks it.
                        $this->assertSame($shell === 'sh' && $attempted && $installFails ? 1 : 0, $run['rc']);
                        $this->assertSame('', $run['output']);
                        $expected = $attempted && !$installFails ? $updated : $previous;
                        clearstatcache();
                        $this->assertSame($expected !== null, is_file($root.'/cron'));
                        $this->assertSame($hasHold, is_file($root.'/hold'));
                        if ($expected !== null) {
                            $this->assertSame($expected, $this->pmssReadFileOrEmpty($root.'/cron'));
                        }
                        if ($attempted && !$installFails) {
                            $this->assertSame(0644, fileperms($root.'/cron') & 0777);
                            if ($inodeBefore !== null) {
                                // Published by rename: a new file replaces the old one, which is never written through.
                                $this->assertTrue($inodeBefore !== fileinode($root.'/cron'), 'the old file is replaced, not rewritten');
                            }
                        } elseif ($state !== null) {
                            // Fixed old mtime detects a rewrite even when the filesystem reuses its inode.
                            $this->assertSame(946684800, filemtime($root.'/cron'));
                            $this->assertSame($state[1], fileperms($root.'/cron') & 0777);
                        }
                        if ($state !== null && $state[2]) {
                            $this->assertSame($previous, $this->pmssReadFileOrEmpty($root.'/cron.link'), 'the second link keeps the old content');
                        }
                    }
                }
            }
        }
    }

    public function testRcLocalStartsThePermissionSweepOnlyWithoutAnUpdateHold(): void
    {
        $template = $this->pmssReadRepoFile('etc/seedbox/config/template.rc.local');
        // update-step2 runs userPermissions.php for every account itself, under the same per-account lock, so a sweep started
        // inside an update only makes it wait. The sweep command stands once, alone inside the guard on the update hold marker.
        $this->assertSame(1, preg_match(
            '~^if \[ ! -e /run/pmss-root-cron-disabled \]; then\n[ \t]+nohup /scripts/listUsers\.php \| xargs -n1 '
                .'/scripts/util/userPermissions\.php >> /dev/null 2>&1 &\nfi$~m',
            $template,
            $matches
        ), 'the sweep is the only command inside the update-hold guard');
        $this->assertSame(1, substr_count($template, '/scripts/util/userPermissions.php'), 'the sweep command appears once, inside the guard');

        foreach ([false, true] as $hasHold) {
            $root = $this->pmssMakeTempDir('pmss-rc-sweep-hold-');
            $this->pmssWriteFile($root.'/listUsers.sh', "printf '%s\\n' alice bob\n");
            $this->pmssWriteFile($root.'/userPermissions.sh', "printf '%s\\n' \"\$1\" >> ".escapeshellarg($root.'/swept')."\n");
            if ($hasHold) {
                $this->pmssWriteFile($root.'/hold', "update\n");
            }
            // Execute only the guarded fragment, with the marker and both scripts redirected to private fixtures.
            $paths = [
                '/run/pmss-root-cron-disabled' => escapeshellarg($root.'/hold'),
                '/scripts/listUsers.php' => 'bash '.escapeshellarg($root.'/listUsers.sh'),
                '/scripts/util/userPermissions.php' => 'bash '.escapeshellarg($root.'/userPermissions.sh'),
            ];
            $script = strtr($matches[0], $paths);
            foreach (array_keys($paths) as $hostPath) {
                $this->assertStringNotContainsString($hostPath, $script);
            }
            // The sweep runs in the background: wait for it, as rc.local's exit does not.
            $result = $this->pmssExecArgvCommand(['bash', '-c', $script."\nwait\n"]);
            $this->assertSame(0, $result['rc'], $result['output']);
            clearstatcache();
            $this->assertSame($hasHold ? '' : "alice\nbob\n", $this->pmssReadFileOrEmpty($root.'/swept'),
                $hasHold ? 'no account is swept while update.php holds the marker' : 'at boot, with no marker, every account is swept');
        }
    }

    public function testUpdateHoldsCronBeforeRemovalAndRestoresAfterIdleWork(): void
    {
        // Run the disabling step of the update bootstrap with its file operations recorded: the guard that restores root cron is
        // registered and the hold marker is written before the cron file is removed.
        $bootstrap = $this->pmssReadRepoFile('scripts/update.php');
        $start = strpos($bootstrap, 'function pmssDisableRootCronForUpdateStep2()');
        $this->assertTrue($start !== false);
        $end = strpos($bootstrap, "\n}\n", $start);
        $function = substr($bootstrap, $start, $end + 3 - $start);
        $events = $this->pmssRunInlinePhpJson('namespace RootCronHoldFixture; $GLOBALS["events"] = [];'
            .'function pmssRegisterRootCronRestoreGuard() { $GLOBALS["events"][] = ["guard"]; }'
            .'function logmsg($message) {} function is_link($path) { return false; }'
            .'function is_file($path) { return $path === "/etc/cron.d/pmss"; } function file_exists($path) { return $path === "/etc/cron.d/pmss"; }'
            .'function file_get_contents($path) { return "cron body"; }'
            .'function file_put_contents($path, $data) { $GLOBALS["events"][] = ["write", $path, $data]; return strlen($data); }'
            .'function pmssRemoveFileFatal($path, $label) { $GLOBALS["events"][] = ["remove", $path]; }'
            .$function
            .'pmssDisableRootCronForUpdateStep2(); echo json_encode([$GLOBALS["events"], $GLOBALS["PMSS_ROOT_CRON_BACKUP_CONTENT"], $GLOBALS["PMSS_ROOT_CRON_DISABLED_BY_UPDATE"]]);');
        [$order, $backup, $disabled] = $events;
        $this->assertSame([['guard'], ['write', '/run/pmss-root-cron-disabled', "update\n"], ['remove', '/etc/cron.d/pmss']], $order);
        $this->assertSame('cron body', $backup, 'the cron file is kept for the restore');
        $this->assertTrue($disabled);
        // The update then does all its idle-time work before root cron comes back: templates, the storage benchmark and the BFQ restore, then the cron file.
        $steps = $this->pmssUpdateStep2Steps();
        $positions = [];
        foreach (['Applying runtime service templates|pmssApplyRuntimeTemplates', 'Running post-install storage benchmark|pmssStorageBenchmarkPostInstallRun',
            'Restoring direct BFQ weights before root cron restore', 'Refreshing root cron configuration'] as $step) {
            $found = array_search($step, $steps, true);
            $this->assertTrue($found !== false, 'the update runs: '.$step);
            $positions[] = $found;
        }
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'root cron is restored only after the update work that must run without it');
    }
}
