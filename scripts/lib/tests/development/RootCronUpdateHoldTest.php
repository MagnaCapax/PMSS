<?php
/** Verify rc.local respects the phase-2 root-cron hold and final restore ordering. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';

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

        foreach ([false, true] as $hasTemplate) {
            foreach ([false, true] as $hasHold) {
                foreach ([false, true] as $hasTarget) {
                    $root = $this->pmssMakeTempDir('pmss-cron-update-hold-');
                    $paths = [
                        '/etc/seedbox/config/root.cron' => $root.'/root.cron',
                        '/run/pmss-root-cron-disabled' => $root.'/hold',
                        '/etc/cron.d/pmss' => $root.'/cron',
                    ];
                    if ($hasTemplate) {
                        $this->pmssWriteFile($root.'/root.cron', "# updated cron fixture\n");
                    }
                    if ($hasHold) {
                        $this->pmssWriteFile($root.'/hold', "update\n");
                    }
                    if ($hasTarget) {
                        $this->pmssWriteFile($root.'/cron', "# existing cron fixture\n");
                    }

                    $script = strtr($matches[0], array_map('escapeshellarg', $paths));
                    foreach (array_keys($paths) as $hostPath) {
                        $this->assertStringNotContainsString($hostPath, $script);
                    }
                    $this->pmssAssertArraySubsetSame(['rc' => 0, 'output' => ''],
                        $this->pmssExecArgvCommand(['bash', '-c', $script]));
                    $restored = $hasTemplate && !$hasHold;
                    clearstatcache();
                    $this->assertSame($restored || $hasTarget, is_file($root.'/cron'));
                    $this->assertSame($hasHold, is_file($root.'/hold'));
                    if ($restored || $hasTarget) {
                        $this->assertSame(
                            $restored ? "# updated cron fixture\n" : "# existing cron fixture\n",
                            $this->pmssReadFileOrEmpty($root.'/cron')
                        );
                    }
                    if ($restored) {
                        $this->assertSame(0644, fileperms($root.'/cron') & 0777);
                    }
                }
            }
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
