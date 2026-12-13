<?php
namespace PMSS\Tests;

/** Lock startRtorrent recovery accounting, quarantine and retry operation order. */
require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/RtorrentStartFixture.php';

final class RtorrentStartRecoveryCharacterizationTest extends TestCase
{
    use RtorrentStartFixture;

    public function testStableStartClearsBothMarkersAfterWaiting(): void
    {
        $result = $this->observe(['count' => 3, 'polls' => [[1234], [1234]], 'stable' => true]);
        $this->assertSame(['backoff', 'launch', 'wait', 'clear:ts', 'clear:count'], $result['events']);
    }

    public function testMissingProcessAndObservedCrashRetainDistinctCounterPolicies(): void
    {
        foreach ([[], [1234]] as $pids) {
            $result = $this->observe(['count' => 2, 'polls' => [$pids, []]]);
            $this->assertSame(array_merge(['backoff', 'launch', 'wait'], $pids ? ['clear:ts', 'count'] : []), $result['events']);
            $this->assertSame($pids ? 3 : 2, $result['count']);
        }
    }

    /** A refused quarantine still clears the failed-attempt marker before returning. */
    public function testQuarantineRefusalDoesNotRetireExecutorsOrRetry(): void
    {
        $result = $this->observe(['count' => 3, 'polls' => [[1234], []], 'quarantine' => null, 'userLog' => true]);
        $this->assertSame(['backoff', 'launch', 'wait', 'clear:ts', 'count',
            'userLog:startRtorrent: repeated failures; quarantining .rtorrent.rc.custom', 'quarantine', 'clear:count'], $result['events']);
        $this->pmssAssertArraySubsetSame(['count' => 0, 'launches' => 1, 'exit' => 0], $result);
    }

    public function testRecoveryRetiresExecutorsBeforeRetryBackoffAndLaunch(): void
    {
        foreach ([false, true] as $backoff) {
            $result = $this->observe(['count' => 3, 'polls' => [[1234], []], 'recoveryExecutors' => [2345], 'userLog' => true,
                'backoffs' => [false, $backoff], 'stability' => [false, true]]);
            $events = ['backoff', 'launch', 'wait', 'clear:ts', 'count',
                'userLog:startRtorrent: repeated failures; quarantining .rtorrent.rc.custom', 'quarantine', 'clear:count',
                'userLog:startRtorrent: quarantined .rtorrent.rc.custom -> .rtorrent.rc.custom.broken-fixture',
                ['kill', [2345], 9], ['sleep', 250000], 'backoff'];
            if (!$backoff) $events = array_merge($events, ['launch', 'wait',
                'userLog:startRtorrent: started after quarantining .rtorrent.rc.custom']);
            $this->assertSame($events, $result['events']);
            $this->assertSame($backoff ? 1 : 2, $result['launches']);
            $this->assertSame($backoff ? 1 : null, $result['exit']);
        }
    }

    public function testRetryCommandFailureDoesNotEnterAnotherStabilityWait(): void
    {
        $result = $this->observe(['count' => 3, 'polls' => [[1234], []], 'commands' => [[], ['rc' => 127]]]);
        $this->assertSame(['backoff', 'launch'], array_slice($result['events'], -2));
        $this->assertSame(1, count(array_keys($result['events'], 'wait', true)));
        $this->pmssAssertArraySubsetSame(['launches' => 2, 'count' => 0, 'exit' => 1], $result);
    }

    public function testUnstableRetryReportsFailureWithoutCountingOrQuarantiningAgain(): void
    {
        $result = $this->observe(['count' => 3, 'polls' => [[1234], []]]);
        $this->assertSame(['backoff', 'launch', 'wait'], array_slice($result['events'], -3));
        $this->assertSame('[WARN] rTorrent still not running for fixtur01 after quarantining custom config', end($result['messages']));
        $this->pmssAssertArraySubsetSame(['launches' => 2, 'quarantines' => 1, 'count' => 0, 'exit' => null], $result);
    }
}
