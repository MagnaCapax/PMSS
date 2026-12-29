<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/userTransfer.php';

/** The start is recorded only after the newer-target check passed, and before anything writes into the home. */
class UserTransferResumeOrderTest extends LibraryFixtureTestCase
{
    public function testARefusedRunRecordsNoStartAndAPassingRunRecordsItBeforeAnyHomeWrite(): void
    {
        $run = function (bool $refuse): array {
            return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('TransferExecutionFixture', 'scripts/lib/userTransfer/execution.php', <<<'PHP'
class RuntimeException extends \RuntimeException {}
class UserConfigStore {}
$GLOBALS['steps'] = [];
function runStep($label, $command) { $GLOBALS['steps'][] = $label; return 0; }
function pmssBuildCommand($binary, array $args) { return $binary; }
function logMessage($message) {}
function pmssUserTransferParseIdentity($stdout) { return ['rsync' => '3.2.7', 'pikkumies' => 'abc']; }
function pmssUserTransferReceiverConfig($user, $home, $source) { return ['uid' => 1000, 'gid' => 1000]; }
function pmssUserTransferSenderFiltersXattrs($version) { return true; }
function pmssUserTransferWriteFile($path, $contents, $mode) {}
function pmssUserTransferBuildNamespaceProbe($cfg) { return ''; }
function pmssUserTransferNamespaceRsyncAvailable($local, $remote) { return true; }
function pmssUserTransferScratchPayloads($cfg, $paths) { return []; }
function pmssUserTransferAssertSourceNotOlder($cfg, $home, $paths) {
    $GLOBALS['steps'][] = 'newer-target check';
    if ($GLOBALS['refuse']) throw new RuntimeException('Target home has files newer than the source', 1);
}
function pmssUserTransferRecordStart($cfg, $store) { $GLOBALS['steps'][] = 'record start'; }
function pmssUserTransferSetAsidePikkumiesCheckout($cfg, $head) { $GLOBALS['steps'][] = 'pikkumies set-aside'; }
function pmssUserTransferRestoreUntouched($cfg, $home, $paths) { $GLOBALS['steps'][] = 'restore untouched'; }
function pmssUserTransferRunPasses($label, $expect, $script, $passes, $min, $max) { $GLOBALS['steps'][] = $label; return 0; }
function pmssUserTransferRunsHandOver($cfg) { return true; }
function pmssUserTransferBuildEternalSourceCommand($cfg, $until) { return ''; }
function pmssUserTransferTargetEternalHold($user, $until) { return 0; }
function pmssUserTransferDockerHandover($cfg, $home, $paths, $recovery) { return 0; }
function pmssUserTransferRsyncRcTransferred($rc) { return true; }
function pmssUserTransferBuildEternalSourceOffCommand($cfg) { return ''; }
function pmssUserTransferRecordCompletion($cfg, $store) { $GLOBALS['steps'][] = 'record completion'; }
PHP
            ).'$GLOBALS["refuse"] = '.($refuse ? 'true' : 'false').';'
                .'$cfg = ["localUser" => "fixtur01", "mainPasses" => 1, "finalPasses" => 1, "sleepMin" => 0, "sleepMax" => 0, "printPassword" => false];'
                .'$paths = array_fill_keys(["expect", "authProbe", "identityProbe", "namespaceProbe", "sourceHoldScript", "sourceReleaseScript", "mainScript", "finalScript"], "/fixture/x");'
                .'$source = false; $target = false; $error = null;'
                .'try { pmssUserTransferExecute($cfg, "/home/fixtur01", $paths, "pw", new UserConfigStore(), $source, $target); }'
                .' catch (\Throwable $e) { $error = $e->getMessage(); }'
                .'echo json_encode([$error, $GLOBALS["steps"]]);');
        };
        [$error, $steps] = $run(true);
        $this->assertSame('Target home has files newer than the source', $error);
        $this->assertFalse(in_array('record start', $steps, true), 'a refused first run must not make the next run a resume');
        $this->assertFalse(in_array('Pulling home data', $steps, true));
        [$error, $steps] = $run(false);
        $this->assertSame(null, $error);
        $order = array_values(array_intersect($steps, ['newer-target check', 'record start', 'pikkumies set-aside',
            'restore untouched', 'Pulling home data', 'Pulling volatile data', 'record completion']));
        $this->assertSame(['newer-target check', 'record start', 'pikkumies set-aside', 'restore untouched',
            'Pulling home data', 'Pulling volatile data', 'record completion'], $order);
    }
}

/** Root-store stand-in: resume decisions must never touch the real operator store. */
class UserTransferResumeStoreStub extends \UserConfigStore
{
    public $payload;
    public $writes = 0;
    public $failWrite = false;

    public function __construct(?array $payload = []) { $this->payload = $payload; }
    public function get(string $username): ?array { return $this->payload; }
    public function set(string $username, array $payload): bool
    {
        ++$this->writes;
        if ($this->failWrite) return false;
        $this->payload = $payload;
        return true;
    }
}

/**
 * Rerunning the same command finishes an unfinished move: the main pass keeps newer target files, files the
 * move never touched take the source version, the final pass hands over the source's volatile state, and
 * completed, recovered and other-source runs keep their earlier rules (ADR 0411); --update pulls a completed source
 * again in place and keeps every newer target file (ADR 0412). Covers scripts/lib/userTransfer/resumeRecord.php and
 * resumeRestore.php with the pass builders of rsyncScripts.php.
 */
class UserTransferResumeTest extends TestCase
{
    private const KEY = 'source.example/fixtur02';

    private function config(array $overrides = []): array
    {
        return $overrides + ['localUser' => 'fixtur01', 'remoteUser' => 'fixtur02', 'hostname' => 'source.example',
            'dryRun' => false, 'senderFiltersXattrs' => false];
    }

    private function requireRsync(): void
    {
        if ($this->pmssExecShellCommand('command -v rsync')['rc'] !== 0) throw new SkipTest('requires rsync');
    }

    /** Write $content with an explicit mtime; touch() also moves ctime to now. */
    private function put(string $path, string $content, int $mtime): void
    {
        $this->pmssWriteFile($path, $content);
        touch($path, $mtime);
    }

    /** Run one pass locally with exactly the options and excludes production builds for it. */
    private function runPass(array $cfg, string $source, string $target, string $kind, ?string $list = null): void
    {
        $pass = $kind === 'restore' ? \pmssUserTransferRsyncRestorePass($cfg) : \pmssUserTransferRsyncPass($cfg, $kind === 'final');
        $argv = array_merge(\pmssUserTransferRsyncBaseOptions($cfg), $pass['options']);
        foreach ($pass['excludes'] as $exclude) $argv[] = '--exclude='.$exclude;
        foreach ($pass['sources'] as $path) $argv[] = $source.($kind === 'final' ? '/./' : '/').$path;
        $argv[] = $target.'/';
        $command = \pmssBuildCommand('rsync', $argv).($list === null ? '' : ' < '.escapeshellarg($list));
        $result = $this->pmssExecShellCommand($command);
        $this->assertSame(0, $result['rc'], $kind.' pass: '.$result['output']);
    }

    /** Run the production restore scan for real and filter it the way the transfer does. */
    private function restoreList(array $cfg, string $home, string $started): array
    {
        $scratch = $this->pmssMakeTempDir('pmss-transfer-resume-scan-');
        $scan = $scratch.'/scan';
        $list = $scratch.'/list';
        $result = $this->pmssExecShellCommand(\pmssBuildCommand('bash', ['-c', \pmssUserTransferBuildRestoreScan($home, $started)])
            .' > '.escapeshellarg($scan), [], '');
        $this->assertSame(0, $result['rc'], 'restore scan');
        file_put_contents($list, '');
        $nonempty = \pmssUserTransferFilterRestoreList($cfg, $scan, $list);
        $paths = array_values(array_filter(explode("\0", (string) file_get_contents($list)), 'strlen'));
        $this->assertSame($paths !== [], $nonempty);
        sort($paths);
        return ['file' => $list, 'paths' => $paths];
    }

    public function testFirstRunRecordsTheStartAndReplacesADifferingTargetFile(): void
    {
        $this->requireRsync();
        $store = new UserTransferResumeStoreStub([]);
        $cfg = $this->config();
        \pmssUserTransferConfigureResume($cfg, $store);
        $this->assertFalse(isset($cfg['resumeStarted']), 'no record means a first run');
        \pmssUserTransferRecordStart($cfg, $store);
        $this->assertSame(1, $store->writes);
        $this->assertTrue((bool) preg_match('/^[0-9]+\.[0-9]{1,9}$/D', $store->payload['userTransferStarted'][self::KEY]));
        $first = $store->payload['userTransferStarted'][self::KEY];
        \pmssUserTransferRecordStart($cfg, $store);
        $this->assertSame($first, $store->payload['userTransferStarted'][self::KEY], 'a later run keeps the first start');

        $source = $this->pmssMakeTempDir('pmss-transfer-resume-src-');
        $target = $this->pmssMakeTempDir('pmss-transfer-resume-dst-');
        $this->put($source.'/data/a', 'source bytes', 1700000000);
        $this->put($target.'/data/a', 'newer target bytes', 1800000000);
        $this->put($source.'/data/b', 'only on source', 1700000000);
        $this->runPass($cfg, $source, $target, 'main');
        $this->assertSame('source bytes', file_get_contents($target.'/data/a'), 'a first run copies the source over a newer target');
        $this->assertSame('only on source', file_get_contents($target.'/data/b'));
    }

    public function testResumeKeepsNewerTargetFilesCopiesTheRestAndHandsOverVolatileState(): void
    {
        $this->requireRsync();
        $store = new UserTransferResumeStoreStub(['userTransferStarted' => [self::KEY => '1750000000.5']]);
        $cfg = $this->config();
        \pmssUserTransferConfigureResume($cfg, $store);
        $this->assertSame('1750000000.5', $cfg['resumeStarted'] ?? null);
        \pmssUserTransferAssertSourceNotOlder($cfg, '/unused', [], static function (): int {
            throw new \RuntimeException('a resume must not run the newer-target scan');
        });

        $source = $this->pmssMakeTempDir('pmss-transfer-resume-src-');
        $target = $this->pmssMakeTempDir('pmss-transfer-resume-dst-');
        $this->put($source.'/data/edited-on-target', 'source copy', 1700000000);
        $this->put($target.'/data/edited-on-target', 'customer edit on target', 1800000000);
        $this->put($source.'/data/grew-on-source', 'source kept writing', 1800000500);
        $this->put($target.'/data/grew-on-source', 'first run copy', 1700000100);
        $this->put($source.'/data/not-yet-copied', 'source only', 1700000000);
        $this->put($target.'/data/target-only', 'made on target', 1800000000);
        $this->put($source.'/session/state', 'source session', 1700000000);
        $this->put($target.'/session/state', 'restarted target session', 1800000000);
        $this->runPass($cfg, $source, $target, 'main');
        $this->runPass($cfg, $source, $target, 'final');
        $this->assertSame('customer edit on target', file_get_contents($target.'/data/edited-on-target'));
        $this->assertSame('source kept writing', file_get_contents($target.'/data/grew-on-source'));
        $this->assertSame('source only', file_get_contents($target.'/data/not-yet-copied'));
        $this->assertSame('made on target', file_get_contents($target.'/data/target-only'));
        $this->assertSame('source session', file_get_contents($target.'/session/state'), 'the final pass still hands over source state');
    }

    public function testResumeRestoresProvisioningDefaultsTheFirstRunNeverReplaced(): void
    {
        $this->requireRsync();
        $source = $this->pmssMakeTempDir('pmss-transfer-resume-src-');
        $target = $this->pmssMakeTempDir('pmss-transfer-resume-dst-');
        // Provisioning copies: written before the move started, mtime newer than the customer's own versions.
        $this->put($target.'/.rtorrent.rc.custom', 'provisioning default', 1800000000);
        $this->put($source.'/.rtorrent.rc.custom', 'customer settings', 1700000000);
        $this->put($target.'/.bashrc', 'target-owned managed copy', 1800000000);
        $this->put($source.'/.bashrc', 'old managed copy', 1700000000);
        $this->put($target.'/session/old', 'target session', 1800000000);
        $this->put($source.'/session/old', 'source session', 1700000000);
        $this->put($target.'/data/x.pmss-tmp-1/part', 'target temp', 1800000000);
        $this->put($source.'/data/x.pmss-tmp-1/part', 'source temp', 1700000000);
        usleep(60000);
        $started = \pmssUserTransferStartTime();
        usleep(60000);
        // Changed on the target after the start: protected even though it is a skeleton-like path.
        $this->put($target.'/.irssi/config', 'edited after the start', 1800000000);
        $this->put($source.'/.irssi/config', 'source irc config', 1700000000);

        $store = new UserTransferResumeStoreStub(['userTransferStarted' => [self::KEY => $started]]);
        $cfg = $this->config();
        \pmssUserTransferConfigureResume($cfg, $store);
        $list = $this->restoreList($cfg, $target, $started);
        $this->assertSame(['.rtorrent.rc.custom'], $list['paths'], 'only untouched, carried, non-managed files are restored');
        $this->runPass($cfg, $source, $target, 'restore', $list['file']);
        $this->runPass($cfg, $source, $target, 'main');
        $this->assertSame('customer settings', file_get_contents($target.'/.rtorrent.rc.custom'));
        $this->assertSame('edited after the start', file_get_contents($target.'/.irssi/config'));
        $this->assertSame('target-owned managed copy', file_get_contents($target.'/.bashrc'));
        $this->assertSame('target session', file_get_contents($target.'/session/old'));
        $this->assertSame('target temp', file_get_contents($target.'/data/x.pmss-tmp-1/part'));
    }

    public function testRestoreFilterDropsEveryExcludedAncestorAndRefusesMalformedRecords(): void
    {
        $cfg = $this->config(['resumeStarted' => '1750000000.5']);
        $main = \pmssUserTransferRsyncPass($cfg);
        $final = \pmssUserTransferRsyncPass($cfg, true);
        foreach (['.cache/x', 'www/index.php', '.local/bin/tool', '.mcxPikkumies/pikkumies/local/config.php', '.hermes/state',
            'bin/support', '.bashrc', 'deep/a.pmss-tmp-2', 'deep/a.pmss-tmp-2/inner', '.config/qBittorrent/qBittorrent.conf'] as $path) {
            $this->assertFalse(\pmssUserTransferRestorePathAllowed($path, $main, $final), $path);
        }
        foreach (['.profile', '.mcxPikkumies/pikkumies/bin/x', 'data/www/file', 'nested/.cache', 'file with space'] as $path) {
            $this->assertTrue(\pmssUserTransferRestorePathAllowed($path, $main, $final), $path);
        }
        foreach (['../escape', 'a/../b', 'a//b', ''] as $path) {
            $this->assertThrowsRuntime(static function () use ($path, $main, $final): void {
                \pmssUserTransferRestorePathAllowed($path, $main, $final);
            }, 'Invalid restore scan output');
        }
        $scratch = $this->pmssMakeTempDir('pmss-transfer-resume-filter-');
        file_put_contents($scratch.'/scan', ".profile\0unterminated");
        file_put_contents($scratch.'/list', '');
        $this->assertThrowsRuntime(static function () use ($cfg, $scratch): void {
            \pmssUserTransferFilterRestoreList($cfg, $scratch.'/scan', $scratch.'/list');
        }, 'Incomplete restore scan output');
    }

    public function testRestorePassRunsOnlyOnResumeAndRefusesFailedScansOrCopies(): void
    {
        $scratch = $this->pmssMakeTempDir('pmss-transfer-resume-run-');
        $paths = \pmssUserTransferScratchPaths($scratch);
        $cfg = $this->config(['namespaceRsync' => true,
            'receiver' => ['uid' => 1001, 'gid' => 1001, 'home' => $scratch, 'sourceUid' => 1002, 'sourceGid' => 1002]]);
        $calls = [];
        $never = static function () use (&$calls): int { $calls[] = 'unexpected'; return 0; };
        \pmssUserTransferRestoreUntouched($cfg, $scratch, $paths, $never);
        \pmssUserTransferRestoreUntouched(['resumeStarted' => '1750000000.5', 'dryRun' => true] + $cfg, $scratch, $paths, $never);
        $this->assertSame([], $calls, 'first runs and dry runs scan nothing');

        $resume = ['resumeStarted' => '1750000000.5'] + $cfg;
        $this->assertThrowsRuntime(function () use ($resume, $scratch, $paths): void {
            \pmssUserTransferRestoreUntouched($resume, $scratch, $paths, static function (): int { return 1; });
        }, 'Cannot scan untouched target files');

        $calls = [];
        \pmssUserTransferRestoreUntouched($resume, $scratch, $paths, static function ($label) use (&$calls): int {
            $calls[] = $label;
            return 0;
        });
        $this->assertSame(['Scanning untouched target files'], $calls, 'an empty list copies nothing');

        foreach ([[24, null], [0, null], [23, 'Cannot restore untouched target files']] as [$rc, $error]) {
            $calls = [];
            $run = static function () use ($resume, $scratch, $paths, &$calls, $rc): void {
                \pmssUserTransferRestoreUntouched($resume, $scratch, $paths, static function ($label) use (&$calls, $paths, $rc): int {
                    $calls[] = $label;
                    if (count($calls) === 1) { file_put_contents($paths['restoreScan'], ".profile\0"); return 0; }
                    return $rc;
                });
            };
            if ($error === null) $run();
            else $this->assertThrowsRuntime($run, $error);
            $this->assertSame(2, count($calls));
            $this->assertSame(".profile\0", file_get_contents($paths['restoreList']));
        }
    }

    public function testCompletedSourceStillRefusesAndCompletionDropsOnlyItsStartRecord(): void
    {
        $other = 'other.example/fixtur09';
        $done = new UserTransferResumeStoreStub(['userTransferStarted' => [self::KEY => '1750000000.5'],
            'userTransferCompleted' => [self::KEY => '2026-12-01T00:00:00+00:00']]);
        $cfg = $this->config();
        $this->assertThrowsRuntime(static function () use ($cfg, $done): void {
            \pmssUserTransferAssertNotRepeated($cfg, $done);
        }, 'already completed');
        \pmssUserTransferConfigureResume($cfg, $done);
        $this->assertFalse(isset($cfg['resumeStarted']), 'a completed source is never a resume');

        $store = new UserTransferResumeStoreStub(['userTransferStarted' => [self::KEY => '1750000000.5', $other => '1750000001.5']]);
        \pmssUserTransferRecordCompletion($this->config(), $store);
        $this->assertTrue(isset($store->payload['userTransferCompleted'][self::KEY]));
        $this->assertSame([$other => '1750000001.5'], $store->payload['userTransferStarted']);
        $cfg = $this->config();
        \pmssUserTransferConfigureResume($cfg, $store);
        $this->assertFalse(isset($cfg['resumeStarted']));
    }

    public function testAnotherSourcesRecordLeavesTheNewerTargetGuardInPlace(): void
    {
        $store = new UserTransferResumeStoreStub(['userTransferStarted' => ['other.example/fixtur09' => '1750000000.5']]);
        $scratch = $this->pmssMakeTempDir('pmss-transfer-resume-other-');
        $cfg = $this->config(['namespaceRsync' => true, 'receiver' => ['uid' => 1001, 'gid' => 1001, 'home' => $scratch]]);
        \pmssUserTransferConfigureResume($cfg, $store);
        $this->assertFalse(isset($cfg['resumeStarted']));
        $this->assertSame([], \pmssUserTransferRsyncPass($cfg)['options'], 'no --update for a first run');
        $previous = $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] ?? null;
        $times = ['10', '20'];
        try {
            $this->assertThrowsRuntime(function () use ($cfg, $scratch, &$times): void {
                \pmssUserTransferAssertSourceNotOlder($cfg, $scratch, \pmssUserTransferScratchPaths($scratch),
                    static function () use (&$times): int {
                        $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = ['stdout' => 'PMSS_TRANSFER_NEWEST='.array_shift($times)];
                        return 0;
                    });
            }, 'Target home has files newer than the source');
        } finally {
            if ($previous === null) unset($GLOBALS['PMSS_LAST_COMMAND_OUTPUT']);
            else $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = $previous;
        }
        \pmssUserTransferRecordStart($cfg, $store);
        $this->assertSame(['other.example/fixtur09', self::KEY], array_keys($store->payload['userTransferStarted']));
    }

    public function testRecoveryAndForceCopyAsBeforeAndOnlyRecoveryDropsTheRecord(): void
    {
        $record = ['userTransferStarted' => [self::KEY => '1750000000.5', 'other.example/fixtur09' => '1750000001.5']];
        foreach ([['into' => 'old-copy'], ['force' => true], ['into' => 'old-copy', 'bwlimit' => 5000]] as $overrides) {
            $store = new UserTransferResumeStoreStub($record);
            $cfg = $this->config($overrides);
            \pmssUserTransferConfigureResume($cfg, $store);
            $this->assertFalse(isset($cfg['resumeStarted']), 'neither recovery nor --force resumes');
            $plain = $this->config($overrides);
            $this->assertSame(\pmssUserTransferRsyncPass($plain), \pmssUserTransferRsyncPass($cfg));
            $this->assertSame(\pmssUserTransferRsyncPass($plain, true), \pmssUserTransferRsyncPass($cfg, true));
            \pmssUserTransferRecordStart($cfg, $store);
            if (isset($overrides['into'])) {
                $this->assertSame(['other.example/fixtur09' => '1750000001.5'], $store->payload['userTransferStarted']);
            } else {
                $this->assertSame($record['userTransferStarted'], $store->payload['userTransferStarted'], '--force keeps the first start');
            }
        }
        $store = new UserTransferResumeStoreStub([]);
        $cfg = $this->config(['force' => true]);
        \pmssUserTransferRecordStart($cfg, $store);
        $this->assertTrue(isset($store->payload['userTransferStarted'][self::KEY]), 'a forced first run records its start');
    }

    /** --update on a completed source: the main and the final pass keep newer target files and delete nothing (ADR 0412). */
    public function testUpdateKeepsNewerTargetFilesInEveryPassAndDeletesNothing(): void
    {
        $this->requireRsync();
        $store = new UserTransferResumeStoreStub(['userTransferCompleted' => [self::KEY => '2026-12-01T00:00:00+00:00']]);
        $cfg = $this->config(['update' => true]);
        \pmssUserTransferAssertNotRepeated($cfg, $store);
        \pmssUserTransferConfigureResume($cfg, $store);
        $this->assertFalse(isset($cfg['resumeStarted']), 'a completed source is never a resume');
        $this->assertTrue($cfg['update'] ?? false, 'the flag stays for a run that is not a resume');

        $source = $this->pmssMakeTempDir('pmss-transfer-update-src-');
        $target = $this->pmssMakeTempDir('pmss-transfer-update-dst-');
        $this->put($source.'/data/came-up-short', 'never arrived', 1700000000);
        $this->put($source.'/data/edited-on-target', 'old source copy', 1700000000);
        $this->put($target.'/data/edited-on-target', 'customer edit on target', 1800000000);
        $this->put($source.'/data/grew-on-source', 'source kept writing', 1800000500);
        $this->put($target.'/data/grew-on-source', 'first run copy', 1700000100);
        $this->put($target.'/data/target-only', 'made on target', 1800000000);
        $this->put($source.'/session/state', 'old source session', 1700000000);
        $this->put($target.'/session/state', 'live target session', 1800000000);
        $this->put($source.'/session/missing.torrent', 'source torrent', 1700000000);
        $this->put($source.'/www/public/index.html', 'old source page', 1700000000);
        $this->put($target.'/www/public/index.html', 'live target page', 1800000000);
        $this->runPass($cfg, $source, $target, 'main');
        $this->runPass($cfg, $source, $target, 'final');

        $this->assertSame('never arrived', file_get_contents($target.'/data/came-up-short'), 'what is missing is pulled into the home');
        $this->assertSame('customer edit on target', file_get_contents($target.'/data/edited-on-target'));
        $this->assertSame('source kept writing', file_get_contents($target.'/data/grew-on-source'));
        $this->assertSame('made on target', file_get_contents($target.'/data/target-only'), 'nothing is deleted');
        $this->assertSame('live target session', file_get_contents($target.'/session/state'), 'the final pass keeps live state');
        $this->assertSame('source torrent', file_get_contents($target.'/session/missing.torrent'));
        $this->assertSame('live target page', file_get_contents($target.'/www/public/index.html'));
        $this->assertSame(['--update'], \pmssUserTransferRsyncPass($cfg)['options']);
        $this->assertSame(['-R', '--ignore-missing-args', '--update'], \pmssUserTransferRsyncPass($cfg, true)['options']);
        // The builders production writes into the scratch scripts carry the same option on both passes.
        $built = $this->config(['update' => true, 'namespaceRsync' => true,
            'receiver' => ['uid' => 1001, 'gid' => 1001, 'home' => $target, 'sourceUid' => 1002, 'sourceGid' => 1002]]);
        foreach ([\pmssUserTransferBuildRsyncMain($built), \pmssUserTransferBuildRsyncFinal($built)] as $script) {
            $this->assertStringContainsAndOmitsStrings(['--update', '/home/fixtur01/'],
                ['--delete', '--ignore-existing', '--compare-dest', 'O_NOFOLLOW'], $script);
        }
    }

    public function testUpdateWritesNoStartRecordAndIsRefusedOnAnUnfinishedMove(): void
    {
        foreach ([['userTransferCompleted' => [self::KEY => 'done']], []] as $payload) {
            $store = new UserTransferResumeStoreStub($payload);
            $cfg = $this->config(['update' => true]);
            \pmssUserTransferConfigureResume($cfg, $store);
            \pmssUserTransferRecordStart($cfg, $store);
            $this->assertSame(0, $store->writes, '--update records no start');
            $plain = $this->config();
            \pmssUserTransferConfigureResume($plain, $store);
            $this->assertFalse(isset($plain['resumeStarted']), 'so no later restore pass treats live files as provisioning copies');
        }

        // An unfinished move's source is still the live account: --update is refused, never silently dropped.
        $started = new UserTransferResumeStoreStub(['userTransferStarted' => [self::KEY => '1750000000.5']]);
        $this->assertThrowsRuntime(function () use ($started): void {
            $cfg = $this->config(['update' => true]);
            \pmssUserTransferConfigureResume($cfg, $started);
        }, 'rerun the same command without --update to resume it in place');
        $this->assertSame(0, $started->writes);
        $resume = $this->config();
        \pmssUserTransferConfigureResume($resume, $started);
        $this->assertSame('1750000000.5', $resume['resumeStarted'] ?? null, 'the same command without it resumes');
        // Another source's unfinished move does not refuse this source's --update pull.
        $other = new UserTransferResumeStoreStub(['userTransferStarted' => ['other.example/fixtur09' => '1750000000.5']]);
        $cfg = $this->config(['update' => true]);
        \pmssUserTransferConfigureResume($cfg, $other);
        $this->assertFalse(isset($cfg['resumeStarted']));
        $this->assertTrue($cfg['update']);
    }

    public function testUpdateHandsNothingOverAndLeavesThePikkumiesCheckoutInPlace(): void
    {
        $cfg = $this->config(['update' => true, 'receiver' => ['uid' => 1001, 'gid' => 1001]]);
        $this->assertTrue(\pmssUserTransferRunsHandOver($this->config()));
        $this->assertFalse(\pmssUserTransferRunsHandOver($cfg), 'no Eternals holds and no Docker stop or start on a live account');
        $calls = [];
        $record = static function () use (&$calls): int { $calls[] = 'runner'; return 0; };
        \pmssUserTransferSetAsidePikkumiesCheckout($cfg, 'abc123', ['runner' => $record,
            'running' => static function () use (&$calls): bool { $calls[] = 'running'; return false; },
            'sleep' => static function () use (&$calls): void { $calls[] = 'sleep'; }]);
        $this->assertSame([], $calls, 'the live checkout is neither read nor renamed');
    }

    public function testStartRecordFailuresAndMalformedRecordsRefuse(): void
    {
        $store = new UserTransferResumeStoreStub([]);
        $store->failWrite = true;
        $cfg = $this->config();
        $this->assertThrowsRuntime(static function () use ($cfg, $store): void {
            \pmssUserTransferRecordStart($cfg, $store);
        }, 'Cannot save transfer start history');
        $dry = new UserTransferResumeStoreStub([]);
        \pmssUserTransferRecordStart($this->config(['dryRun' => true]), $dry);
        $this->assertSame(0, $dry->writes, 'dry runs write nothing');
        foreach (['not a map', [self::KEY => 1750000000], [self::KEY => 'yesterday'], [self::KEY => '1750000000'],
            [self::KEY => '1750000000.1234567890'], [7 => '1750000000.5']] as $started) {
            $bad = new UserTransferResumeStoreStub(['userTransferStarted' => $started]);
            $this->assertThrowsRuntime(function () use ($bad): void {
                $cfg = $this->config();
                \pmssUserTransferConfigureResume($cfg, $bad);
            }, 'Cannot read transfer start history');
        }
        $this->assertThrowsRuntime(function (): void {
            $cfg = $this->config();
            \pmssUserTransferConfigureResume($cfg, new UserTransferResumeStoreStub(null));
        }, 'Cannot read transfer completion history');
    }
}
