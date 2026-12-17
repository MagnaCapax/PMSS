<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class checkRtorrentRestartGraceContractTest extends TestCase
{
    public function testSingleInstanceLockHandleIsRetained(): void
    {
        // A bare lock call would discard the handle, PHP closes the stream at statement end and the flock is gone
        // while the run is still going (regression fixed 2026-06-10; this in-script lock is the only guard).
        $result = $this->observeCheckRtorrent(['owner' => 'root']);
        $this->assertSame(['held'], array_column(array_filter($result['events'], static function (array $event): bool { return $event[0] === 'lock'; }), 1));
    }

    public function testTamperDetectionRunsBeforeProcessStateBranches(): void
    {
        // The process is missing, so the loop iteration continues out of the missing-process branch; the report
        // of a config the account now owns must still be published (it silently never ran once, 2026-06-10).
        $tampered = $this->observeCheckRtorrent(['owner' => 'fixtur01']);
        $this->assertSame([['report', ['fixtur01 -> fixtur01'], '/root/changedConfigs']], array_values(array_filter($tampered['events'], static function (array $event): bool { return $event[0] === 'report'; })));
        $this->assertTrue(in_array(['missing', 'fixtur01'], $tampered['events'], true), 'the missing-process branch ran for the same account');
        $clean = $this->observeCheckRtorrent(['owner' => 'root']);
        $this->assertSame([['report', [], '/root/changedConfigs']], array_values(array_filter($clean['events'], static function (array $event): bool { return $event[0] === 'report'; })));
    }

    /** Run the real restart script with the executor lock held and the run stamp set to $stamp (null: no file). */
    private function runRestartWithStamp(?string $stamp): array
    {
        $home = $this->pmssMakeTempDir('pmss-restart-stamp-');
        $this->pmssWriteFile($home.'/.scriptsInc.php', '<?php');
        $this->pmssWriteFile($home.'/www/.rtorrentRestart', '');
        if ($stamp !== null) {
            $this->pmssWriteFile($home.'/.rtorrentExecuteRun', $stamp);
        }
        $source = $this->pmssReadRepoFile('etc/skel/.rtorrentRestart.php');
        $source = preg_replace('/\A#![^\n]*\n<\?php\n/', '', $source);
        // Shims keep the run inert: no sleeping, no screen session. Holding the lock keeps the idle short-circuit
        // false, so the age arithmetic on the run stamp is the only thing that can decide the launch.
        $script = $this->pmssWriteFile($home.'/.rtorrentRestart.php', <<<'PHP'
<?php
namespace PMSS\RestartFixture;
$launches = 0;
$error = null;
function writeLog($message) { }
function sleep($seconds) { return 0; }
function system($command) { $GLOBALS['launches']++; return ''; }
$heldLock = fopen('.rtorrentExecute.lock', 'c');
flock($heldLock, LOCK_EX | LOCK_NB);
register_shutdown_function(static function () {
    echo json_encode(['launches' => $GLOBALS['launches'], 'error' => $GLOBALS['error']]);
});
try {
PHP
            ."\n".$source
            ."\n} catch (\\Throwable \$e) {\n\$GLOBALS['error'] = get_class(\$e).': '.\$e->getMessage();\n}\n");
        return $this->pmssRunInlinePhpJson('chdir('.var_export($home, true).'); require '.var_export($script, true).';');
    }

    public function testRunStampThatIsEmptyOrNotNumericIsTreatedAsNeverRun(): void
    {
        // On PHP 8 "" == 0 is false and int - string throws, so an empty stamp (the executor rewrites it with
        // file_put_contents) killed the script before it started the executor. Each case must launch exactly once.
        foreach (['', ' ', "\n", 'abc', '12abc'] as $stamp) {
            $this->assertSame(['launches' => 1, 'error' => null], $this->runRestartWithStamp($stamp), var_export($stamp, true));
        }
        $this->assertSame(['launches' => 1, 'error' => null], $this->runRestartWithStamp(null), 'missing stamp');
        // Version-independent guard: the stamp is cast to int, on any PHP (the behaviour above only differs on PHP 8).
        $this->pmssAssertRepoFileContainsString('etc/skel/.rtorrentRestart.php',
            "(int) trim((string) file_get_contents('.rtorrentExecuteRun'))");
    }

    public function testNumericRunStampStillGovernsTheSixtySecondRule(): void
    {
        $this->assertSame(['launches' => 0, 'error' => null], $this->runRestartWithStamp((string) (time() + 3600)), 'fresh');
        $this->assertSame(['launches' => 0, 'error' => null], $this->runRestartWithStamp((time() + 3600)."\n"), 'fresh with newline');
        $this->assertSame(['launches' => 1, 'error' => null], $this->runRestartWithStamp((string) (time() - 3600)), 'stale');
        $this->assertSame(['launches' => 1, 'error' => null], $this->runRestartWithStamp((time() - 3600)."\n"), 'stale with newline');
    }

    /** Run scripts/cron/checkRtorrent.php for one account with its helpers recorded; the lock is a real flock held by the stand-in. */
    private function observeCheckRtorrent(array $case): array
    {
        $source = $this->pmssReadRepoFile('scripts/cron/checkRtorrent.php');
        $source = substr($source, strpos($source, '<?php') + 5);
        $source = preg_replace('/^\h*require_once [^\n]+;\n/m', '', $source);
        $case['lock'] = $this->pmssMakeTempDir('pmss-check-lock-').'/lock';
        $script = 'namespace CheckRtorrentFixture;$GLOBALS["case"] = '.var_export($case, true).';'.<<<'PHP'
function record(...$event) { $GLOBALS['events'][] = $event; }
function pmssCliArgvDebugSplit($argv) { return [false]; }
function pmssCronLockAcquire($name, $onBusy = null) { $handle = fopen($GLOBALS['case']['lock'], 'c'); flock($handle, LOCK_EX | LOCK_NB); return $handle; }
function pmssCheckRtorrentLog(...$args) {}
function pmssCheckRtorrentLogBoth(...$args) {}
function pmssListManagedUsersResult($path) {
    $probe = fopen($GLOBALS['case']['lock'], 'c');
    record('lock', flock($probe, LOCK_EX | LOCK_NB) ? 'free' : 'held');
    return ['exitCode' => 0, 'users' => ['fixtur01']];
}
function pmssDirEnsureExists($dir, $mode) { return true; }
function is_dir($path) { return true; }
function is_link($path) { return false; }
function is_file($path) { return substr($path, -4) !== 'able'; }
function pmssUserServicesParked($user) { return false; }
function pmssUserWatchdogBackoffActive($user, $service) { return false; }
function posix_getpwuid($uid) { return ['name' => $GLOBALS['case']['owner']]; }
function fileowner($path) { return 1001; }
function rtorrentProcessExecutorPids($user) { return ['php' => [], 'screen' => [], 'all' => []]; }
function pmssUserWatchdogProcessPids($user, $pattern) { return []; }
function rtorrentProcessWatchdogStatePaths($dir, $user) { return []; }
function rtorrentProcessClearResolvedWatchdogState($state, $rtorrent, $executor) {}
function pmssCheckRtorrentHandleMissingProcess($user, ...$rest) { record('missing', $user); }
function pmssCheckRtorrentPublishChangedConfigReport($changed, $path, $debug) { record('report', $changed, $path); }
$GLOBALS['events'] = [];
register_shutdown_function(static function () { echo json_encode(['events' => $GLOBALS['events']]); });
$argv = ['checkRtorrent.php'];
PHP;
        $script .= 'eval('.var_export('namespace CheckRtorrentFixture;'.$source, true).');';
        $run = $this->pmssExecInlinePhp($script);
        $result = json_decode((string) end($run['lines']), true);
        $this->assertTrue(is_array($result) && $result['events'] !== [], 'checkRtorrent fixture run failed: '.str_replace("\n", ' // ', substr($run['output'], 0, 1200)));
        return $result;
    }
}
