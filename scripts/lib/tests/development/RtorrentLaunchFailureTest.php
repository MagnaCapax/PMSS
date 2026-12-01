<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Exercise the launcher entry point with isolated account, process and marker I/O. */
final class RtorrentLaunchFailureTest extends TestCase
{
    /** Run the real entry point in a child; shutdown captures even its early exits. */
    private function observe(array $case): array
    {
        $source = $this->pmssReadRepoFile('scripts/startRtorrent');
        $source = substr($source, strpos($source, '<?php') + 5);
        // Replace dependency loading with namespace-local stubs, retaining the actual control flow.
        $source = preg_replace('/^\h*require_once [^\n]+;\n/m', '', $source);
        // Record every exit status; the shutdown function still prints the result.
        $source = preg_replace('/\bexit\(/', 'fixtureExit(', $source);
        $script = <<<'PHP'
namespace RtorrentLaunchFixture;
// Account and filesystem operations never leave this in-memory fixture.
function logmsg($message) { $GLOBALS['result']['messages'][] = $message; }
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
function pmssUserWatchdogProcessPids(...$args) {
    return $GLOBALS['result']['launches'] ? (array_shift($GLOBALS['case']['polls']) ?? []) : [];
}
function rtorrentProcessExecutorPids(...$args) { return ['all' => []]; }
function pmssUserWatchdogBackoffActive(...$args) { return false; }
function pmssBuildUserServiceShellCommand($user, $command, $login) { return $command; }
function pmssUserWatchdogCommandRun(...$args) {
    $GLOBALS['result']['launches']++;
    $GLOBALS['result']['exportedBeforeLaunch'] = $GLOBALS['result']['exported'] > 0;
    return $GLOBALS['case']['command'] + ['rc' => 0, 'timed_out' => false, 'stdout' => '', 'stderr' => ''];
}
function pmssUserWatchdogTimeoutSeconds($seconds) { return $seconds; }
function pmssUserWatchdogBackoffRecord(...$args) {}
function pmssAccountPathRun(...$args) { return $GLOBALS['case']['cleanup'] ?? true; }
function exec($command, &$lines, &$rc) { $lines = []; $rc = 0; }
function pmssRuntimeDir() { return '/run/pmss'; }
// Exercise the launcher's observation callback without wall-clock waits.
function rtorrentProcessWaitForStablePids($provider, ...$args) {
    foreach ($GLOBALS['case']['polls'] as $unused) $provider();
    return $GLOBALS['case']['stable'] ?? false;
}
function rtorrentProcessClearStaleState($path) {
    if (substr($path, -6) === '.count') $GLOBALS['result']['count'] = 0;
}
function rtorrentProcessCheckFailureCountState($path, $limit) {
    $count = ++$GLOBALS['result']['count'];
    return ['action' => $count >= $limit ? 'stale' : 'wait', 'count' => $count];
}
function rtorrentCustomConfigQuarantine(...$args) {
    $GLOBALS['result']['custom'] = false;
    $GLOBALS['result']['quarantines']++;
    return '/home/fixtur01/.rtorrent.rc.custom.broken-fixture';
}
// Marker bytes and config presence are observable without touching real accounts.
$GLOBALS['case'] = json_decode(getenv('PMSS_TEST_RT_LAUNCH'), true);
$GLOBALS['result'] = ['count' => $GLOBALS['case']['count'], 'custom' => true, 'quarantines' => 0, 'launches' => 0, 'messages' => [], 'exit' => null, 'exported' => 0, 'exportedBeforeLaunch' => false];
register_shutdown_function(function () { echo json_encode($GLOBALS['result']); });
$argc = 2;
$argv = ['startRtorrent', 'fixtur01'];
PHP;
        $script .= 'eval('.var_export('namespace RtorrentLaunchFixture;'.$source, true).');';
        return $this->pmssRunInlinePhpJson($script, [
            'PMSS_TEST_RT_LAUNCH' => json_encode($case + ['count' => 0, 'command' => [], 'polls' => [[], []]]),
        ]);
    }

    /** Repeated environmental failures must preserve a counter already near its limit. */
    public function testScreenErrorsNeverAdvanceExistingCounterInEitherLaunchMode(): void
    {
        foreach ([true, false] as $executor) {
            foreach (['You are not the owner of /run/screen/S-fixtur01.', 'Cannot make directory /run/screen/S-fixtur01'] as $error) {
                foreach (['stdout', 'stderr'] as $channel) {
                    // Include a zero status: explicit screen diagnostics must still stop accounting.
                    foreach ([0, 1] as $rc) {
                        for ($retry = 0; $retry < 6; $retry++) {
                            $result = $this->observe(['executor' => $executor, 'count' => 3, 'command' => [$channel => $error, 'rc' => $rc]]);
                            $this->pmssAssertArraySubsetSame(['count' => 3, 'custom' => true, 'quarantines' => 0], $result);
                            $this->pmssAssertMessagesContain($result['messages'], $error);
                        }
                    }
                }
            }
        }
    }

    /** Non-screen launch failures also cannot implicate the rc file. */
    public function testOtherLauncherFailuresAndTimeoutsPreserveCustomConfig(): void
    {
        foreach ([['rc' => 127, 'stderr' => 'screen: command not found'], ['timed_out' => true]] as $command) {
            $result = $this->observe(['count' => 3, 'command' => $command]);
            $this->pmssAssertArraySubsetSame(['count' => 3, 'custom' => true], $result);
            $this->pmssAssertMessagesContain($result['messages'], 'launcher failed');
        }
    }

    /** A successful screen command alone does not establish that rTorrent started. */
    public function testNeverObservedProcessPreservesCustomConfigAndExistingCount(): void
    {
        $result = $this->observe(['count' => 3]);
        $this->pmssAssertArraySubsetSame(['count' => 3, 'custom' => true], $result);
        $this->pmssAssertMessagesContain($result['messages'], 'never appeared');
    }

    /** Delayed appearance followed by a crash retains four-attempt recovery. */
    public function testObservedCrashLoopStillQuarantinesOnFourthFailure(): void
    {
        $count = 0;
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $result = $this->observe(['count' => $count, 'polls' => [[], [1234], []]]);
            $this->pmssAssertArraySubsetSame(['custom' => $attempt < 4, 'quarantines' => $attempt === 4 ? 1 : 0], $result);
            $count = $result['count'];
        }
        $this->assertSame(0, $count);
    }

    /** Healthy recovery must discard earlier config-failure evidence. */
    public function testStableProcessClearsFailureCounterWithoutQuarantine(): void
    {
        $result = $this->observe(['count' => 3, 'polls' => [[1234], [1234]], 'stable' => true]);
        $this->pmssAssertArraySubsetSame(['count' => 0, 'custom' => true, 'quarantines' => 0], $result);
    }

    /** A start already holding the lock is a skip, not a failure: busy closes the handle and returns false. */
    public function testBusyStartLockTakesTheSkipBranchAndExitsZero(): void
    {
        $result = $this->observe(['lock' => 'busy', 'count' => 3]);
        $this->pmssAssertArraySubsetSame(['exit' => 0, 'launches' => 0, 'count' => 3, 'custom' => true], $result);
        $this->pmssAssertMessagesContain($result['messages'], 'Another startRtorrent is already running');
        foreach ($result['messages'] as $message) $this->assertStringNotContainsString('Failed to open lock file', $message);
    }

    /** A lock that cannot be opened at all keeps refusing, with exit 1. */
    public function testUnavailableStartLockStillRefusesWithExitOne(): void
    {
        $result = $this->observe(['lock' => 'unavailable']);
        $this->pmssAssertArraySubsetSame(['exit' => 1, 'launches' => 0], $result);
        $this->pmssAssertMessagesContain($result['messages'], 'Failed to open lock file');
    }

    /** The lock means "a start is in flight": launched screen and rtorrent must not inherit its descriptor. */
    public function testLaunchedServicesDoNotInheritTheStartLock(): void
    {
        $result = $this->observe(['polls' => [[1234], [1234]], 'stable' => true]);
        $this->pmssAssertArraySubsetSame(['launches' => 1, 'exportedBeforeLaunch' => true, 'exit' => 0], $result);
    }

    /** Failed prelaunch cleanup leaves both the launcher and counter untouched. */
    public function testLegacyCleanupFailureDoesNotCountAsConfigFailure(): void
    {
        $result = $this->observe(['executor' => false, 'cleanup' => false, 'count' => 3]);
        $this->pmssAssertArraySubsetSame(['launches' => 0, 'count' => 3], $result);
        $this->assertTrue($result['custom']);
    }
}
