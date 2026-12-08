<?php
/** Lock systemd property decoding, command bytes and the pure include boundary. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class SystemdPropertyBoundaryCharacterizationTest extends TestCase
{
    /** Exercise the legacy include so the value locks also characterize the unsplit library. */
    private function properties(string $script): array
    {
        return $this->pmssRunInlinePhpJson('require '.var_export(dirname(__DIR__, 2).'/systemdSliceProperties.php', true).';'.$script);
    }

    public function testCounterDefaultsShareTheSuccessPathWithoutMaskingOverflow(): void
    {
        $actual = $this->properties(<<<'PHP'
$results = [];
foreach ([[], ['X' => '007'], ['X' => null], ['X' => '-1'], ['X' => true], ['X' => 1.0],
    ['X' => '9999999999999999999999999999'], ['X' => ' 7 '], ['X' => []]] as $props) {
    $results[] = pmssMapSystemdIntProperties($props, ['X' => 'first', 'Y' => 'second'], ['X' => 9, 'Y' => 4]);
}
echo json_encode($results);
PHP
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
        $actual = $this->properties(<<<'PHP'
$quotas = [];
foreach (['250% trailing', '', 'infinity', '0%', "250%\0", []] as $quota) {
    $quotas[] = pmssSystemdCpuQuotaPercent(['CPUQuota' => $quota, 'CPUQuotaPerSecUSec' => '1s', 'CPUQuotaPeriodUSec' => '5s']);
}
$trailing = array_map('pmssSystemdPropertyTrailingInt', ['8:0 1024', '0', '-12', 'infinity 12', '1000000000000000', "12\0"]);
echo json_encode([$quotas, $trailing, pmssSystemdTimeSpanUsec('1s 500ms'), gettype(pmssSystemdTimeSpanUsec('1s'))]);
PHP
        );
        $this->assertSame([[250, 100, 100, null, null, null], [1024, null, 12, null, null, null], 1500000, 'double'], $actual);
    }

    public function testPureIncludeExportsAllDecodersWithoutAccountOrRuntimeBootstrap(): void
    {
        $module = dirname(__DIR__, 2).'/runtime/systemdProperties.php';
        $script = 'require '.var_export($module, true).';';
        $script .= <<<'PHP'
echo json_encode([
    array_map('function_exists', ['pmssParseSystemdPropertyOutput', 'pmssBuildSystemdShowCommand',
        'pmssMapSystemdIntProperties', 'pmssSystemdPropertyTrailingInt', 'pmssSystemdTimeSpanUsec', 'pmssSystemdCpuQuotaPercent']),
    function_exists('pmssReadSystemdProperties'), function_exists('pmssUserAccountLookup'), defined('PMSS_RUNTIME_DIR_DEFAULT'),
    pmssParseSystemdPropertyOutput(['CPUQuota'], 'CPUQuota=150%'),
    pmssMapSystemdIntProperties(['TasksCurrent' => '4'], ['TasksCurrent' => 'tasks']),
    pmssSystemdCpuQuotaPercent(['CPUQuotaPerSecUSec' => '1500ms']),
]);
PHP;
        $this->assertSame([[true, true, true, true, true, true], false, false, false,
            ['CPUQuota' => '150%'], ['tasks' => 4], 150], $this->pmssRunInlinePhpJson($script));
    }

    public function testLighttpdPlannerLoadsItsQuotaDecoderDirectly(): void
    {
        $module = dirname(__DIR__, 2).'/lighttpd/resourcePlan.php';
        $script = 'require '.var_export($module, true).';';
        $script .= <<<'PHP'
echo json_encode([
    pmssExtractCpuQuotaPercent(['CPUQuotaPerSecUSec' => '2500ms'], ['cpuQuotaPercent' => 500]),
    pmssExtractCpuQuotaPercent(['CPUQuota' => '85%'], ['cpuQuotaPercent' => 300]),
    function_exists('pmssReadSystemdProperties'), function_exists('pmssUserAccountLookup'),
]);
PHP;
        $this->assertSame([250, 300, false, false], $this->pmssRunInlinePhpJson($script));
    }

    public function testCgroupPlannerLoadsQueryConstructionWithoutAccountAcquisition(): void
    {
        $script = 'require '.var_export(dirname(__DIR__, 2).'/cgroup/plan.php', true).';';
        $script .= <<<'PHP'
echo json_encode([function_exists('PMSS\\Cgroup\\pmssCgroupCliFinishPlan'),
    function_exists('pmssReadSystemdProperties'), function_exists('pmssUserAccountLookup'),
    pmssBuildSystemdShowCommand('user-1001.slice', ['MemoryHigh'])]);
PHP;
        $this->assertSame([true, false, false, "systemctl show 'user-1001.slice' -p 'MemoryHigh' 2>/dev/null"],
            $this->pmssRunInlinePhpJson($script));
    }
}
