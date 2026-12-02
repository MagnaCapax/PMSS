<?php
/** Render live-statistics labels and legends using synthetic customer data only. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class LiveStatsRenderTest extends TestCase
{
    public function testTrendCopyWithKnownUnknownAndMissingSamples(): void
    {
        $load = '';
        foreach (['statsLiveModel', 'statsLiveVisual', 'statsLive'] as $module) {
            $load .= $this->pmssInlinePhpLibraryInNamespace('etc/skel/www/'.$module.'.php', 'LiveStatsRenderFixture');
        }
        $results = $this->pmssRunInlinePhpJson(<<<'PHP'
namespace LiveStatsRenderFixture;
// Intercept identity and ring reads so the renderer never observes the host.
function function_exists($name) { return $name === 'posix_getpwuid' || \function_exists($name); }
function posix_geteuid() { return 1000; }
function posix_getpwuid($uid) { return ['name' => 'fixtur01']; }
function is_link($path) { return false; }
function is_file($path) { return isset($GLOBALS['rings'][$path]); }
function file_get_contents($path) { return json_encode(['samples' => $GLOBALS['rings'][$path]]); }
PHP
            .$load.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/testing/outputFixture.php', 'LiveStatsRenderFixture').<<<'PHP'
$results = [];
foreach (['known', 'unknown', 'old-ring', 'latest-missing', 'latest-zero',
    'inbound-unknown', 'outbound-unknown', 'no-own-samples', 'collecting'] as $case) {
    $node = $mine = [];
    foreach ([1000, 1300] as $t) {
        $sample = ['t' => $t, 'dt' => 300, 'cb' => 300, 'ct' => 600,
            'mu' => 500, 'mt' => 1000, 'tx' => 3750000, 'rx' => 1875000];
        if ($case !== 'old-ring' && !($case === 'latest-missing' && $t === 1300)) {
            $unknown = $case === 'unknown' || ($case === 'latest-zero' && $t === 1300);
            $sample += ['tx_capacity' => $unknown || $case === 'outbound-unknown' ? 0 : 1000,
                'rx_capacity' => $unknown || $case === 'inbound-unknown' ? 0 : 1000];
        }
        $node[] = $sample;
        $mine[] = ['t' => $t, 'cpu' => 60, 'mem' => 100, 'tx' => 375000, 'rx' => 0];
    }
    $GLOBALS['rings'] = $case === 'collecting' ? [] : ['/var/lib/pmss/public/node-live.json' => $node];
    if ($case !== 'no-own-samples') $GLOBALS['rings']['/var/lib/pmss/live/fixtur01.json'] = $mine;
    [, $results[$case]] = pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssStatsLiveRender');
}
echo json_encode($results);
PHP
        );
        foreach ($results as $case => $html) {
            $this->assertStringNotContainsString('24 h trend', $html);
            if ($case === 'collecting') {
                $this->assertStringContainsString('Live statistics are being collected.', $html);
                $this->assertStringNotContainsString('<table', $html);
                continue;
            }
            $this->assertStringContainsAllStrings(['<th>Last 24 h</th>', '<th>CPU</th>', '<th>RAM</th>',
                '<th>Network out</th>', '<th>Network in</th>',
                'Thin lines show the node total and your own usage for each row over the last 24 hours.',
                'node</span> = whole server', 'you</span> = your own usage.'], $html);
            // Each unknown direction gets three cell notices and one trend notice.
            $unknown = ['unknown' => 2, 'old-ring' => 2, 'latest-missing' => 2,
                'latest-zero' => 2, 'inbound-unknown' => 1, 'outbound-unknown' => 1][$case] ?? 0;
            $this->assertSame(4 * $unknown, substr_count($html, 'Capacity not sampled yet'), $case);
            $this->assertSame(12 - 3 * $unknown, substr_count($html, 'class="live-bar"'), $case);
            $this->assertSame(8 - 2 * $unknown, substr_count($html, '<polyline'), $case);
            foreach (['out', 'in'] as $direction) {
                preg_match('~<tr><th>Network '.$direction.'</th>(.*?)</tr>~', $html, $row);
                $this->assertStringContainsString('node 0.1 Mbit/s', $row[1]);
                $this->assertSame($unknown === 2 || $case === ($direction === 'in' ? 'inbound-unknown' : 'outbound-unknown'),
                    strpos($row[1], 'Capacity not sampled yet') !== false, $case.' '.$direction);
            }
        }
    }
}
