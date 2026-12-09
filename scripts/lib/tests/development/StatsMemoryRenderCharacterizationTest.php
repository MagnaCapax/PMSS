<?php
/** Lock customer memory-pressure card structure, optional rows and escaped display values. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/statsHelpers.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/webCgroupMemoryStatus.php';

final class StatsMemoryRenderCharacterizationTest extends TestCase
{
    /** Ignore template indentation while keeping all visible text and markup intact. */
    private function render(array $overrides = []): string
    {
        $pressure = $overrides + ['available' => true, 'usage_text' => '1 GiB / 2 GiB', 'status' => 'LOW',
            'throttle_events' => null, 'pressure_some_avg10' => null, 'pressure_full_avg10' => null,
            'memory_high' => null, 'message' => ''];
        [, $html] = \pmssTestingStdoutCapture('pmssStatsMemoryPressureRender', [$pressure]);
        return trim(preg_replace('/>\s+</', '><', $html));
    }

    public function testUnavailableStateNeedsNoOptionalFields(): void
    {
        [, $html] = \pmssTestingStdoutCapture('pmssStatsMemoryPressureRender', [['available' => false]]);
        $this->assertSame('<div class="stats-block"><h6>Memory pressure</h6>'
            .'<pre>Memory pressure data is unavailable for this account.</pre></div>', trim($html));
    }

    public function testBasicCardKeepsItsMarkupAndOrder(): void
    {
        $this->assertSame('<div class="stats-block"><h6>Memory pressure</h6>'
            .'<div class="info-line"><span class="label">Memory usage:</span><span class="value">1 GiB / 2 GiB</span></div>'
            .'<div class="info-line"><span class="label">Memory pressure:</span><span class="value"><span class="status low">LOW</span></span></div>'
            .'<div class="info-line"><span class="label">Pressure avg10:</span><span class="value">some n/a / full n/a</span></div></div>', $this->render());
    }

    public function testOptionalRowsPreserveZeroAndDoNotConfuseNullWithZero(): void
    {
        foreach ([null, 0, 1234] as $events) {
            $html = $this->render(['throttle_events' => $events, 'memory_high' => $events]);
            $this->assertSame($events !== null, strpos($html, 'Throttle events:') !== false);
            $this->assertSame($events !== null, strpos($html, 'Throttle threshold:') !== false);
            if ($events !== null) {
                $this->assertOrderedStrings(['Memory usage:', 'Memory pressure:', 'Throttle events:',
                    'Pressure avg10:', 'Throttle threshold:'], $html);
                $this->assertStringContainsString('>'.number_format($events).'</span>', $html);
            }
        }
    }

    public function testPressureAveragesKeepIndependentFallbacksAndPrecision(): void
    {
        foreach ([[null, null, 'some n/a / full n/a'], [0, 0, 'some 0.00 / full 0.00'],
            ['1.235', null, 'some 1.24 / full n/a'], [null, 2.5, 'some n/a / full 2.50'],
            [3.125, 4.875, 'some 3.13 / full 4.88']] as [$some, $full, $text]) {
            $this->assertStringContainsString($text, $this->render(['pressure_some_avg10' => $some, 'pressure_full_avg10' => $full]));
        }
    }

    public function testModelStringsStayEscapedAndMessageStaysLast(): void
    {
        $html = $this->render(['usage_text' => '<usage>&', 'message' => '<notice>&']);
        $this->assertStringContainsAllStrings(['&lt;usage&gt;&amp;', '&lt;notice&gt;&amp;'], $html);
        $this->assertOrderedStrings(['Pressure avg10:', '<div class="memory-pressure-note">&lt;notice&gt;&amp;</div>'], $html);
        $this->assertStringNotContainsString('memory-pressure-note', $this->render());
    }

    public function testNewStatisticsPartsAreDeliveredBeforeTheirConsumers(): void
    {
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/lib/update/users/filesystem.php', [
            "'www/statsCgroup.php'", "'www/statsServer.php'", "'www/statsMemoryRender.php'",
            "'www/statsLiveModel.php'", "'www/statsLiveVisual.php'", "'www/stats.php'", "'www/statsState.php'",
            "'www/statsHelpers.php'", "'www/statsLive.php'",
        ]);
        $this->pmssAssertRepoFileContainsAllStrings('etc/skel/www/statsHelpers.php', [
            "'statsCgroup.php'", "'statsServer.php'", "'statsMemoryRender.php'", "'statsLiveModel.php'", "'statsLiveVisual.php'",
        ]);
    }

    public function testUpdatedPageKeepsReloadNoticeWithAnOlderStatisticsFacade(): void
    {
        $this->pmssWithCustomerPanelRender(function (string $home, callable $render): void {
            $this->pmssWriteFile($home.'/www/statsHelpers.php', '<?php function pmssStatsSerializedStateRead() { return []; }');
            $result = $render('stats.php', ['minBytes' => 1, 'query' => '']);
            $this->assertStringContainsString('The Info page is being updated on this server. Reload it in a few minutes.', $result['stdout']);
            $this->assertStringNotContainsString('Fatal error', $result['stdout'].$result['stderr']);
        });
    }

    public function testUpdatedPageRendersWithThePreMemoryCardHelperSet(): void
    {
        // #1380: the helper set from before the memory card existed — its facade
        // loads every module it knows, but pmssStatsMemoryPressureRender is
        // undefined. The page must render without the card, not hide behind the
        // updating notice until update.php happens to run.
        $this->pmssWithCustomerPanelRender(function (string $home, callable $render): void {
            $facade = (string) file_get_contents($home.'/www/statsHelpers.php');
            $this->assertStringContainsString("'statsMemoryRender.php', ", $facade);
            $this->pmssWriteFile($home.'/www/statsHelpers.php', str_replace("'statsMemoryRender.php', ", '', $facade));
            $this->assertTrue(@unlink($home.'/www/statsMemoryRender.php'));
            $result = $render('stats.php', ['minBytes' => 1000, 'query' => '']);
            $this->assertStringNotContainsString('The Info page is being updated on this server.', $result['stdout']);
            $this->assertStringNotContainsString('<h6>Memory pressure</h6>', $result['stdout']);
            $this->assertStringContainsString('Disk usage / Quota', $result['stdout']);
            $this->assertStringNotContainsString('Fatal error', $result['stdout'].$result['stderr']);
        });
    }
}
