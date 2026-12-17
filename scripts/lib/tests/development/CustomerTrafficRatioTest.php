<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/userTrafficLimit.php';

final class CustomerTrafficRatioTest extends TestCase
{
    public function testRatioStateLocksMonthlyDisplayThresholds(): void
    {
        $this->assertSame(
            array(
                'good' => array('available' => true, 'display' => '2.00:1', 'class' => 'good', 'color' => '#81c784'),
                'warn' => array('available' => true, 'display' => '1.50:1', 'class' => 'warn', 'color' => '#ffb74d'),
                'bad' => array('available' => true, 'display' => '0.50:1', 'class' => 'bad', 'color' => '#ef5350'),
                'zero' => array('available' => true, 'display' => 'N/A', 'class' => 'na', 'color' => '#b0bec5'),
                'missing' => array('available' => false, 'display' => '', 'class' => '', 'color' => ''),
            ),
            array(
                'good' => \pmssTrafficRatioStateBuild(1024, 2048),
                'warn' => \pmssTrafficRatioStateBuild(1024, 1536),
                'bad' => \pmssTrafficRatioStateBuild(2048, 1024),
                'zero' => \pmssTrafficRatioStateBuild(0, 1024),
                'missing' => \pmssTrafficRatioStateBuild(null, 1024),
            )
        );
    }

    public function testWelcomeAndStatsUseSharedTrafficRatioState(): void
    {
        // Both pages are rendered for the same account with three inbound figures; each shows the ratio, class and colour of the shared state.
        $this->pmssWithCustomerPanelRender(function (string $home, callable $render): void {
            foreach ([30720, 15360, 7680] as $inboundMiB) {
                $ingress = serialize(['raw' => ['month' => $inboundMiB, 'week' => 1, 'day' => 1], 'display' => ['month' => 'x', 'week' => 'x', 'day' => 'x'], 'daily' => []]);
                $this->pmssWriteFile($home.'/.trafficDataIngress', $ingress);
                $state = \pmssTrafficRatioStateBuild(15360, $inboundMiB);
                $this->assertTrue(!empty($state['available']));
                $stats = $render('stats.php', ['minBytes' => 5000, 'query' => ''])['stdout'];
                $welcome = $render('welcome.php', ['minBytes' => 10000, 'query' => ''])['stdout'];
                $this->assertStringContainsString('<span class="traffic-ratio '.$state['class'].'">'.$state['display'].'</span>', $stats, 'stats page at '.$inboundMiB);
                $this->assertStringContainsString('ratio <span style="color:'.$state['color'].'">'.$state['display'].'</span>', $welcome, 'welcome page at '.$inboundMiB);
            }
        });
    }
}
