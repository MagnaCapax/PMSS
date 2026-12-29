<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/statsHelpers.php';
require_once dirname(__DIR__, 4).'/etc/skel/www/statsAccountResources.php';
require_once __DIR__.'/../../user/planDisplay.php';
require_once __DIR__.'/../../cgroup/bonusCpuWeight.php';
require_once __DIR__.'/../../cgroup/policy.php';

/** Display arithmetic, truthful missing-data states and escaping; all amounts are invented. */
class AccountResourcesTableTest extends TestCase
{
    private function state(): array
    {
        return ['plan' => \pmssPlanDisplayParse(['disk=1000,500,1800', 'ram=1024,512', 'traffic=2000,500',
            'cpuw=100,50', 'iow=100,50', 'threads=100,50', 'bonus=30,30', 'price=1250,EUR']),
            'config' => ['ramMiB' => 1536, 'CPUWeight' => 150, 'IOWeight' => 150, 'cpuQuotaPercent' => 150],
            'quota' => ['used' => 900 * 1073741824], 'trafficUsed' => 1000 * 1024,
            'traffic' => ['limitKnown' => true, 'limitGiB' => 2500, 'bonusGiB' => 500, 'effectiveLimitGiB' => 3000],
            'processBytes' => 512 * 1048576, 'pressure' => []];
    }

    public function testRowsExplainPlanExtrasAndAppliedBonusInOrder(): void
    {
        $rows = \pmssAccountResourcesRowsBuild($this->state());
        $this->assertSame(['Storage', 'Traffic, 30 days', 'RAM', 'CPU threads', 'CPU priority', 'Disk priority'], array_column($rows, 'label'));
        $this->pmssAssertArraySubsetSame(['plan' => '1000 GiB', 'extra' => '500 GiB', 'bonus' => '+300 GiB (+30%)',
            'total' => '1.76 TiB', 'use' => '900 GiB / 1.76 TiB (50%)', 'status' => 'Bonus at maximum'], $rows[0]);
        $this->pmssAssertArraySubsetSame(['bonus' => '+500 GiB', 'total' => '2.93 TiB'], $rows[1]);
        $this->pmssAssertArraySubsetSame(['plan' => '1 GiB', 'extra' => '512 MiB', 'total' => '1.5 GiB'], $rows[2]);
        $this->pmssAssertArraySubsetSame(['plan' => '1', 'extra' => '0.5', 'total' => '1.5'], $rows[3]);
        $this->pmssAssertArraySubsetSame(['bonus' => '+30%', 'total' => '195'], $rows[4]);
    }

    public function testStorageBonusPercentIsDerivedFromTheRowNotTheLoyaltyPercent(): void
    {
        // #1360: loyalty 60% with the disk share at half of it — 300 GiB applied
        // on a 1000 GiB plan is +30%, not +60%. The priority rows keep the
        // loyalty percent 1:1, and the cap status stays a statement about the
        // loyalty percent reaching its cap (pinned by the thresholds test).
        $state = $this->state();
        $state['plan'] = \pmssPlanDisplayParse(['disk=1000,500,1800', 'ram=1024,512', 'traffic=2000,500',
            'cpuw=100,50', 'iow=100,50', 'threads=100,50', 'bonus=60,60', 'price=1250,EUR']);
        $rows = \pmssAccountResourcesRowsBuild($state);
        $this->pmssAssertArraySubsetSame(['bonus' => '+300 GiB (+30%)', 'status' => 'Bonus at maximum'], $rows[0]);
        $this->pmssAssertArraySubsetSame(['bonus' => '+60%'], $rows[4]);
    }

    public function testAbsentPlanNeverInventsASplitAndPreservesKnownUnlimited(): void
    {
        foreach ([['unit' => 'percent', 'value' => 30, 'state' => 'applied'],
            ['unit' => 'percent', 'value' => 0, 'state' => 'zero'], ['unit' => 'gib', 'value' => 500], [],
            ['unit' => 'percent', 'value' => 100, 'state' => 'applied'],
        ] as $bonus) {
            $state = $this->state();
            $state['plan'] = null;
            $state['bonus'] = $bonus;
            $state['quota']['total'] = 1800 * 1073741824;
            $rows = \pmssAccountResourcesRowsBuild($state);
            foreach ($rows as $row) $this->pmssAssertArraySubsetSame(['plan' => '—', 'extra' => '—'], $row);
            $expected = ($bonus['unit'] ?? '') === 'percent' && ($bonus['value'] ?? 0) > 0 ? '+'.$bonus['value'].'%' : '—';
            $this->pmssAssertArraySubsetSame(['bonus' => $expected, 'total' => '1.76 TiB'], $rows[0]);
        }
        foreach ([[false, 0, '—'], [true, 0, 'Unlimited'], [false, 10, '—'], [true, 10, '10 GiB'], [true, 3000, '2.93 TiB']] as [$known, $total, $expected]) {
            $state['traffic'] = ['limitKnown' => $known, 'limitGiB' => $total, 'bonusGiB' => 0, 'effectiveLimitGiB' => $total];
            $this->assertSame($expected, \pmssAccountResourcesRowsBuild($state)[1]['total']);
        }
        $this->assertSame(['Storage', 'Traffic, 30 days', 'RAM'], array_column(\pmssAccountResourcesRowsBuild([]), 'label'));
    }

    public function testEveryInconsistentSplitIsHidden(): void
    {
        foreach (['disk', 'traffic', 'ram', 'threads', 'cpuw', 'iow'] as $index => $key) {
            $state = $this->state();
            $state['plan'][$key]['plan'] += $key === 'disk' ? 1000 : 1;
            $row = \pmssAccountResourcesRowsBuild($state)[$index];
            $this->pmssAssertArraySubsetSame(['plan' => '—', 'extra' => '—'], $row, $key);
            if ($key === 'disk') $this->assertSame('—', $row['bonus']);
            $this->assertTrue($row['total'] !== '—');
        }
    }

    public function testStorageAndTrafficWarningsKeepTheirThresholds(): void
    {
        // The fixture bonus is at its cap, so a usage warning is followed by the cap, never replaces it.
        foreach ([[0, 'Bonus at maximum'], [89, 'Bonus at maximum'], [90, 'Near limit · Bonus at maximum'],
            [92, 'Near limit · Bonus at maximum'], [100, 'At limit · Bonus at maximum'], [101, 'At limit · Bonus at maximum']] as [$percent, $expected]) {
            $state = $this->state();
            $state['quota']['used'] = 1800 * 1073741824 * $percent / 100;
            $this->assertSame($expected, \pmssAccountResourcesRowsBuild($state)[0]['status']);
        }
        foreach ([[0, ''], [79, ''], [80, 'Near limit'], [99, 'Near limit'], [100, 'Near limit'], [101, 'At limit']] as [$percent, $expected]) {
            $state = $this->state();
            $state['trafficUsed'] = 3000 * 1024 * $percent / 100;
            $this->assertSame($expected, \pmssAccountResourcesRowsBuild($state)[1]['status']);
        }
        foreach ([[0, 0, ''], [0, 30, ''], [29, 30, ''], [30, 30, 'Bonus at maximum'], [40, 30, 'Bonus at maximum']] as [$pct, $cap, $expected]) {
            $state = $this->state();
            $state['plan']['bonus'] = ['pct' => $pct, 'cap' => $cap];
            $this->assertSame($expected, \pmssAccountResourcesRowsBuild($state)[0]['status']);
        }
    }

    public function testRamPressureAndUncappedThreads(): void
    {
        foreach ([['THROTTLED', 20, 'At limit'], ['LOW', 101, 'At limit'], ['LOW', 100, ''],
            ['HIGH', 90, ''], ['UNAVAILABLE', null, ''], ['THROTTLED', null, 'At limit']] as [$status, $percent, $expected]) {
            $state = $this->state();
            $state['pressure']['status'] = $status;
            $state['processBytes'] = $percent === null ? null : 1536 * 1048576 * $percent / 100;
            $this->assertSame($expected, \pmssAccountResourcesRowsBuild($state)[2]['status']);
        }
        foreach ([0, null, 1, 150, 100000] as $quota) {
            $state = $this->state();
            $state['config']['cpuQuotaPercent'] = $quota;
            $this->assertSame($quota > 0, in_array('CPU threads', array_column(\pmssAccountResourcesRowsBuild($state), 'label'), true));
        }
    }

    public function testPriorityFormulasMatchEnforcementForBothCaps(): void
    {
        foreach ([1, 50, 150, 999, 1000, 9999, 10000] as $base) {
            foreach ([0, 1, 30, 100, 300, 1000] as $pct) {
                $state = $this->state();
                $state['config']['CPUWeight'] = $state['config']['IOWeight'] = $base;
                $state['plan']['bonus']['pct'] = $pct;
                $rows = \pmssAccountResourcesRowsBuild($state);
                foreach ([4 => \pmssCpuApplyBonusWeight($base, $pct), 5 => \pmssBfqApplyBonusWeight($base, $pct)] as $index => $expected) {
                    $this->pmssAssertArraySubsetSame(['total' => (string) $expected,
                        'status' => $expected >= ($index === 4 ? 10000 : 1000) ? 'Maximum' : ''], $rows[$index]);
                }
            }
        }
    }

    public function testPriceLinksAndEveryDynamicCellAreEscaped(): void
    {
        foreach ([0, 1, 42, 500, 9999] as $id) {
            $state = $this->state();
            $html = \pmssAccountResourcesHtmlBuild(\pmssAccountResourcesRowsBuild($state), $state['plan'], $id);
            $this->assertStringContainsString('6.47 EUR per TB of storage per month.', $html);
            $this->assertSame($id > 0, strpos($html, 'Buy extras') !== false);
            if ($id > 0) $this->assertStringContainsString('upgrade.php?type=configoptions&amp;id='.$id.'" target="_blank" rel="noopener"', $html);
        }
        foreach ([null, ['disk' => ['total' => 0], 'price' => ['cents' => 1250, 'currency' => 'EUR']],
            ['disk' => ['total' => 1800]], ['disk' => ['total' => 1800], 'price' => ['cents' => 0, 'currency' => 'USD']],
            ['disk' => ['total' => 1800], 'price' => ['cents' => 1250, 'currency' => '<img src=x>']],
        ] as $plan) {
            $rows = [['label' => '<script>alert(1)</script>', 'plan' => '"<&', 'extra' => '—',
                'bonus' => '—', 'total' => '—', 'use' => '—', 'status' => '<img src=x>']];
            $html = \pmssAccountResourcesHtmlBuild($rows, $plan, 0);
            $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
            $this->assertStringNotContainsString('<img', $html);
            $this->assertStringContainsString('&quot;&lt;&amp;', $html);
            $this->assertSame(isset($plan['price']) && $plan['disk']['total'] > 0, strpos($html, 'Your price:') !== false);
        }
    }

    public function testStatusSitsUnderTheResourceNameWithOneBadgePerWord(): void
    {
        $state = $this->state();
        $state['quota']['used'] = 1820 * 1073741824;
        $html = \pmssAccountResourcesHtmlBuild(\pmssAccountResourcesRowsBuild($state), $state['plan'], 0);
        // No separate Status column: on a phone that column scrolls out of sight.
        $this->assertStringNotContainsString('>Status</th>', $html);
        $this->assertStringContainsString('<th scope="row">Storage<span class="stats-resources-status bad">At limit</span>'
            .'<span class="stats-resources-status max">Bonus at maximum</span></th>', $html);
        $this->assertSame(6, substr_count($html, '<th scope="col">'));
        $this->assertStringContainsString('<th scope="row">RAM</th>', $html);
    }

    public function testAmountFormattingUsesBinarySizesAndFractionalThreads(): void
    {
        foreach ([[null, 'GiB', '—'], [0, 'MiB', '0 B'], [300, 'GiB', '300 GiB'], [1536, 'MiB', '1.5 GiB'],
            [150, 'threads', '1.5'], [100, 'threads', '1'], [1, 'threads', '0.01'], [0, 'threads', '0'], [10000, 'weight', '10000']] as [$value, $unit, $expected]) {
            $this->assertSame($expected, \pmssAccountResourcesAmountFormat($value, $unit));
        }
    }
}
