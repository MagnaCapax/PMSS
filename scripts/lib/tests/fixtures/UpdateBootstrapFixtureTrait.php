<?php
namespace PMSS\Tests;

/**
 * Runs the updater's bootstrap functions in a child process against a private tree.
 *
 * The child loads a copy of scripts/update.php whose fixed system locations (root cron file and
 * template, the phase helper scripts, the systemd directory, the update log) point into a temp root.
 * The helpers are small stand-ins that append what they saw to one event log, so a test reads the
 * order in which the updater called them and the state of the cron file at each point.
 * Nothing outside the temp root is touched, and no real cron, service or /etc file is involved.
 */
trait UpdateBootstrapFixtureTrait
{
    /**
     * @param string $scenario PHP statements run after the updater is loaded
     * @param array<string, string> $env FIXTURE_STEP2_RC, FIXTURE_DIST_RC, FIXTURE_CRON_STATE (masked|enabled), FIXTURE_NO_STEP2
     * @param bool $cronBefore whether a root cron file exists before the scenario
     * @return array{rc:int, events:array<int, string>, systemctl:array<int, string>, cron:?string, hold:bool, output:string}
     */
    protected function pmssRunUpdateBootstrapScenario(string $scenario, array $env = [], bool $cronBefore = true): array
    {
        $root = $this->pmssMakeTempDir('pmss-update-bootstrap-run-');
        $path = static function (string $relative) use ($root): string { return $root.'/'.$relative; };
        $map = ['/etc/cron.d/pmss' => 'etc/cron.d/pmss', '/etc/seedbox/config/root.cron' => 'etc/seedbox/config/root.cron',
            '/run/pmss-root-cron-disabled' => 'run/hold', '/run/systemd/system' => 'run/systemd/system',
            '/scripts/util/setupRootCron.php' => 'scripts/util/setupRootCron.php', '/scripts/util/setupPermissions.php' => 'scripts/util/setupPermissions.php',
            '/scripts/util/update-step2.php' => 'scripts/util/update-step2.php', '/scripts/util/motdGenerate.php' => 'scripts/util/motd.php',
            '/scripts/lib/update/distUpgrade.php' => 'scripts/distUpgrade.php', '/var/log/pmss-update.jsonl' => 'update.jsonl'];
        $source = (string) preg_replace('/^#![^\r\n]*\r?\n/', '', $this->pmssReadRepoFile('scripts/update.php'), 1);
        foreach ($map as $system => $relative) {
            $this->assertTrue(strpos($source, "'".$system."'") !== false, 'update.php no longer names '.$system.'; adjust the fixture map');
            $source = str_replace("'".$system."'", var_export($path($relative), true), $source);
        }
        $this->assertTrue(strpos($source, "\$paths = ['/', '/home'];") !== false, 'the disk preflight list changed; adjust the fixture');
        $this->pmssWriteFile($path('update.php'), str_replace("\$paths = ['/', '/home'];", '$paths = [];', $source));

        $event = '$e = getenv("FIXTURE_EVENTS"); ';
        $cron = '$cron = getenv("FIXTURE_CRON"); ';
        foreach ([
            'scripts/util/setupRootCron.php' => $event.$cron.'file_put_contents($e, "root-cron-setup\n", FILE_APPEND); copy(getenv("FIXTURE_TEMPLATE"), $cron); chmod($cron, 0644); @unlink(getenv("FIXTURE_HOLD"));',
            'scripts/util/setupPermissions.php' => $event.'file_put_contents($e, "permissions\n", FILE_APPEND);',
            'scripts/util/motd.php' => $event.'file_put_contents($e, "motd\n", FILE_APPEND);',
            'scripts/util/update-step2.php' => $event.$cron.'file_put_contents($e, "step2 cron=".(file_exists($cron) ? "present" : "absent")." hold=".(is_file(getenv("FIXTURE_HOLD")) ? "yes" : "no")."\n", FILE_APPEND); exit((int) getenv("FIXTURE_STEP2_RC"));',
            'scripts/distUpgrade.php' => 'function pmssRunDistUpgrade($target) { file_put_contents(getenv("FIXTURE_EVENTS"), "dist-upgrade\n", FILE_APPEND); return (int) getenv("FIXTURE_DIST_RC"); }',
        ] as $relative => $code) {
            $this->pmssWriteFile($path($relative), '<?php '.$code."\n");
        }
        if (isset($env['FIXTURE_NO_STEP2'])) {
            unlink($path('scripts/util/update-step2.php'));
        }
        $this->pmssWriteFile($path('etc/seedbox/config/root.cron'), "# cron template\n");
        $this->pmssEnsureDir($path('etc/cron.d'));
        if ($cronBefore) {
            $this->pmssWriteFile($path('etc/cron.d/pmss'), "# running cron\n");
        }
        $this->pmssEnsureDir($path('run/systemd/system'));
        $this->pmssWriteExecutableFile($path('bin/php'), "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY)." \"\$@\"\n");
        $this->pmssWriteExecutableFile($path('bin/systemctl'), "#!/bin/sh\necho \"\$*\" >> \"\$FIXTURE_SYSTEMCTL\"\n"
            ."[ \"\$1\" = is-enabled ] && echo \"\${FIXTURE_CRON_STATE:-enabled}\"\nexit 0\n");
        $this->pmssWriteFile($path('driver.php'), '<?php function logmsg(string $m): void { file_put_contents(getenv("FIXTURE_EVENTS"), "log: $m\n", FILE_APPEND); } '
            .'require '.var_export($path('update.php'), true).'; '.$scenario);

        $run = $this->pmssExecShellCommand(escapeshellarg(PHP_BINARY).' '.escapeshellarg($path('driver.php')), $env + [
            'PATH' => $path('bin').':'.getenv('PATH'), 'FIXTURE_EVENTS' => $path('events'), 'FIXTURE_SYSTEMCTL' => $path('systemctl'), 'FIXTURE_CRON' => $path('etc/cron.d/pmss'),
            'FIXTURE_TEMPLATE' => $path('etc/seedbox/config/root.cron'), 'FIXTURE_HOLD' => $path('run/hold'),
        ]);
        $events = array_values(array_filter(explode("\n", $this->pmssReadFileOrEmpty($path('events'))), static function (string $line): bool {
            return $line !== '' && strpos($line, 'log: ') !== 0;
        }));
        $calls = array_values(array_filter(explode("\n", $this->pmssReadFileOrEmpty($path('systemctl')))));
        return ['rc' => $run['rc'], 'events' => $events, 'systemctl' => $calls, 'output' => $run['output'], 'hold' => is_file($path('run/hold')),
            'cron' => is_file($path('etc/cron.d/pmss')) ? (string) file_get_contents($path('etc/cron.d/pmss')) : null];
    }
}
