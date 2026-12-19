<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/torrentClientsResolve.php';

final class TorrentClientsP6LaunchTest extends TestCase
{
    public function testNoSelectionContainsByteIdenticalLegacyCommands(): void
    {
        // Capture the start commands the Deluge watchdog builds for one account, then run them under a stub daemon and launcher.
        $source = $this->pmssReadRepoFile('scripts/cron/checkDelugeInstances.php');
        $source = str_replace('__DIR__', var_export($this->pmssRepoPath('scripts/cron'), true), substr($source, strpos($source, '<?php') + 5));
        $commands = $this->pmssRunInlinePhpJson('namespace DelugeWatchdogFixture;'
            .'function pmssCronLockAcquire(...$args) { return true; } function pmssBuildUserServiceShellCommand($user, $command) { return $command; }'
            .'function pmssUserWatchdogRunService($label, $flag, $processes, $message, $specs, $check, $library) {'
            .FunctionObservationTestCase::pmssObservationRowsSource('foreach ($specs as $spec) $rows[$spec["processName"]] = $spec["command"]("fixtur01");').'}'
            .'eval('.var_export('namespace DelugeWatchdogFixture;'.$source, true).');');
        $this->assertSame(['deluged', 'deluge-web'], array_keys($commands));
        foreach ([false, true] as $selected) {
            foreach ($commands as $daemon => $command) {
                $root = $this->pmssMakeTempDir('pmss-deluge-start-');
                $argv = 'printf \'%s\\n\' "$@" > '.escapeshellarg($root.'/ARGV');
                foreach (['deluged', 'deluge-web', 'php'] as $tool) {
                    $this->pmssWriteExecutableFile($root.'/bin/'.$tool, "#!/bin/sh\n".str_replace('ARGV', $tool.'.argv', $argv)."\n", 0777);
                }
                $this->pmssEnsureDir($root.'/home/bin/deluge/target');
                if ($selected) symlink($root.'/home/bin/deluge/target', $root.'/home/bin/deluge/default');
                $run = $this->pmssExecShellCommand('sh -c '.escapeshellarg($command), ['HOME' => $root.'/home', 'PATH' => $root.'/bin:'.getenv('PATH')], '2>&1');
                $this->assertSame(0, $run['rc'], $run['output']);
                if ($selected) {
                    $this->assertSame($root."/home/www/torrentClientsResolve.php\ndeluge\n--launch\n".$daemon."\n", (string) @file_get_contents($root.'/php.argv'), 'the selected build is started through the launcher');
                    $this->assertFalse(is_file($root.'/'.$daemon.'.argv'), 'the daemon is not started directly when a build is selected');
                } else {
                    $log = $daemon === 'deluged' ? '.delugeLog' : '.delugeWebLog';
                    $this->assertSame("-l\n/home/fixtur01/".$log."\n-L\ninfo\n", (string) file_get_contents($root.'/'.$daemon.'.argv'), 'the legacy command line without a selection');
                    $this->assertFalse(is_file($root.'/php.argv'));
                }
            }
        }
    }

    public function testSelectedVenvLaunchesBothScriptsWithExistingLogOptions(): void
    {
        [$root, $home, $store] = $this->pmssTorrentClientStoreFixture('pmss-p6-launch-',
            'deluge', '2.1.1', ['bin/deluged' => 'fixture', 'bin/deluge-web' => 'fixture'], 't@localhost');
        symlink($store.'/deluge/2.1.1', $home.'/bin/deluge/default');
        $projection = $this->pmssWriteFile($root.'/projection.json', json_encode(['versions' => [
            ['client' => 'deluge', 'version' => '2.1.1', 'kind' => 'venv'],
        ]]));
        $commands = [];
        $run = static function (string $command) use (&$commands): int { $commands[] = $command; return 0; };
        $this->assertTrue(\pmssTorrentClientDelugeLaunch($home, $projection, $store, $run));
        $this->assertSame([
            escapeshellarg($store.'/deluge/2.1.1/bin/deluged').' -l '.escapeshellarg($home.'/.delugeLog').' -L info',
            escapeshellarg($store.'/deluge/2.1.1/bin/deluge-web').' -l '.escapeshellarg($home.'/.delugeWebLog').' -L info',
        ], $commands);
        $commands = [];
        $this->assertTrue(\pmssTorrentClientDelugeLaunch($home, $projection, $store, $run, 'deluge-web'));
        $this->assertSame(1, count($commands));
    }

    public function testNoSelectionCannotInvokeResolverLaunch(): void
    {
        $home = $this->pmssMakeTempDir('pmss-p6-no-selection-').'/t@localhost';
        $this->pmssEnsureDir($home.'/bin/deluge');
        $calls = [];
        $run = self::pmssMakeCallbacks(['run' => 0], $calls)['run'];
        $this->assertFalse(\pmssTorrentClientDelugeLaunch($home, '/missing', '/missing', $run));
        $this->assertSame([], $calls);
    }
}
