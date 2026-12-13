<?php
namespace PMSS\Tests;

/** Isolate startRtorrent and its phase modules behind in-memory host operations. */
trait RtorrentStartFixture
{
    /** Run the real entry point in a child; shutdown captures even its early exits. */
    protected function observe(array $case): array
    {
        $source = $this->pmssReadRepoFile('scripts/startRtorrent');
        foreach (['startLaunch.php', 'startPreflight.php', 'startRecovery.php'] as $part) {
            $include = "require __DIR__.'/lib/rtorrent/{$part}';";
            // This also accepts the pre-split entry point for baseline characterization.
            if (strpos($source, $include) !== false) {
                $source = str_replace($include, substr($this->pmssReadRepoFile('scripts/lib/rtorrent/'.$part), 6), $source);
            }
        }
        $source = substr($source, strpos($source, '<?php') + 5);
        // Replace dependency loading with namespace-local stubs, retaining the actual control flow.
        $source = preg_replace('/^\h*require_once [^\n]+;\n/m', '', $source);
        // Record every exit status; the shutdown function still prints the result.
        $source = preg_replace('/\bexit\(/', 'fixtureExit(', $source);
        $script = 'namespace RtorrentLaunchFixture;$GLOBALS["case"] = '
            .var_export($case + ['count' => 0, 'command' => [], 'polls' => [[], []]], true).';'.<<<'PHP'
// Account and filesystem operations never leave this in-memory fixture.
const SIGKILL = 9;
function logmsg($message) { $GLOBALS['result']['messages'][] = $message; }
function function_exists($name) {
    return $name === 'pmssUserLog' ? ($GLOBALS['case']['userLog'] ?? false) : \function_exists($name);
}
function pmssUsernameNormalizeIfValid($user) { return $user; }
function pmssResolvePathFromEnv(...$args) { return '/home'; }
function is_file($path) { return false; }
function is_dir($path) { return true; }
function file_exists($path) {
    if (substr($path, -20) === '.rtorrentExecute.php') return $GLOBALS['case']['executor'] ?? true;
    return substr($path, -12) === '.rtorrent.rc';
}
function pmssRuntimeLockPath($path) { return $path; }
// lock: free (default) | busy (held by another start) | unavailable (cannot open); closeOnBusy returns false when busy.
function pmssLockFileAcquire($path, $nonBlocking = false, $mode = 'c', $createParentDir = false, $closeOnBusy = true, &$busy = null) {
    $lock = $GLOBALS['case']['lock'] ?? 'free';
    $busy = $lock === 'busy';
    return $lock === 'free' ? true : false;
}
function pmssLockHandleExportChildCloseFds($handle) { $GLOBALS['result']['exported']++; }
function fixtureExit($code) { $GLOBALS['result']['exit'] = $code; exit($code); }
// Initial probes see no process; only a launch enables the supplied PID samples.
function pmssUserWatchdogProcessPids($user, $pattern, $excluded = [], &$rc = null, &$output = null) {
    if (func_num_args() > 2) {
        $GLOBALS['result']['probes'][] = 'rTorrent';
        $rc = $GLOBALS['case']['rTorrent']['rc'] ?? 0;
        $output = $GLOBALS['case']['rTorrent']['output'] ?? [];
        return $GLOBALS['case']['rTorrent']['pids'] ?? [];
    }
    return $GLOBALS['result']['launches'] ? (array_shift($GLOBALS['case']['polls']) ?? []) : [];
}
function rtorrentProcessExecutorPids($user, &$rc = null, &$output = null) {
    $GLOBALS['result']['probes'][] = 'executor';
    $rc = $GLOBALS['case']['executorProbe']['rc'] ?? 0;
    $output = $GLOBALS['case']['executorProbe']['output'] ?? [];
    return ['all' => $GLOBALS['result']['launches'] ? ($GLOBALS['case']['recoveryExecutors'] ?? []) : ($GLOBALS['case']['executorProbe']['pids'] ?? [])];
}
function pmssUserWatchdogBackoffActive(...$args) {
    $GLOBALS['result']['events'][] = 'backoff';
    return array_shift($GLOBALS['case']['backoffs']) ?? false;
}
function pmssBuildUserServiceShellCommand($user, $command, $login) { return $command; }
function pmssUserWatchdogCommandRun(...$args) {
    $GLOBALS['result']['launches']++;
    $GLOBALS['result']['events'][] = 'launch';
    $GLOBALS['result']['exportedBeforeLaunch'] = $GLOBALS['result']['exported'] > 0;
    if (array_key_exists('commandResult', $GLOBALS['case'])) return $GLOBALS['case']['commandResult'];
    return (array_shift($GLOBALS['case']['commands']) ?? $GLOBALS['case']['command']) + ['rc' => 0, 'timed_out' => false, 'stdout' => '', 'stderr' => ''];
}
// Override only launcher diagnostics; other matchers retain native behavior.
function preg_match($pattern, $subject, &$matches = null) {
    if ($pattern === '/not the owner of|Cannot make directory/i' && array_key_exists('launchMatch', $GLOBALS['case'])) {
        return $GLOBALS['case']['launchMatch'];
    }
    return \preg_match($pattern, $subject, $matches);
}
function pmssUserWatchdogTimeoutSeconds($seconds) { return $seconds; }
function pmssUserWatchdogBackoffRecord(...$args) {}
function pmssAccountPathRun(...$args) { return $GLOBALS['case']['cleanup'] ?? true; }
function exec($command, &$lines, &$rc) {
    $GLOBALS['result']['snapshots'][] = $command;
    $lines = $GLOBALS['case']['snapshot']['lines'] ?? [];
    $rc = $GLOBALS['case']['snapshot']['rc'] ?? 0;
}
function rtorrentProcessPsOutput($arguments) {
    exec('ps '.$arguments, $lines, $rc);
    return $rc === 0 ? $lines : [];
}
function pmssRuntimeDir() { return '/run/pmss'; }
// Exercise the launcher's observation callback without wall-clock waits.
function rtorrentProcessWaitForStablePids($provider, ...$args) {
    $GLOBALS['result']['events'][] = 'wait';
    foreach ($GLOBALS['case']['polls'] as $unused) $provider();
    return array_shift($GLOBALS['case']['stability']) ?? ($GLOBALS['case']['stable'] ?? false);
}
function rtorrentProcessClearStaleState($path) {
    $GLOBALS['result']['events'][] = 'clear:'.pathinfo($path, PATHINFO_EXTENSION);
    if (substr($path, -6) === '.count') $GLOBALS['result']['count'] = 0;
}
function rtorrentProcessCheckFailureCountState($path, $limit) {
    $GLOBALS['result']['events'][] = 'count';
    $count = ++$GLOBALS['result']['count'];
    return ['action' => $count >= $limit ? 'stale' : 'wait', 'count' => $count];
}
function rtorrentCustomConfigQuarantine(...$args) {
    $GLOBALS['result']['events'][] = 'quarantine';
    $GLOBALS['result']['custom'] = false;
    $GLOBALS['result']['quarantines']++;
    return array_key_exists('quarantine', $GLOBALS['case']) ? $GLOBALS['case']['quarantine'] : '/home/fixtur01/.rtorrent.rc.custom.broken-fixture';
}
function pmssUserLog($user, $message) { $GLOBALS['result']['events'][] = 'userLog:'.$message; }
function rtorrentProcessKillPids($pids, $signal) { $GLOBALS['result']['events'][] = ['kill', $pids, $signal]; }
function usleep($duration) { $GLOBALS['result']['events'][] = ['sleep', $duration]; }
// Marker bytes and config presence are observable without touching real accounts.
$GLOBALS['case'] += ['commands' => [], 'backoffs' => [], 'stability' => []];
$GLOBALS['result'] = ['count' => $GLOBALS['case']['count'], 'custom' => true, 'quarantines' => 0, 'launches' => 0, 'messages' => [], 'exit' => null, 'exported' => 0, 'exportedBeforeLaunch' => false, 'probes' => [], 'snapshots' => [], 'events' => []];
register_shutdown_function(function () { echo json_encode($GLOBALS['result']); });
if (!empty($GLOBALS['case']['strictErrors'])) {
    set_error_handler(static function ($severity, $message, $file, $line) {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });
}
$argc = 2;
$argv = ['startRtorrent', 'fixtur01'];
PHP;
        $script .= 'eval('.var_export('namespace RtorrentLaunchFixture;'.$source, true).');';
        return $this->pmssRunInlinePhpJson($script);
    }

}
