<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InlinePhpJsonTestTrait.php';

/** Run scripts/recreateUser.php for an account called fixtur01 with every host operation recorded, never executed. */
trait RecreateUserFixture
{
    use InlinePhpJsonTestTrait;

    /**
     * Cases: home (default true), backup (a prior backup exists), unwritable, passwordRc, failing (a command substring that exits 1), preinstallOk, environmentOk,
     * environmentReason, swapBackup (the backup becomes a link while the password is set), lock (see lockJobFixture.php).
     *
     * @return array{exit:?int, events:array<int, array>, stderr:array<int, string>, stdout:string}
     */
    protected function observeRecreate(array $case): array
    {
        $source = $this->pmssReadRepoFile('scripts/recreateUser.php');
        $source = substr($source, strpos($source, '<?php') + 5);
        $source = preg_replace(['/^declare\(strict_types=1\);\n/m', '/^\h*require_once [^\n]+;\n/m'], '', $source);
        $source = preg_replace('/\bexit\(/', 'fixtureExit(', $source);
        $script = 'namespace RecreateFixture;require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';require_once '.var_export(dirname(__DIR__, 2).'/testing/lockJobFixture.php', true).';$GLOBALS["case"] = '.var_export($case, true).';'.<<<'PHP'
const SWAPPED = 'swapped';
class RuntimeException extends \RuntimeException {}
function record(...$event) { $GLOBALS['result']['events'][] = $event; }
function fixtureExit($code) { $GLOBALS['result']['exit'] = $code; exit($code); }
function fwrite($handle, $text) { if ($handle === STDERR) { $GLOBALS['result']['stderr'][] = trim($text); return strlen($text); } return \fwrite($handle, $text); }
function pmssRequireHomeMounted($name) {}
function pmssUserAccountLookup($user) { return ['uid' => 1001, 'gid' => 1001]; }
function pmssUserLifecycleRequireSignalSafe($action, $user) {}
function pmssPortManagerReservationPath() { return '/var/lib/pmss/ports'; }
function pmssRuntimeLockPath($name) { return '/run/'.$name; }
function pmssLockFileAcquire($path, $nonBlocking = false, $mode = 'c') { return \pmssTestingLockTake($nonBlocking, $mode); }
function pmssCliReturnWithStderr($message, $rc = 1) { $GLOBALS['result']['stderr'][] = trim($message); return $rc; }
function is_link($path) { return $path === '/home/backup-fixtur01' && !empty($GLOBALS[SWAPPED]); }
function realpath($path) { return $path; }
function stat($path) { return ['uid' => 1001, 'gid' => 1001]; }
function file_exists($path) { return $path === '/home/backup-fixtur01' ? !empty($GLOBALS['case']['backup']) : $path !== '/home/backup-fixtur01.superseded'; }
function is_dir($path) {
    if ($path === '/home/fixtur01') return $GLOBALS['case']['home'] ?? true;
    if ($path === '/home/backup-fixtur01') return !empty($GLOBALS['case']['backup']);
    return $path === '/home/backup-fixtur01.superseded' ? !empty($GLOBALS['case']['backup']) : false;
}
function pmssRecreateRequireWritableDirectories(array $directories) {
    record('writable', $directories);
    if (!empty($GLOBALS['case']['unwritable'])) throw new RuntimeException('not writable: '.$directories[1]);
}
function pmssRecreateMoveTopDirectory($from, $to) { record('move', $from, $to); }
function pmssRecreatePurgeSupersededDirectory($path) { record('purge', $path); return true; }
function failing($command) { return isset($GLOBALS['case']['failing']) && strpos($command, $GLOBALS['case']['failing']) !== false; }
function pmssRunOrExit($command) { \pmssTestingLockJobStart(); record('run', $command); if (failing($command)) fixtureExit(1); }
function pmssRun($command) { record('advisory', $command); return failing($command) ? 1 : 0; }
function pmssPikkumiesPreinstallStateClear($user) { record('preinstall', $user); return $GLOBALS['case']['preinstallOk'] ?? true; }
function pmssRecreateRestoreHome(...$args) { record('restore'); return []; }
function pmssRecreateBonusMarkersRender($user, $home) { record('bonus', $home); return []; }
function pmssRecreateCredentialPathIsSafe($path) { return true; }
function pmssCredentialProcessRun($command, $input) {
    record('password');
    if (!empty($GLOBALS['case']['swapBackup'])) $GLOBALS[SWAPPED] = true;
    return $GLOBALS['case']['passwordRc'] ?? 0;
}
function pmssUpdateUserEnvironment($user, $path, &$reason) {
    record('environment');
    $reason = $GLOBALS['case']['environmentReason'] ?? null;
    return $GLOBALS['case']['environmentOk'] ?? true;
}
function pmssUserLog($user, $message) { record('userLog', $message); }
$GLOBALS['result'] = ['exit' => null, 'events' => [], 'stderr' => [], 'stdout' => ''];
\pmssTestingStdoutShutdownCapture(static function ($output) { $GLOBALS['result']['stdout'] = $output; return json_encode($GLOBALS['result']); });
$argc = 4;
$argv = ['recreateUser.php', 'fixtur01', '2048', '100'];
PHP;
        $script .= 'eval('.var_export('namespace RecreateFixture;'.$source, true).');';
        return $this->pmssDecodeFinalJsonArray($this->pmssExecInlinePhp($script), 'recreateUser fixture run failed: ', 'events');
    }

    /** The recorded commands and moves in order, as one line each. */
    protected function recreateSteps(array $result): array
    {
        $steps = [];
        foreach ($result['events'] as $event) {
            $steps[] = in_array($event[0], ['run', 'advisory'], true) ? $event[0].' '.$event[1]
                : ($event[0] === 'move' ? 'move '.$event[1].' '.$event[2] : $event[0]);
        }
        return $steps;
    }

    /** Position of the first step starting with the prefix, or -1. */
    protected function recreateStepIndex(array $steps, string $prefix): int
    {
        foreach ($steps as $index => $step) {
            if (strpos($step, $prefix) === 0) return $index;
        }
        return -1;
    }
}
