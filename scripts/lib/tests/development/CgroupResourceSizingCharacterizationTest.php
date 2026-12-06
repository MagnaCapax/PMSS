<?php
/** Lock pure resource sizing, the inherited Manager API and the absence of CLI dependencies. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CgroupTestCase.php';

class CgroupResourceSizingCharacterizationTest extends TestCase
{
    /** scripts/lib/cgroup/Manager.php and ResourceSizing.php must emit the same ordered properties. */
    public function testPropertyBytesTypesAndOrder(): void
    {
        $sizers = [new \PMSS\Cgroup\ResourceSizing(), new \PMSS\Cgroup\Manager(new \PMSS\Testing\CgroupSystemStub())];
        foreach ([
            [[], 0, []],
            [['memory-high' => null, 'memory-max' => null], 16000, []],
            [['tasks-max' => 0, 'io-weight' => -5, 'cpu-weight' => '007'], 0,
                ['CPUWeight' => 7, 'IOWeight' => -5, 'TasksMax' => 0]],
            [['memory-high' => 0], 0,
                ['MemoryHigh' => '250M', 'MemoryMax' => '312M', 'CPUWeight' => 126, 'IOWeight' => 126]],
            [['memory-high' => 400], 16000,
                ['MemoryHigh' => '400M', 'MemoryMax' => '500M', 'CPUWeight' => 160, 'IOWeight' => 160]],
            [['memory-high' => 1024], 16000,
                ['MemoryHigh' => '1024M', 'MemoryMax' => '1280M', 'CPUWeight' => 256, 'IOWeight' => 200]],
            [['memory-max' => 3000], 16000,
                ['MemoryHigh' => '1600M', 'MemoryMax' => '3000M', 'CPUWeight' => 320, 'IOWeight' => 200]],
            [['memory-high' => 8192, 'memory-max' => 900000], 10000,
                ['MemoryHigh' => '8192M', 'MemoryMax' => '9500M', 'CPUWeight' => 724, 'IOWeight' => 200]],
            [['memory-high' => 1024, 'memory-max' => 1], 10000,
                ['MemoryHigh' => '1024M', 'MemoryMax' => '1024M', 'CPUWeight' => 256, 'IOWeight' => 200]],
            [['memory-high' => 16000], 1024,
                ['MemoryHigh' => '16000M', 'MemoryMax' => '16000M', 'CPUWeight' => 1000, 'IOWeight' => 200]],
            [['memory-high' => 400, 'cpu-weight' => null, 'io-weight' => 0, 'tasks-max' => 0], 16000,
                ['MemoryHigh' => '400M', 'MemoryMax' => '500M', 'CPUWeight' => 160, 'IOWeight' => 0, 'TasksMax' => 0]],
            [['memory-high' => 400, 'cpu-weight' => 0, 'io-weight' => 999, 'tasks-max' => -1, 'cpu-quota-percent' => 85], 16000,
                ['MemoryHigh' => '400M', 'MemoryMax' => '500M', 'CPUWeight' => 0, 'IOWeight' => 999, 'TasksMax' => -1, 'CPUQuota' => '85%']],
        ] as [$options, $memory, $expected]) {
            foreach ($sizers as $sizer) $this->assertSame($expected, $sizer->computeSetProps($options, $memory));
        }
    }

    /** The public calculator retains loose casts; CLI validation remains a separate earlier stage. */
    public function testCpuQuotaSentinelsAndLegacyCasts(): void
    {
        $sizer = new \PMSS\Cgroup\ResourceSizing();
        foreach ([null, -1, '-1', -1.5] as $quota) {
            $this->assertSame([], $sizer->computeSetProps(['cpu-quota-percent' => $quota], 0));
        }
        foreach ([0, '0', false, '', 'not-numeric', 'infinity', 'INFINITY', 0.5] as $quota) {
            $this->assertSame(['CPUQuota' => ''], $sizer->computeSetProps(['cpu-quota-percent' => $quota], 0));
        }
        foreach ([[1, '1%'], [true, '1%'], ['050', '50%'], [1.5, '1%'], ['infinity ', '']] as [$quota, $expected]) {
            $this->assertSame(['CPUQuota' => $expected], $sizer->computeSetProps(['cpu-quota-percent' => $quota], 0));
        }
    }

    public function testWeightCurveAndClamps(): void
    {
        foreach ([[-1, 10], [0, 10], [1, 10], [4, 16], [250, 126], [400, 160], [625, 200],
            [1024, 256], [15625, 1000], [PHP_INT_MAX, 1000]] as [$memory, $expected]) {
            $this->assertSame($expected, \PMSS\Cgroup\ResourceSizing::calculateWeightFromMemory($memory));
            $this->assertSame($expected, \PMSS\Cgroup\Manager::calculateWeightFromMemory($memory));
        }
    }

    public function testMemoryFloorsCapsAndReturnSchema(): void
    {
        foreach ([[null, null, 0, 250, 312], [null, null, -1, 250, 312], [null, null, 16000, 1600, 2000],
            [250, 99999, 0, 250, 2298], [250, 1, 4096, 250, 250], [8192, null, 10000, 8192, 9500],
            [16000, null, 1024, 16000, 16000], [100, 10000, 4096, 250, 2298]] as [$high, $max, $system, $expectedHigh, $expectedMax]) {
            $expected = ['memoryHighMiB' => $expectedHigh, 'memoryMaxMiB' => $expectedMax,
                'MemoryHigh' => $expectedHigh.'M', 'MemoryMax' => $expectedMax.'M'];
            $this->assertSame($expected, \PMSS\Cgroup\ResourceSizing::computeMemoryProperties($high, $max, $system));
            $this->assertSame($expected, \PMSS\Cgroup\Manager::computeMemoryProperties($high, $max, $system));
        }
    }

    public function testSizingLoadsWithoutCliPolicyOrHostOperations(): void
    {
        // Isolate includes from the test runner's already-loaded Manager and policy helpers.
        $this->assertSame(['CPUWeight' => 50], $this->pmssRunInlinePhpRequireJson(
            $this->pmssRepoPath('scripts/lib/cgroup/ResourceSizing.php'),
            <<<'PHP'
if (count(get_included_files()) !== 1 || class_exists(\PMSS\Cgroup\Manager::class, false)
    || function_exists('pmssCgroupPolicyLoad')) exit(1);
echo json_encode((new \PMSS\Cgroup\ResourceSizing())->computeSetProps(['cpu-weight' => 50], 0));
PHP
        ));
    }
}
