<?php
/** Lock systemd property decoding, command bytes and the pure include boundary. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';

final class SystemdPropertyBoundaryCharacterizationTest extends TestCase
{
    /** Exercise the legacy include so the value locks also characterize the unsplit library. */
    private function properties(string $script): array
    {
        return $this->pmssRunRepoInlinePhpRequireJson('scripts/lib/systemdSliceProperties.php', $script);
    }

    public function testCounterDefaultsShareTheSuccessPathWithoutMaskingOverflow(): void
    {
        $actual = $this->properties(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[], ['X' => '007'], ['X' => null], ['X' => '-1'], ['X' => true], ['X' => 1.0],
    ['X' => '9999999999999999999999999999'], ['X' => ' 7 '], ['X' => []]] as $props) {
    $rows[] = pmssMapSystemdIntProperties($props, ['X' => 'first', 'Y' => 'second'], ['X' => 9, 'Y' => 4]);
}
PHP)
        );
        $this->assertSame([
            ['first' => 9, 'second' => 4], ['first' => 7, 'second' => 4],
            ['first' => 9, 'second' => 4], ['first' => 9, 'second' => 4],
            ['first' => 1, 'second' => 4], ['first' => 1, 'second' => 4],
            null, ['first' => 9, 'second' => 4], null,
        ], $actual);
    }

    public function testQueryBytesAndOrderedCaptureProjectionRemainStable(): void
    {
        $actual = $this->properties(<<<'PHP'
$names = ['TasksCurrent', 'MemoryCurrent'];
echo json_encode([
    pmssBuildSystemdShowCommand('user-1001.slice', ['', null, 7, 'MemoryCurrent', 'TasksCurrent', 'MemoryCurrent']),
    pmssBuildSystemdShowCommand('user-1001.slice', []),
    pmssBuildSystemdShowCommand('user-1001.slice', ['MemoryCurrent', "Tasks\0Current"]),
    pmssParseSystemdPropertyOutput($names, "MemoryCurrent=99\nIgnored=yes\nMemoryCurrent= 12 \nTasksCurrent=3"),
    pmssParseSystemdPropertyOutput($names, "MemoryCurrent=12\nIgnored=bad\0\nTasksCurrent=3"),
]);
PHP
        );
        $this->assertSame([
            "systemctl show 'user-1001.slice' -p 'MemoryCurrent' -p 'TasksCurrent' -p 'MemoryCurrent' 2>/dev/null",
            'printf %s ""', 'printf %s ""',
            ['TasksCurrent' => '3', 'MemoryCurrent' => '12'], ['TasksCurrent' => '', 'MemoryCurrent' => ''],
        ], $actual);
    }

    public function testQuotaPrecedenceAndLegacyTrailingIntegersRemainDistinct(): void
    {
        $actual = $this->properties(\pmssTestingJsonReportSource(<<<'PHP'
foreach (['250% trailing', '', 'infinity', '0%', "250%\0", []] as $quota) {
    $quotas[] = pmssSystemdCpuQuotaPercent(['CPUQuota' => $quota, 'CPUQuotaPerSecUSec' => '1s', 'CPUQuotaPeriodUSec' => '5s']);
}
$trailing = array_map('pmssSystemdPropertyTrailingInt', ['8:0 1024', '0', '-12', 'infinity 12', '1000000000000000', "12\0"]);
PHP, '[$quotas, $trailing, pmssSystemdTimeSpanUsec(\'1s 500ms\'), gettype(pmssSystemdTimeSpanUsec(\'1s\'))]', '$quotas = [];')
        );
        $this->assertSame([[250, 100, 100, null, null, null], [1024, null, 12, null, null, null], 1500000, 'double'], $actual);
    }

    public function testPureIncludeDecodesPropertiesOnItsOwn(): void
    {
        $this->assertSame([['CPUQuota' => '150%'], ['tasks' => 4], 150],
            $this->pmssRunRepoInlinePhpRequireJson('scripts/lib/runtime/systemdProperties.php', <<<'INNER'
echo json_encode([
    pmssParseSystemdPropertyOutput(['CPUQuota'], 'CPUQuota=150%'),
    pmssMapSystemdIntProperties(['TasksCurrent' => '4'], ['TasksCurrent' => 'tasks']),
    pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1500ms']),
]);
INNER));
    }

    public function testLighttpdPlannerLoadsItsQuotaDecoderDirectly(): void
    {
        $this->assertSame([250, 300],
            $this->pmssRunRepoInlinePhpRequireJson('scripts/lib/lighttpd/resourcePlan.php', <<<'INNER'
echo json_encode([
    pmssExtractCpuQuotaPercent(['CPUQuotaPerSecUSec' => '2500ms'], ['cpuQuotaPercent' => 500]),
    pmssExtractCpuQuotaPercent(['CPUQuota' => '85%'], ['cpuQuotaPercent' => 300]),
]);
INNER));
    }

    public function testCgroupPlannerBuildsTheShowCommandWhenLoadedAlone(): void
    {
        $this->assertSame("systemctl show 'user-1001.slice' -p 'MemoryHigh' 2>/dev/null",
            $this->pmssRunRepoInlinePhpRequire('scripts/lib/cgroup/plan.php',
                'echo pmssBuildSystemdShowCommand("user-1001.slice", ["MemoryHigh"]);'));
    }
}
