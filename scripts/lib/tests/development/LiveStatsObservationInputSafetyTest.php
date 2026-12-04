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

    public function testNodeRowsRejectMalformedCounterTokens(): void
    {
        foreach ([0 => ['cpu  ', '100 0 100 800 100 0 0 0 900 800'],
            2 => [' eth0: ', '7000 1 0 0 0 0 0 0 3000 1 0 0 0 0 0 0']] as $field => [$prefix, $row]) {
            $values = explode(' ', $row);
            // Even the last counted field and ignored guest/network fields need whole tokens.
            foreach (array_keys($values) as $index) {
                foreach (['-1', '+1', '1.5', '1e3', '1junk', 'junk', '0x10'] as $invalid) {
                    $inputs = self::INPUTS;
                    $inputs[$field] = $prefix.implode(' ', array_replace($values, [$index => $invalid]))."\n";
                    $this->assertSame(null, \pmssLiveStatsNodeCountersParse(...$inputs), $field.':'.$index.':'.$invalid);
                }
            }
        }
        foreach (['MemTotal: 1000', 'MemAvailable: 400'] as $prefix) {
            foreach (['.5 kB', 'e3 kB', ' kBjunk', ' kB extra', ' kB 1'] as $suffix) {
                $inputs = self::INPUTS;
                $inputs[1] = str_replace($prefix.' kB', $prefix.$suffix, $inputs[1]);
                $this->assertSame(null, \pmssLiveStatsNodeCountersParse(...$inputs), $prefix.$suffix);
            }
        }
    }

    public function testNodeRowsCannotBorrowCountersAcrossLineBreaks(): void
    {
        foreach ([0 => "cpu 100 0 100\n800 100 0 0 0\n", 1 => "MemTotal:\n1000 kB\nMemAvailable: 400 kB\n",
            2 => "eth0: 7000 1 0 0 0 0 0 0\n3000 1 0 0 0 0 0 0\n"] as $field => $row) {
            $inputs = self::INPUTS;
            $inputs[$field] = $row;
            $this->assertSame(null, \pmssLiveStatsNodeCountersParse(...$inputs), 'field '.$field);
        }
    }

    public function testCleanNodeRowsRetainCounterLayoutsAndIgnoredLargeFields(): void
    {
        $cpu = ['100', '0', '100', '800', '100', '0', '0', '0', '900', '800', str_repeat('9', 40), '0'];
        foreach ([4, 5, 8, 9, 10, 12] as $cpuCount) {
            foreach ([9, 16, 18] as $netCount) {
                foreach (["\n", "\r\n", ''] as $newline) {
                    $inputs = self::INPUTS;
                    $inputs[0] = 'cpu'."\t".implode("\t", array_slice($cpu, 0, $cpuCount))." \t".$newline;
                    $inputs[1] = "MemTotal:\t1000 kB \t\r\nMemAvailable:\t400 kB \t".$newline;
                    $net = array_fill(0, $netCount, '0');
                    $net[0] = '7000'; $net[8] = '3000';
                    if ($netCount > 9) $net[$netCount - 1] = str_repeat('9', 40);
                    $inputs[2] = "\teth0:\t".implode("\t", $net)." \t".$newline;
                    $expected = array_replace(self::COUNTERS, ['total' => $cpuCount === 4 ? 1000 : 1100]);
                    $this->assertSame($expected, \pmssLiveStatsNodeCountersParse(...$inputs));
                }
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
