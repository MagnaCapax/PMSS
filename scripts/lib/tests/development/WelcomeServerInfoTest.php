<?php
namespace PMSS\Tests;

require_once __DIR__.'/WelcomeViewFixture.php';

/** The Welcome status strip's Server card: host uptime only, the host-wide load average is gone (ADR 0147). */
final class WelcomeServerInfoTest extends TestCase
{
    use WelcomeViewFixture;
    /**
     * Render the Server card once per uptime path in a child process. Everything in welcome.php
     * from pmssWelcomeTrafficUpgradeUrlBuild() on is function definitions only, so the tail loads
     * without running the page.
     *
     * @return array<int,string>
     */
    private function renderServerMetrics(array $uptimePaths): array
    {
        $fixture = $this->welcomeViewFixture($this->pmssMakeTempPath('pmss-welcome-server-info-', '.php'));
        $output = $this->pmssRunInlinePhpRequire(
            $fixture,
            '$html = array(); foreach ('.var_export(array_values($uptimePaths), true).' as $path) { $html[] = pmssWelcomeHomeServerMetricHtmlBuild($path); }'
            .'echo json_encode($html);',
            [],
            '2>&1'
        );
        $this->assertStringContainsAndOmitsStrings([], ['Undefined', 'Warning'], $output);
        return $this->pmssDecodeJsonArray($output);
    }

    public function testValidUptimeRendersSharedServerLabel(): void
    {
        list($html) = $this->renderServerMetrics(array($this->pmssWriteTempFile('uptime', "90061.25 1.00\n")));

        $this->assertStringContainsAllStrings(array(
            '<div class="h-metric-l">Server</div>',
            '<div class="h-metric-v">1 day 1 hour</div>',
            'uptime · shared server',
        ), $html);
    }

    public function testSubMinuteUptimeDoesNotRoundUp(): void
    {
        list($html) = $this->renderServerMetrics(array($this->pmssWriteTempFile('uptime', "59.99 10\n")));

        $this->assertStringContainsString('<div class="h-metric-v">under 1 minute</div>', $html);
    }

    public function testMissingUptimeFailsSoft(): void
    {
        list($html) = $this->renderServerMetrics(array($this->pmssWriteTempFile('uptime', "1 1\n").'.missing'));

        $this->assertStringContainsAndOmitsStrings(array('<div class="h-metric-v">—</div>', 'uptime unavailable'), array('shared server'), $html);
    }

    public function testInvalidUptimeInputsFailSoft(): void
    {
        $paths = array();
        foreach (array('', '-1 1', 'nope 1', 'INF 1', 'NAN 1') as $uptime) {
            $paths[] = $this->pmssWriteTempFile('uptime', $uptime);
        }

        foreach ($this->renderServerMetrics($paths) as $index => $html) {
            $this->assertStringContainsString('uptime unavailable', $html, 'uptime case '.$index);
        }
    }

    public function testSymlinkedUptimeFileIsRejected(): void
    {
        $target = $this->pmssWriteTempFile('uptime', "3600 1\n");
        $link = $target.'.link';
        $this->pmssCreateSymlinkOrSkip($target, $link);

        list($linked, $direct) = $this->renderServerMetrics(array($link, $target));
        $this->assertStringContainsString('uptime unavailable', $linked);
        $this->assertStringContainsString('<div class="h-metric-v">1 hour</div>', $direct);
    }

    public function testServerCardDropsHostLoadAverage(): void
    {
        list($html) = $this->renderServerMetrics(array($this->pmssWriteTempFile('uptime', "3600 1\n")));

        $this->pmssAssertStringNotContainsString('load', strtolower($html));
        // The whole page carries no host-wide load figure either (ADR 0147: it shows co-tenant activity).
        $page = strtolower($this->pmssRenderCustomerPanelPage('welcome.php'));
        $this->assertTrue(strpos($page, 'load average') === false && strpos($page, 'server load') === false, 'the welcome page shows a host load figure');
    }

    public function testWelcomeRendersServerCardAfterMemoryCard(): void
    {
        $page = $this->pmssRenderCustomerPanelPage('welcome.php');
        $memory = strpos($page, '<div class="h-metric-l">Memory</div>');
        $server = strpos($page, '<div class="h-metric-l">Server</div>');
        $this->assertTrue($memory !== false && $server !== false, 'both cards are on the welcome page');
        $this->assertTrue($memory < $server, 'the Server card follows the Memory card');
    }
}
