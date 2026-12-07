<?php
/** Lock shared cgroup policy projections and legacy include availability. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../cgroup/policy.php';

class CgroupPolicyCharacterizationTest extends TestCase
{
    public function testIoProjectionKeepsOrderTypesAndWhitespacePolicy(): void
    {
        $source = ['writeIops' => '42', 'readBw' => ' 5M ', 'ioWeight' => '200',
            'writeBw' => ' 10 M ', 'readIops' => 12];
        $expected = ['IODeviceWeight=/dev/fixtur01 200', 'IOReadBandwidthMax=/dev/fixtur01 5M',
            'IOWriteBandwidthMax=/dev/fixtur01 10 M', 'IOReadIOPSMax=/dev/fixtur01 12',
            'IOWriteIOPSMax=/dev/fixtur01 42'];
        $skipped = ['stale'];
        $this->assertSame($expected, \pmssCgroupPolicyIoPairs($source, '/dev/fixtur01', true, false, $skipped));
        $this->assertSame([], $skipped);
        unset($expected[0], $expected[2]);
        $this->assertSame(array_values($expected), \pmssCgroupPolicyIoPairs($source, '/dev/fixtur01', false, true, $skipped));
        $this->assertSame(['writeBw'], $skipped);
    }

    public function testMalformedValuesRetainNumericAndTextDistinctions(): void
    {
        foreach ([null, [], new \stdClass(), '', ' ', 0, -1, 'invalid'] as $value) {
            $this->assertSame(null, \pmssCgroupPolicyPositiveIntSetting($value));
            $this->assertSame(null, \pmssCgroupPolicyPositiveValue(['key' => $value], 'key', true));
        }
        // Bandwidth text deliberately retains scalar coercion; numeric settings do not parse units.
        foreach ([[0, '0'], [false, null], [true, '1'], [' 1M ', '1M'], [[], null]] as [$raw, $expected]) {
            $this->assertSame($expected, \pmssCgroupPolicyPositiveValue(['key' => $raw], 'key', false));
        }
        $this->assertSame([], \pmssCgroupPolicyIoPairs(['ioWeight' => [], 'readBw' => new \stdClass()], '/dev/fixtur01'));
    }

    public function testDerivedCapsKeepFloorCeilingAndMissingMetadataResults(): void
    {
        $policy = ['cgroup' => ['assignMax' => ['iops' => 2]], 'serviceTypes' => ['fixture' => ['resourceIOPSReadMax' => 900]]];
        $cases = [
            [[], null, 100, 'ssd', 500],
            [[], 10000.0, 100, 'ssd', 500],
            [['resourceIOPSReadMax' => 100], null, 100, 'ssd', 100],
            [['resourceIOPSReadMax' => 900], null, 100, 'ssd', 500],
            [['resourceIOPSReadMax' => 900], 10000.0, 0, 'ssd', 500],
            [['resourceIOPSReadMax' => 900], 10000.0, 1000, 'ssd', 900],
            [['resourceIOPSReadMax' => 900], 3000.0, 1000, 'ssd', 600],
            [['serviceType' => 'fixture'], 3000.0, 1000, 'ssd', 600],
            [['serviceType' => ['resourceIOPSReadMax' => 700]], 10000.0, 1000, 'ssd', 700],
            [['resourceIOPSReadMax' => 900], -1.0, 100, null, 200],
            [['IOReadIOPS' => ''], 1000.0, 100, 'ssd', null],
            [['IOReadIOPS' => false], 1000.0, 100, 'ssd', null],
            [['IOReadIOPS' => []], 1000.0, 100, 'ssd', 500],
        ];
        foreach ($cases as [$source, $host, $weightSum, $class, $expected]) {
            $this->assertSame($expected, \pmssCgroupPolicyDerivedReadIopsCap($source, $policy, $host, $weightSum, 2, $class));
        }
        $this->assertSame(null, \pmssCgroupPolicyDerivedReadIopsCap([], $policy, 1000.0, 100, 0, 'ssd'));
        $this->assertSame(null, \pmssCgroupPolicyDerivedReadIopsCap([], $policy, 1000.0, 100, 2, 'ssd', false));
    }

    public function testBfqFacadeKeepsDefaultsBonusAndKernelBounds(): void
    {
        foreach ([[-1, 1], [0, 1], [32768, 125], [131072, 250]] as [$memory, $weight]) {
            $this->assertSame($weight, \pmssBfqFormulaWeight($memory));
        }
        foreach ([[-1, 0], [0, 0], [300, 300], [301, 0], ['100', 0], [[], 0]] as [$raw, $expected]) {
            $this->assertSame($expected, \pmssUserBonusPercentFromConfig(['bonusPercent' => $raw]));
        }
        foreach ([['1', 1], [" 1000\n", 1000], ['0', null], ['1001', null], ['bad', null], [[], null]] as [$raw, $expected]) {
            $this->assertSame($expected, \pmssBfqKernelWeightParse($raw));
        }
        $this->assertSame(1000, \pmssBfqUserWeight(['ramMiB' => 131072, 'bonusPercent' => 300]));
        $this->assertSame(400, \pmssBfqUserWeight(['IOWeight' => 200, 'bonusPercent' => 100]));
    }

    public function testPureIoPolicyLoadsWithoutReadCapOrHostDevicePolicy(): void
    {
        $script = 'require '.var_export($this->pmssRepoPath('scripts/lib/cgroup/ioPolicy.php'), true).';';
        $script .= <<<'PHP'
echo json_encode([pmssCgroupPolicyIoPairs(['readIops' => 17], '/dev/fixtur01'),
    function_exists('pmssCgroupPolicyDerivedReadIopsCap'), function_exists('pmssCgroupPolicyMountBfqActive')]);
PHP;
        $this->assertSame([['IOReadIOPSMax=/dev/fixtur01 17'], false, false], $this->pmssRunInlinePhpJson($script));
    }
}
