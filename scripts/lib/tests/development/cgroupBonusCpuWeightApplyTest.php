<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../cgroup/bonusCpuWeight.php';
require_once __DIR__.'/../../cgroup/Manager.php'; // Compare with the preserved CLI sizing API explicitly.

/**
 * Hermetic tests for the Free Bonus Disk -> CPU priority helpers used by
 * /scripts/cron/cgroupBonusCpuWeightApply.php. The bonus comes from bonusPercent in the per-user
 * store record (ADR 0213); a file in the home is never read.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */
class CgroupBonusCpuWeightApplyTest extends TestCase
{
    public function testBonusRaisesWeightAndNeverGoesBelowBase(): void
    {
        foreach ([
            [200, 0, 200],
            [200, 50, 300],
            [100, 300, 400],
            [5000, 300, 10000],   // capped at systemd's maximum
            [10000, 100, 10000],
            [700, -20, 700],      // a negative percent is treated as 0
            [0, 100, 2],          // base floors at 1 before the bonus
            [333, 33, 443],       // round(333 * 1.33) = 442.89 -> 443
        ] as [$base, $pct, $expected]) {
            $actual = \pmssCpuApplyBonusWeight($base, $pct);
            $this->assertSame($expected, $actual, "base=$base pct=$pct");
            $this->assertTrue($actual >= max(1, min($base, \PMSS_CPU_WEIGHT_MAX)), "below base for base=$base pct=$pct");
        }
    }

    public function testBaseWeightFollowsUserConfig(): void
    {
        $this->assertSame(200, \pmssBonusCpuBaseWeight(['CPUWeight' => 200, 'ramMiB' => 4000]));
        $this->assertSame(10000, \pmssBonusCpuBaseWeight(['CPUWeight' => 99999]));
        // CPUWeight 0 or absent: userConfig derives it from the RAM target (floored at 250 MiB).
        $this->assertSame(\PMSS\Cgroup\Manager::calculateWeightFromMemory(4000), \pmssBonusCpuBaseWeight(['CPUWeight' => 0, 'ramMiB' => 4000]));
        $this->assertSame(\PMSS\Cgroup\Manager::calculateWeightFromMemory(250), \pmssBonusCpuBaseWeight(['ramMiB' => 100]));
        $this->assertSame(null, \pmssBonusCpuBaseWeight(['ramMiB' => 0]));
        $this->assertSame(null, \pmssBonusCpuBaseWeight([]));
    }

    public function testBonusComesOnlyFromTheStoredPercent(): void
    {
        foreach ([[['bonusPercent' => 50], 50], [['bonusPercent' => 300], 300], [['bonusPercent' => 301], 0],
            [['bonusPercent' => -1], 0], [['bonusPercent' => '50'], 0], [[], 0]] as [$config, $expected]) {
            $this->assertSame($expected, \pmssUserBonusPercentFromConfig($config), json_encode($config));
        }
    }
    public function testSliceStateParse(): void
    {
        $this->assertSame(['active' => true, 'weight' => 300], \pmssBonusCpuSliceStateParse("ActiveState=active\nCPUWeight=300\n"));
        $this->assertSame(['active' => true, 'weight' => null], \pmssBonusCpuSliceStateParse("ActiveState=active\nCPUWeight=[not set]"));
        $this->assertSame(['active' => false, 'weight' => 100], \pmssBonusCpuSliceStateParse("CPUWeight=100\nActiveState=inactive"));
        $this->assertSame(null, \pmssBonusCpuSliceStateParse("Failed to get properties: Access denied"));
    }

    public function testSliceStateRejectsNulAnywhereInTheObservation(): void
    {
        $valid = "ActiveState=active\nCPUWeight=300\n";
        foreach ([
            "\0".$valid, $valid."\0", "Ignored=\0\n".$valid, $valid."Ignored=\0\n",
            "ActiveState=active\0\nCPUWeight=300\n",
            "ActiveState=active\nCPUWeight=3\0"."00\n",
            "ActiveState=inactive\0\nCPUWeight=300\n",
            "ActiveState=inactive\0\n".$valid,
            "CPUWeight=3\0\n".$valid,
        ] as $raw) {
            // Check both line endings, including corrupt fields a later duplicate would hide.
            foreach ([$raw, str_replace("\n", "\r\n", $raw)] as $output) {
                $this->assertSame(null, \pmssBonusCpuSliceStateParse($output), bin2hex($output));
            }
        }
    }

    public function testSliceStateKeepsTextPropertyContracts(): void
    {
        foreach ([
            ['', null],
            ["CPUWeight=300\n", null],
            ["ActiveState=active\n", ['active' => true, 'weight' => null]],
            ["ActiveState=active\r\nCPUWeight=00042\r\n", ['active' => true, 'weight' => 42]],
            ["ActiveState=failed\nCPUWeight=0\n", ['active' => false, 'weight' => 0]],
            ["Ignored=value=with=equals\nActiveState=active\nCPUWeight=99999\n", ['active' => true, 'weight' => 99999]],
            ["ActiveState=active\nCPUWeight=100000\n", ['active' => true, 'weight' => null]],
            // Preserve last-property precedence, including an unknown final weight.
            ["ActiveState=inactive\nCPUWeight=42\nActiveState=active\nCPUWeight=300\n", ['active' => true, 'weight' => 300]],
            ["ActiveState=active\nCPUWeight=300\nCPUWeight=[not set]\n", ['active' => true, 'weight' => null]],
        ] as [$output, $expected]) {
            $this->assertSame($expected, \pmssBonusCpuSliceStateParse($output), bin2hex($output));
        }
    }

    public function testCronSourceContracts(): void
    {
        $this->pmssAssertRepoFileContainsAndOmitsStrings('scripts/cron/cgroupBonusCpuWeightApply.php', [
            "require_once __DIR__.'/../lib/cgroup/bonusCpuWeight.php';",
            'pmssCgroupDirectPlannedUsers($USERS_DIR, $total, $errors',
            'pmssCpuApplyBonusWeight($base, pmssUserBonusPercentFromConfig($json))',
            "pmssBuildCommand('systemctl', ['set-property', \$slice, 'CPUWeight='.\$want])",
            'if ($state[\'weight\'] === $want) {',
        ],
            // Priority only: no process signals, no unit restarts, no userConfig re-run, no direct writes.
            ['kill ', 'posix_kill', "'restart'", "'try-restart'", 'userConfig.php', 'file_put_contents']);
        $this->pmssAssertRepoFileContainsString('etc/seedbox/config/root.cron',
            '/scripts/cron/cgroupBonusCpuWeightApply.php >> /var/log/pmss/cgroupBonusCpuWeightApply.log 2>&1');
    }
}
