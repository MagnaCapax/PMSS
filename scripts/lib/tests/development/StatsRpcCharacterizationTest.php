<?php
/** Lock rTorrent probe order and partial results at every failure boundary. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/pmssStats.php';

class StatsRpcCharacterizationTest extends TestCase
{
    public function testEveryThrownProbePreservesOnlyEarlierResults(): void
    {
        // scripts/lib/stats/rtorrent.php remains reachable through stats/collect.php.
        foreach (['RuntimeException', 'Error'] as $exceptionClass) {
            for ($failure = 0; $failure < 7; $failure++) {
                $trace = [];
                $stats = \pmssStatsReadRtorrentStats(function ($socket, $method, $params, $timeout) use (&$trace, $failure, $exceptionClass) {
                    $index = count($trace);
                    $trace[] = [$socket, $method, $params, $timeout];
                    if ($index === $failure) throw new $exceptionClass('fixture RPC failure');
                    return $index < 4 ? [10, 20, 60, 30][$index] : array_fill(0, [6, 4, 2][$index - 4], ['hash']);
                }, '/fixture/socket');
                $this->assertSame(array_slice($this->calls(), 0, $failure + 1), $trace);
                $expected = $this->emptyStats();
                foreach (array_slice(['upload_rate', 'download_rate', 'upload_total', 'download_total'], 0, min(4, $failure)) as $i => $key) {
                    $expected[$key] = (float) [10, 20, 60, 30][$i];
                }
                if ($failure >= 4) {
                    $expected['ok'] = true;
                    $expected['ratio'] = 2.0;
                }
                foreach (array_slice(['torrent_total', 'torrent_active', 'torrent_seeding'], 0, max(0, $failure - 4)) as $i => $key) {
                    $expected[$key] = [6, 4, 2][$i];
                }
                $this->assertSame($expected, $stats);
            }
        }
    }

    public function testMalformedViewDoesNotStopLaterProbesOrCertifyDependentCounts(): void
    {
        for ($invalid = 4; $invalid < 7; $invalid++) {
            $trace = [];
            $stats = \pmssStatsReadRtorrentStats(function ($socket, $method, $params, $timeout) use (&$trace, $invalid) {
                $index = count($trace);
                $trace[] = [$socket, $method, $params, $timeout];
                if ($index === $invalid) return false;
                return $index < 4 ? [10, 20, 60, 30][$index] : array_fill(0, [6, 4, 2][$index - 4], ['hash']);
            }, '/fixture/socket');
            $expected = array_replace($this->emptyStats(), ['ok' => true, 'upload_rate' => 10.0,
                'download_rate' => 20.0, 'upload_total' => 60.0, 'download_total' => 30.0, 'ratio' => 2.0,
                'torrent_total' => 6, 'torrent_active' => 4, 'torrent_seeding' => 2]);
            $expected[['torrent_total', 'torrent_active', 'torrent_seeding'][$invalid - 4]] = null;
            $expected['torrent_downloading'] = $invalid === 4 ? 2 : null;
            $expected['torrent_stopped'] = $invalid === 6 ? 2 : null;
            $this->assertSame($this->calls(), $trace);
            $this->assertSame($expected, $stats);
        }
    }

    private function emptyStats(): array
    {
        return ['ok' => false, 'upload_rate' => null, 'download_rate' => null, 'upload_total' => null,
            'download_total' => null, 'ratio' => null, 'torrent_total' => null, 'torrent_active' => null,
            'torrent_seeding' => null, 'torrent_downloading' => null, 'torrent_stopped' => null];
    }

    private function calls(): array
    {
        return [
            ['/fixture/socket', 'get_up_rate', [], 2], ['/fixture/socket', 'get_down_rate', [], 2],
            ['/fixture/socket', 'get_up_total', [], 2], ['/fixture/socket', 'get_down_total', [], 2],
            ['/fixture/socket', 'd.multicall2', ['main', 'd.get_hash='], 2],
            ['/fixture/socket', 'd.multicall2', ['started', 'd.get_hash='], 2],
            ['/fixture/socket', 'd.multicall2', ['seeding', 'd.get_hash='], 2],
        ];
    }
}
