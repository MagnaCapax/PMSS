<?php
namespace PMSS\Tests;

require_once __DIR__.'/WelcomeViewFixture.php';

/** Welcome "Disk wait" card and the fleetCompare.php queue script (ADR 0227). */
final class FleetCompareTest extends TestCase
{
    use WelcomeViewFixture;
    private const NOW = 1793700000;

    /** Run pmssFleetCompareArgsParse in a child process (the script pulls in the root-side writer libraries). */
    private function scriptParse(array $args): ?array
    {
        $out = $this->pmssRunInlinePhp('define("PMSS_TEST_MODE", true); require '.var_export($this->pmssRepoPath('scripts/util/remote/fleetCompare.php'), true)
            .'; echo json_encode(pmssFleetCompareArgsParse('.var_export($args, true).'), JSON_PRESERVE_ZERO_FRACTION);', [], '2>&1');
        $this->assertStringNotContainsString('Warning', $out);
        return json_decode($out, true);
    }

    public function testScriptAcceptsOnlyATierNamePlainNumbersAndATenDigitTimestamp(): void
    {
        $this->assertSame(['tier' => 'M1000-SSD', 'psi' => 14.2, 'svcMs' => 31.0, 'ts' => 1793681379], $this->scriptParse(['M1000-SSD', '14.20', '31', '1793681379']));
        $this->assertSame(['tier' => null, 'psi' => 0.0, 'svcMs' => 4.25, 'ts' => 1793681379], $this->scriptParse(['-', '0', '4.25', '1793681379']));
        // ADR 0237: an optional fifth number, the service group's median read latency.
        $this->assertSame(['tier' => 'M1000-SSD', 'psi' => 1.0, 'svcMs' => 2.0, 'ts' => 1793681379, 'groupIopingMs' => 0.24], $this->scriptParse(['M1000-SSD', '1', '2', '1793681379', '0.24']));
        foreach ([
            ['M1000', '1', '2'], ['M1000', '1', '2', '1793681379', '6', '7'], ['M1000', '1', '2', '1793681379', '-1'],
            ['M1000', '1', '2', '1793681379', '0.123'], ['M1000', '1', '2', '1793681379', ''], ['M1000', '1', '2', '1793681379', '1;id'], ['M1000', '1.234', '2', '1793681379'], ['M1000', '1234567', '2', '1793681379'],
            ['M1000', '-1', '2', '1793681379'], ['M1000', '1e3', '2', '1793681379'], ['M1000', '1;id', '2', '1793681379'], ['M1000', "1\n", '2', '1793681379'],
            ['M1000', '1', '', '1793681379'], ['M1000', '1', '2', '179368137'], ['M1000', '1', '2', '17936813790'], ['M1000', '1', '2', '1793681379.5'],
            ['', '1', '2', '1793681379'], ['a;touch', '1', '2', '1793681379'], ['$(id)', '1', '2', '1793681379'], ['M 1000', '1', '2', '1793681379'],
            ["M1000\n", '1', '2', '1793681379'], ['abcdefghijklmnopq', '1', '2', '1793681379'], ['../x', '1', '2', '1793681379'],
        ] as $args) {
            $this->assertSame(null, $this->scriptParse($args), json_encode($args));
        }
    }

    private function feed(array $tiers, array $fleet, int $generated): string
    {
        return json_encode(['generated_at' => gmdate('c', $generated), 'fleet' => $fleet, 'tiers' => $tiers]);
    }

    private function row(float $psi, float $svc, string $status = 'reporting'): array
    {
        return ['status' => $status, 'avg_psi_io_full' => $psi, 'avg_service_time_ms' => $svc];
    }

    /** Render the card through the real helper tail of welcome.php, with the feed in an account cache file. */
    private function cardFor($own, ?string $feed, bool $ownRaw = false, int $serviceId = 0): string
    {
        $dir = $this->pmssMakeTempDir('pmss-fleet-compare-');
        $fixture = $this->welcomeViewFixture($dir.'/welcome.php');
        $ownFile = $dir.'/fleetCompare.json';
        if ($own !== null) $this->pmssWriteFile($ownFile, $ownRaw ? $own : json_encode($own));
        if ($feed !== null) {
            $this->pmssWriteFile($dir.'/home/.cache/pmss-welcome/'.substr(sha1('https://pulsedmedia.com/data/v1/fleet-performance.json'), 0, 16).'.cache', $feed);
        }
        $out = $this->pmssRunInlinePhpRequire($fixture, 'echo json_encode(pmssWelcomeHomeFleetMetricHtmlBuild('.var_export($dir.'/home', true).', '.var_export($ownFile, true).', '.self::NOW.', '.$serviceId.'));', [], '2>&1');
        $this->assertStringContainsAndOmitsStrings([], ['Warning', 'Notice'], $out);
        return (string) json_decode($out, true);
    }

    public function testCardLinksTheClientAreaServicePageAndStatesNoAmounts(): void
    {
        $card = $this->cardFor(self::OWN, $this->goodFeed(), false, 4242);
        $this->assertStringContainsAllStrings([
            'href="https://pulsedmedia.com/clients/clientarea.php?action=productdetails&amp;id=4242"',
            'Want another server? See your options',
        ], $card);
        $this->assertSame(0, preg_match('/\b\d+ days?\b|bonus|free/i', strip_tags($card)));
        $this->assertStringNotContainsString('clientarea.php', $this->cardFor(self::OWN, $this->goodFeed()));
    }

    /** Fixed account observation; scenario overrides retain left-hand union precedence. */
    private const OWN = ['tier' => 'M1000', 'psi' => 14.2, 'svcMs' => 31.0, 'ts' => self::NOW - 3600];

    private function goodFeed(): string
    {
        return $this->feed(['M1000' => $this->row(22.8, 43.0), 'V1000' => $this->row(5.0, 9.0)], $this->row(10.0, 20.0), self::NOW - 1800);
    }

    public function testCardShowsExactNumbersAndATickAtTheTierAverage(): void
    {
        $below = $this->cardFor(self::OWN, $this->goodFeed());
        $this->assertStringContainsAllStrings([
            'Disk wait', 'lower is better', '14.2%',
            'Fleet: 22.8%<br>Response 31.0 ms · fleet 43.0 ms',
            'class="h-tick" style="left:50%"', 'class="s-base" style="width:31.14%"', 'on the same plan family',
        ], $below);
        $this->assertStringContainsString('width:65.79%', $this->cardFor(['psi' => 30.0] + self::OWN, $this->goodFeed()));
        $this->assertStringContainsString('width:100%', $this->cardFor(['psi' => 90.0] + self::OWN, $this->goodFeed()));
        $this->assertStringContainsString('Response 30.6 ms', $this->cardFor(['svcMs' => 30.64] + self::OWN, $this->goodFeed()));
        $this->assertStringContainsAndOmitsStrings([], ['worse', 'overloaded', 'slow', 'bad'], strtolower($below));
    }

    public function testNoPublicTierOrANonReportingTierUsesTheFleetWideAverage(): void
    {
        foreach ([['tier' => null] + self::OWN, ['tier' => 'Unknown-Tier'] + self::OWN, ['tier' => 'Dragon-R'] + self::OWN, ['tier' => '../x'] + self::OWN] as $own) {
            $feed = $this->feed(['Dragon-R' => $this->row(1.0, 1.0, 'no_recent_data')], ['status' => 'reporting', 'avg_psi_io_full' => 10.0, 'avg_service_time_ms' => 20.0], self::NOW - 600);
            $html = $this->cardFor($own, $feed);
            $this->assertStringContainsAllStrings([
                'Fleet: 10.0%<br>Response 31.0 ms · fleet 20.0 ms', 'across the fleet',
            ], $html);
        }
        $nullPsi = $this->feed(['M1000' => ['status' => 'reporting', 'avg_psi_io_full' => null, 'avg_service_time_ms' => 43.0]], ['status' => 'reporting', 'avg_psi_io_full' => 10.0, 'avg_service_time_ms' => 20.0], self::NOW - 600);
        $this->assertStringContainsString('Fleet: 10.0%', $this->cardFor(self::OWN, $nullPsi));
    }

    public function testCardIsAbsentWhenAnyInputIsMissingStaleOrInvalid(): void
    {
        $feed = $this->goodFeed();
        $this->assertStringContainsString('Disk wait', $this->cardFor(['ts' => self::NOW - 48 * 3600] + self::OWN, $feed));
        foreach ([
            [null, $feed], [['ts' => self::NOW - 48 * 3600 - 1] + self::OWN, $feed], [['ts' => self::NOW + 7200] + self::OWN, $feed],
            [['psi' => 'abc'] + self::OWN, $feed], [['psi' => '14.2'] + self::OWN, $feed], [['svcMs' => -1] + self::OWN, $feed],
            [self::OWN, null], [self::OWN, '{"fleet":'], [self::OWN, '[]'],
            [self::OWN, $this->feed(['M1000' => $this->row(22.8, 43.0)], ['status' => 'reporting', 'avg_psi_io_full' => 10.0, 'avg_service_time_ms' => 20.0], self::NOW - 48 * 3600 - 1)],
            [self::OWN, $this->feed(['M1000' => $this->row(0.0, 43.0)], ['status' => 'no_recent_data'], self::NOW - 60)],
            [self::OWN, $this->feed(['M1000' => ['status' => 'reporting', 'avg_psi_io_full' => 'x', 'avg_service_time_ms' => 43.0]], [], self::NOW - 60)],
        ] as $case) {
            $this->assertSame('', $this->cardFor($case[0], $case[1]), json_encode($case));
        }
        $broken = self::OWN;
        unset($broken['svcMs']);
        $this->assertSame('', $this->cardFor($broken, $feed));
        $this->assertSame('', $this->cardFor('{"psi": 14.2,', $feed, true));
        $this->assertSame('', $this->cardFor('[]', $feed, true));
    }

    public function testFleetFeedPathIsPinnedAndRefreshedWithTheNewsRequest(): void
    {
        $home = $this->pmssMakeTempDir('pmss-fleet-feed-');
        $fleet = 'https://pulsedmedia.com/data/v1/fleet-performance.json';
        // Serve every HTTPS read from a recorder, so the news request is seen without any network.
        $script = 'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'
            .'class FleetFeedRecorder { public $context; public static $urls = []; private $done = false;'
            .' public function stream_open($path, $mode, $options, &$opened) { self::$urls[] = $path; return true; }'
            .' public function stream_read($count) { if ($this->done) return ""; $this->done = true; return "{\"fixture\":1}"; }'
            .' public function stream_eof() { return $this->done; } public function stream_stat() { return []; } }'
            .'stream_wrapper_unregister("https"); stream_wrapper_register("https", "FleetFeedRecorder");'
            .'pmssTestingStdoutCapture("pmssWelcomeHomeNewsEmit", ['.var_export($home, true).']); echo json_encode(FleetFeedRecorder::$urls);';
        $urls = $this->runWelcomeHome($script);
        $this->assertTrue(in_array($fleet, $urls, true), 'the news refresh also fetches the fleet feed: '.json_encode($urls));
        $cache = $home.'/.cache/pmss-welcome/'.substr(sha1($fleet), 0, 16).'.cache';
        $this->assertSame('{"fixture":1}', @file_get_contents($cache), 'the card reads the feed from this cache on the next page load');
    }
}
