<?php
namespace PMSS\Tests;

/** Lock startRtorrent probe precedence, exit boundaries and diagnostic bytes. */
require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/RtorrentStartFixture.php';

final class RtorrentStartPreflightCharacterizationTest extends TestCase
{
    use RtorrentStartFixture;

    public function testRunningProcessWinsOverEveryProbeStatusAndSkipsLaterWork(): void
    {
        foreach (['rTorrent', 'executorProbe'] as $probe) {
            foreach ([0, 1, 2, 124, -1] as $rc) {
                $result = $this->observe([$probe => ['pids' => [1234], 'rc' => $rc], 'count' => 3]);
                $this->pmssAssertArraySubsetSame([
                    'exit' => 0, 'launches' => 0, 'count' => 3, 'custom' => true,
                    'probes' => $probe === 'rTorrent' ? ['rTorrent'] : ['rTorrent', 'executor'],
                    'snapshots' => [],
                    'messages' => [$probe === 'rTorrent'
                        ? 'rTorrent already running for fixtur01; skipping start'
                        : 'Executor already running for fixtur01 but rtorrent missing; refusing to start another executor'],
                ], $result);
            }
        }
    }

    public function testFailedEmptyProbeKeepsDiagnosticRowsAndStopsBeforeLaunch(): void
    {
        foreach (['rTorrent', 'executorProbe'] as $probe) {
            foreach ([2, 124, 255, -1] as $rc) {
                $kind = $probe === 'rTorrent' ? 'rTorrent' : 'executor';
                $result = $this->observe([$probe => ['rc' => $rc, 'output' => ['first', ' second ']], 'count' => 3]);
                $this->pmssAssertArraySubsetSame([
                    'exit' => 1, 'launches' => 0, 'count' => 3, 'custom' => true,
                    'probes' => $probe === 'rTorrent' ? ['rTorrent'] : ['rTorrent', 'executor'],
                    'snapshots' => [],
                    'messages' => ["[WARN] Failed to check {$kind} process state for fixtur01 (rc={$rc}): first |  second "],
                ], $result);
            }
        }
    }

    public function testBothEmptySuccessStatusesReachTheLauncherInOrder(): void
    {
        foreach ([0, 1] as $rtorrentRc) {
            foreach ([0, 1] as $executorRc) {
                $result = $this->observe(['rTorrent' => ['rc' => $rtorrentRc], 'executorProbe' => ['rc' => $executorRc],
                    'command' => ['rc' => 127, 'stderr' => 'launch unavailable'], 'count' => 3]);
                $this->pmssAssertArraySubsetSame([
                    'exit' => 1, 'launches' => 1, 'count' => 3, 'quarantines' => 0,
                    'probes' => ['rTorrent', 'executor'], 'snapshots' => [],
                    'exportedBeforeLaunch' => true,
                ], $result);
            }
        }
    }

    public function testSnapshotRetainsHeadingFilteringCaseAndTrimmedRows(): void
    {
        foreach ([[], ['other process'], [' 77 RTORRENT ', ' 88 rtorrentExecute.php ', ' 99 SCREEN ', 'other process']] as $rows) {
            $result = $this->observe(['snapshot' => ['lines' => $rows], 'polls' => [[1234], [1234]], 'stable' => true]);
            $messages = ['Starting rTorrent for fixtur01 via .rtorrentExecute.php'];
            if ($rows !== []) $messages[] = 'Process snapshot (rtorrent/screen/php wrapper):';
            if (count($rows) > 1) $messages = array_merge($messages, ['77 RTORRENT', '88 rtorrentExecute.php', '99 SCREEN']);
            $messages[] = '[INFO] Waiting up to 30s for rTorrent to appear for fixtur01 and 30s more to confirm survival';
            $this->pmssAssertArraySubsetSame([
                'exit' => 0, 'count' => 0, 'launches' => 1, 'messages' => $messages,
                'snapshots' => ["ps -u 'fixtur01' -o pid=,ppid=,stat=,lstart=,comm=,args="],
            ], $result);
        }
    }

    public function testFailedSnapshotDiscardsPartialRowsWithoutFailingAStableStart(): void
    {
        foreach ([1, 2, 124, 255] as $rc) {
            $result = $this->observe(['snapshot' => ['rc' => $rc, 'lines' => ['77 rtorrent']],
                'polls' => [[1234], [1234]], 'stable' => true, 'count' => 3]);
            $this->pmssAssertArraySubsetSame(['exit' => 0, 'count' => 0, 'launches' => 1, 'messages' => [
                'Starting rTorrent for fixtur01 via .rtorrentExecute.php',
                '[INFO] Waiting up to 30s for rTorrent to appear for fixtur01 and 30s more to confirm survival',
            ]], $result);
        }
    }
}
