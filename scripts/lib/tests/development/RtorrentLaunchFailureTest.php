<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/RtorrentStartFixture.php';

/** Exercise the launcher entry point with isolated account, process and marker I/O. */
final class RtorrentLaunchFailureTest extends TestCase
{
    use RtorrentStartFixture;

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
        $this->pmssAssertArraySubsetSame(['launches' => 0, 'count' => 3, 'custom' => true], $result);
    }

    /** Malformed command fields cannot be converted into launch or config-failure evidence. */
    public function testMalformedCommandFieldsStopBeforeProcessObservation(): void
    {
        foreach (['rc' => [null, false, true, 0.0, '0', [], [0]],
            'timed_out' => [null, 0, 1, '', '0', [], [false]],
            'stdout' => [null, false, true, 0, 1.5, [], ['fixture']],
            'stderr' => [null, false, true, 0, 1.5, [], ['fixture']]] as $field => $samples) {
            foreach ([true, false] as $executor) foreach ($samples as $value) {
                $result = $this->observe(['executor' => $executor, 'strictErrors' => true, 'count' => 3,
                    'command' => [$field => $value], 'polls' => [[1234], []]]);
                $this->pmssAssertArraySubsetSame(['exit' => 1, 'launches' => 1, 'count' => 3,
                    'custom' => true, 'quarantines' => 0, 'snapshots' => []], $result);
                $this->pmssAssertMessagesContain($result['messages'], 'Malformed rTorrent launcher result');
                $this->assertSame(false, in_array('wait', $result['events'], true));
            }
        }
    }

    /** Absence is not a successful empty stream, zero exit or non-timeout observation. */
    public function testMissingCommandFieldsCannotAuthorizeConfigAccounting(): void
    {
        $valid = ['rc' => 0, 'timed_out' => false, 'stdout' => '', 'stderr' => ''];
        foreach (array_keys($valid) as $field) {
            $command = $valid;
            unset($command[$field]);
            $result = $this->observe(['commandResult' => $command, 'strictErrors' => true, 'count' => 3]);
            $this->pmssAssertArraySubsetSame(['exit' => 1, 'count' => 3, 'custom' => true, 'snapshots' => []], $result);
            $this->pmssAssertMessagesContain($result['messages'], 'Malformed rTorrent launcher result');
        }
    }

    /** Matcher failure cannot certify a diagnostic-free launch, even with observable PIDs. */
    public function testOnlyNativeNoMatchCanPassLauncherDiagnostics(): void
    {
        foreach ([false, null, true, '0', '1', 0.0, 1.0, 1, 2, -1, [], [0]] as $status) {
            $result = $this->observe(['launchMatch' => $status, 'strictErrors' => true, 'count' => 3,
                'polls' => [[1234], []]]);
            $this->pmssAssertArraySubsetSame(['exit' => 1, 'count' => 3, 'custom' => true,
                'quarantines' => 0, 'snapshots' => []], $result);
            $this->pmssAssertMessagesContain($result['messages'], 'launcher failed');
            $this->assertSame(false, in_array('wait', $result['events'], true));
        }
    }
}
