<?php
namespace PMSS\Tests;

/**
 * Runs the updater's bootstrapMain() in a child process. Its argument parsing, version check and order of steps are the
 * updater's own; each step that fetches, stages or changes the host is a stand-in that appends its name to one event log.
 * The version file, the update log and the FTP helper path point into a private temp root.
 */
trait UpdateBootstrapMainTrait
{
    /**
     * @param array<int, string> $arguments command line after the script name, such as ['git/main', '--dry-run']
     * @param array<string, string> $options installed (the version on the host), fetched (the version of the snapshot),
     *     selfUpdate ('1': the updater restarts itself after staging), ftp ('1': the FTP helper exists)
     * @return array{rc:int, events:array<int, string>, output:string}
     */
    protected function pmssRunBootstrapMain(array $arguments, array $options = []): array
    {
        $root = $this->pmssMakeTempDir('pmss-bootstrap-main-');
        $source = (string) preg_replace('/^#![^\r\n]*\r?\n/', '', $this->pmssReadRepoFile('scripts/update.php'), 1);
        $paths = ["const VERSION_DIR           = '/etc/seedbox/config';" => ['const VERSION_DIR = '.var_export($root.'/config', true).';', 1],
            "const JSON_LOG              = '/var/log/pmss-update.jsonl';" => ['const JSON_LOG = '.var_export($root.'/update.jsonl', true).';', 1],
            "'/scripts/util/ftpConfig.php'" => [var_export($root.'/ftpConfig.php', true), 2],
            "'/etc/cron.d/updateQuotas'" => [var_export($root.'/updateQuotas', true), 1]];
        foreach ($paths as $system => [$private, $count]) {
            $this->assertSame($count, substr_count($source, $system), 'update.php no longer names '.$system.'; adjust the fixture');
            $source = str_replace($system, $private, $source);
        }
        // Steps that reach the network or the host: name => [parameters, event written, statement after it].
        $steps = ['ensureRoot' => ['', '"root"', ''], 'pmssAcquireUpdateLock' => ['', '"lock"', ''],
            'pmssEnsureCronServiceActiveBootstrap' => ['$why', '"cron-service"', ''], 'normalizeAptSources' => ['', '"apt-sources"', ''],
            'fetchSnapshot' => ['$spec, $dir', '"fetch"', 'return (string) getenv("FIXTURE_FETCHED");'], 'collectCommitHash' => ['$dir', '"commit"', 'return "abc";'],
            'pmssFetchedVersionLine' => ['$spec, $v, $dir', '"version-line"', 'return $v;'], 'stageSnapshot' => ['$dir, $dry', '"stage".($dry ? " dry-run" : "")', ''],
            'recordVersion' => ['$spec, $details, $dry', '"record"', ''], 'maybeSelfUpdate' => ['$argv, $dry, $skip, $hash', '"self-update"', 'return getenv("FIXTURE_SELF_UPDATE") === "1";'],
            'restorePermissionsBestEffort' => ['$why', '"permissions: ".$why', ''], 'maybeRunDistUpgrade' => ['$target, $defer = false', '"dist-upgrade"', ''],
            'runUpdateStep2' => ['$dry', '"step2".($dry ? " dry-run" : "")', ''], 'restoreRootCronBestEffort' => ['$why', '"root-cron: ".$why', ''],
            'pmssRunBootstrapCommand' => ['$command, $fatal = null', '"run: ".$command', 'return 0;']];
        $driver = '<?php function logmsg(string $m): void {} function ev(string $e): void { file_put_contents(getenv("FIXTURE_EVENTS"), $e."\n", FILE_APPEND); }'
            .' function currentUpdaterHash(): string { return "hash"; } function createWorkdir(): string { return getenv("FIXTURE_WORK"); } function cleanup($path) {}';
        foreach ($steps as $name => [$parameters, $event, $after]) {
            $this->assertSame(1, substr_count($source, 'function '.$name.'('), 'update.php no longer defines '.$name.' once');
            $source = str_replace('function '.$name.'(', 'function '.$name.'Original(', $source);
            $driver .= ' function '.$name.'('.$parameters.') { ev('.$event.'); '.$after.' }';
        }
        foreach (['currentUpdaterHash', 'createWorkdir', 'cleanup'] as $name) {
            $this->assertSame(1, substr_count($source, 'function '.$name.'('), 'update.php no longer defines '.$name.' once');
            $source = str_replace('function '.$name.'(', 'function '.$name.'Original(', $source);
        }
        $this->pmssWriteFile($root.'/update.php', $source);
        $this->pmssEnsureDir($root.'/config');
        $this->pmssEnsureDir($root.'/work');
        if (isset($options['installed'])) {
            $this->pmssWriteFile($root.'/config/version', $options['installed']."\n");
        }
        if (($options['ftp'] ?? '') === '1') {
            $this->pmssWriteFile($root.'/ftpConfig.php', "<?php\n");
        }
        $this->pmssWriteFile($root.'/driver.php', $driver.' require '.var_export($root.'/update.php', true)
            .'; bootstrapMain(array_merge(["update.php"], json_decode(getenv("FIXTURE_ARGS"), true)));');
        $run = $this->pmssExecShellCommand(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/driver.php'), [
            'FIXTURE_EVENTS' => $root.'/events', 'FIXTURE_WORK' => $root.'/work', 'FIXTURE_ARGS' => json_encode($arguments),
            'FIXTURE_FETCHED' => $options['fetched'] ?? '', 'FIXTURE_SELF_UPDATE' => $options['selfUpdate'] ?? '0']);
        return ['rc' => $run['rc'], 'output' => $run['output'],
            'events' => array_values(array_filter(explode("\n", $this->pmssReadFileOrEmpty($root.'/events')), static function (string $line): bool { return $line !== ''; }))];
    }
}
