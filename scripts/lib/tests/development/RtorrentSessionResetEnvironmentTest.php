<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../runtime/filesystem.php';

/** Simulate storage and account failures without probing the host or launching services. */
final class RtorrentSessionResetEnvironmentTest extends FunctionObservationTestCase
{
    private function observe(array $case, bool $missing = false): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('RtorrentSessionEnvironmentFixture',
            ['pmssPathExistsOrLink'], <<<'PHP'
function rtorrentProcessUserTargetPathIsSafe(...$args) { return $GLOBALS['case']['safe'] ?? true; }
function is_dir($path) { return $GLOBALS['case']['sessionExists'] ?? true; }
function disk_free_space($path) { $GLOBALS['spacePaths'][] = $path; return array_shift($GLOBALS['case']['space']); }
function file_exists($path) { return $GLOBALS['case']['files'] ?? true; }
function is_link($path) { return false; }
function pmssCheckRtorrentLogBoth($user, $message, $debug) { $GLOBALS['messages'][] = $message; }
function pmssCheckRtorrentSessionResetHostStarvation(...$args) { return $GLOBALS['case']['starved'] ?? ''; }
function pmssUserWatchdogTimeoutSeconds($seconds) { return $seconds; }
function pmssUserWatchdogBackoffRecord(...$args) { $GLOBALS['backoff'][] = $args; }
function pmssAccountPathRun($user, $home, $paths, $command, $input, $timeout, &$timedOut) {
    $GLOBALS['commands'][] = [$user, $home, $paths, $command, $input, $timeout];
    $timedOut = $GLOBALS['case']['timeout'] ?? false;
    return $GLOBALS['case']['accountReady'] ?? true;
}
function rtorrentScgiSocketPath($user) { return '/socket'; }
function pmssCheckRtorrentCleanupStaleSocket(...$args) {}
function is_file($path) { return $path === 'started' || ($path === 'reset' && ($GLOBALS['case']['resetMarker'] ?? false)); }
function rtorrentProcessStartMarkerCounts($marker) { return true; }
function rtorrentProcessCheckFailureCountState(...$args) { return ['count' => $GLOBALS['case']['count'] ?? 3]; }
function rtorrentProcessResetSessionDirectory($home, $user, $log) {
    $GLOBALS['events'][] = 'reset'; $log('Quarantined broken session directory: session -> session.broken-fixture', true);
    return $GLOBALS['case']['resetSuccess'] ?? true;
}
function rtorrentProcessWriteStateFile($path, $value) { $GLOBALS['events'][] = 'write:'.$path; return true; }
function pmssCheckRtorrentStaggerAfterRecentReboot(...$args) { return true; }
function rtorrentProcessStart(...$args) { $GLOBALS['events'][] = 'start'; return 0; }
function pmssCheckRtorrentHandleEscalatedStartFailure(...$args) { $GLOBALS['events'][] = 'escalate'; }
function pmssUserLog($user, $message) { $GLOBALS['accountLog'][] = [$user, $message]; }
PHP, [])
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/rtorrent/sessionResetPreflight.php',
                'RtorrentSessionEnvironmentFixture', ['watchdogMissing.php'])
            .'$GLOBALS["case"] = '.var_export($case + ['space' => [1048576, 1048576]], true)
            .';$missing = '.var_export($missing, true).';'.<<<'PHP'
$GLOBALS['events'] = $GLOBALS['spacePaths'] = $GLOBALS['messages'] = $GLOBALS['commands'] = $GLOBALS['backoff'] = $GLOBALS['accountLog'] = [];
if ($missing) {
    pmssCheckRtorrentHandleMissingProcess('fixtur01', '/home/fixtur01', false, [], [
        'unresponsive' => 'unresponsive', 'startMarker' => 'started', 'startFailure' => 'failure',
        'sessionReset' => 'reset', 'escalation' => 'escalation',
    ], static function () {}, false, 180, 3, 6);
    $ready = null;
} else {
    $ready = pmssCheckRtorrentSessionResetEnvironmentReady('fixtur01', '/home/fixtur01', false);
}
echo json_encode([$ready, $GLOBALS['events'], $GLOBALS['spacePaths'], $GLOBALS['messages'], $GLOBALS['commands'], $GLOBALS['backoff'], $GLOBALS['accountLog']]);
PHP);
    }

    public function testUnavailableOrFullStorageNeverLaunchesAccountProbe(): void
    {
        foreach ([[false], [0], [-1], [1048576, false], [1048576, 0]] as $space) {
            $result = $this->observe(['space' => $space]);
            $this->assertFalse($result[0]);
            $this->assertSame([], $result[4]);
            $this->assertStringContainsString('free space exhausted or unavailable', $result[3][0]);
        }
    }

    public function testUnsafePathNeverProbesStorageOrAccount(): void
    {
        $result = $this->observe(['safe' => false]);
        $this->assertFalse($result[0]);
        $this->pmssAssertArraySubsetSame([2 => [], 4 => []], $result);
    }

    public function testStarvedHostDefersResetBeforeAccountProbeAndNamesTheReason(): void
    {
        $starved = 'host CPU starved (cpu steal 59.0% >= 25%)';
        $result = $this->observe(['starved' => $starved]);
        $this->assertFalse($result[0]);
        $this->pmssAssertArraySubsetSame([4 => []], $result);
        $this->assertSame('session reset deferred: '.$starved, $result[3][0]);
        // The threshold and the retry ladder are unchanged: the account is started again, never reset.
        $this->assertSame(['start'], $this->observe(['starved' => $starved], true)[1]);
        $this->assertSame(['escalate'], $this->observe(['starved' => $starved, 'count' => 6], true)[1]);
    }

    public function testAccountProbeChecksStartupAndWritesAsTheAccountWithDeadline(): void
    {
        $result = $this->observe([]);
        $this->assertTrue($result[0]);
        $this->assertSame(['/home/fixtur01', '/home/fixtur01/session'], $result[2]);
        $this->pmssAssertArraySubsetSame([
            0 => 'fixtur01', 1 => '/home/fixtur01', 2 => $result[2], 4 => null, 5 => 10,
        ], $result[4][0]);
        $this->assertStringContainsAllStrings([
            "test -r '/home/fixtur01/.rtorrent.rc'", 'test -x /usr/local/bin/rtorrent',
            'command -v screen', 'test -r /etc/seedbox/config/localnet',
            'test -s /etc/seedbox/config/localnet', "test -x '/home/fixtur01/.rtorrentExecute.php'",
            "test -r '/home/fixtur01/.scriptsInc.php'", 'command -v php',
            'mktemp --', 'printf x > "$probe"', 'trap', 'rm -f -- "$probe"',
        ], $result[4][0][3]);
    }

    public function testMissingOptionalFilesAndSessionRetainLegacyStartPrerequisites(): void
    {
        $result = $this->observe(['sessionExists' => false, 'files' => false]);
        $this->assertTrue($result[0]);
        $this->assertSame(['/home/fixtur01'], $result[2]);
        $this->assertSame($result[2], $result[4][0][2]);
        $this->assertStringContainsAndOmitsStrings([], ['/etc/seedbox/config/localnet', '.rtorrentExecute.php'], $result[4][0][3]);
    }

    public function testFailedOrTimedOutAccountProbeDefersReset(): void
    {
        foreach ([false, true] as $timeout) {
            $result = $this->observe(['accountReady' => false, 'timeout' => $timeout]);
            $this->assertFalse($result[0]);
            $this->assertSame($timeout ? [['fixtur01', 'rtorrent']] : [], $result[5]);
            $this->assertStringContainsString('account startup or write preflight failed', $result[3][0]);
        }
    }

    public function testEnvironmentalFailuresKeepOriginalSessionAndExistingRetryLadder(): void
    {
        foreach ([['space' => [0]], ['accountReady' => false], ['safe' => false]] as $case) {
            $this->assertSame(['start'], $this->observe($case, true)[1]);
            $this->assertSame(['escalate'], $this->observe($case + ['count' => 6], true)[1]);
        }
    }

    public function testHealthyPreflightPreservesThresholdAndPublishesBackupPath(): void
    {
        foreach ([['count' => 2], ['resetMarker' => true]] as $case) {
            $result = $this->observe($case, true);
            $this->pmssAssertArraySubsetSame([1 => ['start'], 4 => []], $result);
        }
        $result = $this->observe([], true);
        $this->assertSame(['reset', 'write:reset', 'start'], $result[1]);
        $this->assertStringContainsString('session.broken-fixture', $result[6][0][1]);
        $this->assertSame(['reset', 'start'], $this->observe(['resetSuccess' => false], true)[1]);
    }
}
