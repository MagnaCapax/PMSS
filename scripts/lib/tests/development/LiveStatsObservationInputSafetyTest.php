<?php
/** Verify raw live-stat observation guards without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/liveStats.php';

class LiveStatsObservationInputSafetyTest extends TestCase
{
    // Include unselected rows and guest fields so corruption cannot hide outside a capture.
    private const INPUTS = [
        "cpu  100 0 100 800 100 0 0 0 900 800\ncpu0 1 0 0 1 0 0 0 0 0 0\n",
        "MemTotal: 1000 kB\nMemFree: 200 kB\nMemAvailable: 400 kB\n",
        "Inter-| Receive\n face |bytes\n lo: 1 0 0 0 0 0 0 0 1 0 0 0 0 0 0 0\n"
            ." eth0: 7000 1 0 0 0 0 0 0 3000 1 0 0 0 0 0 0\n",
        'eth0',
    ];
    private const COUNTERS = ['busy' => 200, 'total' => 1100, 'mem_total' => 1024000,
        'mem_used' => 614400, 'rx' => 7000, 'tx' => 3000, 'steal' => 0];

    public function testNodeObservationsRejectNulAtEveryPosition(): void
    {
        $this->assertSame(self::COUNTERS, \pmssLiveStatsNodeCountersParse(...self::INPUTS));
        foreach (self::INPUTS as $field => $raw) {
            for ($offset = 0; $offset <= strlen($raw); $offset++) {
                $inputs = self::INPUTS;
                $inputs[$field] = substr($raw, 0, $offset)."\0".substr($raw, $offset);
                $this->assertSame(null, \pmssLiveStatsNodeCountersParse(...$inputs),
                    'field '.$field.' offset '.$offset);
            }
        }
    }

    public function testCleanNodeObservationsRetainWhitespaceAndLiteralInterfaceMatching(): void
    {
        foreach (['eth0', 'fixture.0', 'fixture+0', 'fixture-0', '0'] as $iface) {
            foreach (["\n", "\r\n"] as $newline) {
                $inputs = self::INPUTS;
                $inputs[0] = str_replace('100', '000100', $inputs[0]);
                $inputs[1] = str_replace('400', '000400', $inputs[1]);
                $inputs[2] = str_replace('eth0', $iface, $inputs[2]);
                $inputs[3] = $iface;
                foreach ([0, 1, 2] as $field) {
                    $inputs[$field] = str_replace("\n", $newline, $inputs[$field]);
                }
                $this->assertSame(self::COUNTERS, \pmssLiveStatsNodeCountersParse(...$inputs));
            }
        }
    }

    public function testTrafficObservationsRejectNulBeforeTrimmingOrMatching(): void
    {
        $timestamp = '2026-10-17 10:00:00';
        $now = strtotime($timestamp);
        foreach ([$timestamp.': 123', " \t".$timestamp.": 000123 \r\n"] as $line) {
            $this->assertSame(123, \pmssLiveStatsTraffic($line, $now));
            for ($offset = 0; $offset <= strlen($line); $offset++) {
                $corrupt = substr($line, 0, $offset)."\0".substr($line, $offset);
                $this->assertSame(0, \pmssLiveStatsTraffic($corrupt, $now), 'offset '.$offset);
            }
        }
        $this->assertSame(0, \pmssLiveStatsTraffic(null, $now));
    }

    public function testCleanTrafficRetainsIntegerBoundsAndFreshness(): void
    {
        $timestamp = '2026-10-17 10:00:00';
        $now = strtotime($timestamp);
        foreach ([['0', 0], ['000123', 123], [(string) PHP_INT_MAX, PHP_INT_MAX]] as [$raw, $bytes]) {
            $line = " \t".$timestamp.': '.$raw." \r\n";
            // Both the exact freshness limit and a newer-than-previous line remain eligible.
            $this->assertSame($bytes, \pmssLiveStatsTraffic($line, $now + 420, $now - 1));
            $this->assertSame(0, \pmssLiveStatsTraffic($line, $now + 421));
            $this->assertSame(0, \pmssLiveStatsTraffic($line, $now, $now));
        }
    }
}
