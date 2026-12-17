<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../user/qbittorrentWatchdog.php';
require_once __DIR__.'/../fixtures/UserConfigFlowTrait.php';

/** Port convergence is stopped-only and follows pending-save restoration. */
final class QbittorrentWatchdogPortReconcileTest extends TestCase
{
    use UserConfigFlowTrait;

    public function testUserConfigLeavesLiveThrottleDriftForWatchdog(): void
    {
        $writes = static function (array $events): array {
            return array_values(array_filter($events, static function (array $event): bool { return $event[0] === 'qbittorrent-throttle'; }));
        };
        // A stopped client gets the account's cap written; a running one is left to the watchdog, which stops it first.
        $this->assertSame([['qbittorrent-throttle', 256]], $writes($this->pmssRunUserConfigFlow(['live' => []])));
        $this->assertSame([], $writes($this->pmssRunUserConfigFlow(['live' => [4321]])));
    }

    public function testSlowShutdownDefersTheStoppedWriterAndStartUntilALaterPass(): void
    {
        $home = $this->pmssMakeTrackedHomeRoot('pmss-qbt-slow-stop-').'/fixtur01';
        $this->pmssWriteFile($home.'/.torrentThrottle', "256\n");
        $running = true;
        $events = [];
        $ops = [
            'running' => static function () use (&$events, &$running): bool { $events[] = 'running'; return $running; },
            'account' => static function ($user, $home, $cap, $apply) use (&$events, &$running): bool {
                if ($apply && $running) throw new \RuntimeException('Slow shutdown reached the stopped writer');
                $events[] = $apply ? 'write' : 'compare'; return true;
            },
            'stop' => self::pmssMakeCallbacks(['term' => null], $events)['term'],
        ] + self::pmssMakeCallbacks(['read' => 256, 'log' => null]);
        $this->assertTrue(\pmssQbittorrentThrottleWatchdog('fixtur01', $home, true, $ops));
        $this->assertSame(['compare', 'term', 'running'], $events);
        $running = false;
        $events = [];
        $this->assertFalse(\pmssQbittorrentThrottleWatchdog('fixtur01', $home, false, $ops));
        $this->assertSame(['running', 'write'], $events);
    }

    public function testWatchdogLoadsAndRunsWebUiPortReconcilerBeforeRestartDecisions(): void
    {
        $events = [];
        $this->assertFalse(\pmssQbittorrentWatchdogRunning('t', '/fixture/t', [
            'throttle' => static function ($user, $running) use (&$events): bool { $events[] = 'throttle'; return $running; },
        ]
            + self::pmssMakeCallbacks(['portResolve' => 45678, 'proxy' => true, 'running' => false, 'account' => true])
            + self::pmssMakeCallbacks(['port' => true, 'auth' => false, 'managed' => null], $events)));
        $this->assertSame(['port', 'auth', 'managed', 'throttle'], $events);
    }

    public function testStoppedRestoreFailureBlocksWritersAndStart(): void
    {
        $events = [];
        $unreachable = static function (): void { throw new \RuntimeException('Refused restore reached a managed writer'); };
        $this->assertTrue(\pmssQbittorrentWatchdogRunning('t', '/fixture/t', [
            'account' => self::pmssMakeCallbacks(['restore' => false], $events)['restore'],
            'port' => $unreachable, 'auth' => $unreachable, 'managed' => $unreachable,
        ] + self::pmssMakeCallbacks(['portResolve' => 45678, 'proxy' => true, 'running' => false])));
        $this->assertSame(['restore'], $events);
    }

    public function testUnrepairedMarkerStillGetsEveryStoppedRepairAndBlocksStart(): void
    {
        $events = [];
        $this->assertTrue(\pmssQbittorrentWatchdogRunning('t', '/fixture/t', [
            'account' => static function ($user, $home, $observe = false, $release = false) use (&$events): bool {
                $events[] = $release ? 'release' : 'restore'; return !$release;
            },
            'throttle' => static function (): void { throw new \RuntimeException('Refused account reached restart decisions'); },
        ]
            + self::pmssMakeCallbacks(['portResolve' => 45678, 'proxy' => true, 'running' => false])
            + self::pmssMakeCallbacks(['port' => true, 'auth' => false, 'managed' => null], $events)));
        $this->assertSame(['restore', 'port', 'auth', 'managed', 'release'], $events);
    }
}
