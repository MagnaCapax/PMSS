<?php
/** Verify raw cgroup policy and kernel-weight text refusals without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/inputFixture.php';
require_once __DIR__.'/../../cgroup/ioPolicy.php';
require_once __DIR__.'/../../cgroup/bfqPolicy.php';

class CgroupPolicyTextInputSafetyTest extends TestCase
{
    public function testNulKernelWeightsRemainUnreadableBeforeNormalization(): void
    {
        // Concatenation keeps digit-adjacent NUL bytes out of PHP's octal escape syntax.
        foreach (["\0", "\0".'250', "250\0", '2'."\0".'50', " \0".'250'."\0\n", "250\n\0"] as $raw) {
            $this->assertSame(null, \pmssBfqKernelWeightParse($raw));
        }
    }

    public function testValidKernelWeightsKeepWhitespaceLeadingZeroesAndBounds(): void
    {
        // Native read failures and non-text values remain unavailable alongside range failures.
        foreach ([[" \t1\r\n", 1], ['0250', 250], ["1000\n", 1000],
            ['0', null], ['1001', null], ['250 extra', null], ['', null],
            [null, null], [250, null], [[], null], [new \stdClass(), null]] as [$raw, $expected]) {
            $this->assertSame($expected, \pmssBfqKernelWeightParse($raw));
        }
    }

    public function testCorruptPolicyFieldsCannotHideNulsOrSuppressValidSiblings(): void
    {
        $source = ['ioWeight' => '200', 'readBw' => '5M', 'writeBw' => '10M',
            'readIops' => 12, 'writeIops' => 42];
        $pairs = ['IODeviceWeight=/dev/fixtur01 200', 'IOReadBandwidthMax=/dev/fixtur01 5M',
            'IOWriteBandwidthMax=/dev/fixtur01 10M', 'IOReadIOPSMax=/dev/fixtur01 12',
            'IOWriteIOPSMax=/dev/fixtur01 42'];
        foreach (array_keys($source) as $index => $key) {
            $valid = (string) $source[$key];
            foreach (\pmssTestingFieldMutations($source, [$key], ["\0".$valid, $valid."\0", " \0".$valid."\0\n",
                substr($valid, 0, 1)."\0".substr($valid, 1), "\0", $valid."\n\0"]) as [, $input]) {
                foreach ([false, true] as $numeric) {
                    $this->assertSame(null, \pmssCgroupPolicyPositiveValue($input, $key, $numeric));
                }
                $expected = $pairs;
                unset($expected[$index]);
                // Raw corruption uses the invalid-value omission, independently of whitespace reporting.
                foreach ([false, true] as $rejectWhitespace) {
                    $skipped = ['stale'];
                    $this->assertSame(array_values($expected),
                        \pmssCgroupPolicyIoPairs($input, '/dev/fixtur01', true, $rejectWhitespace, $skipped));
                    $this->assertSame([], $skipped);
                }
            }
        }
    }

    public function testScalarPolicyValuesKeepNumericAndTextContracts(): void
    {
        // Bandwidth text deliberately keeps scalar conversion and its separate whitespace policy.
        foreach ([[" \t5M\r\n", '5M'], [0, '0'], [true, '1'], [false, null],
            [1.5, '1.5'], [' 10 M ', '10 M'], ['', null], [null, null], [[], null]] as [$raw, $expected]) {
            $this->assertSame($expected, \pmssCgroupPolicyPositiveValue(['key' => $raw], 'key', false));
        }
        foreach ([[' 200', '200'], ['001', '1'], [12, '12'], [1.5, '1'],
            [0, null], [-1, null], ['5M', null], [null, null], [[], null]] as [$raw, $expected]) {
            $this->assertSame($expected, \pmssCgroupPolicyPositiveValue(['key' => $raw], 'key', true));
        }
        $skipped = [];
        $this->assertSame(['IOReadBandwidthMax=/dev/fixtur01 5M', 'IOWriteIOPSMax=/dev/fixtur01 42'],
            \pmssCgroupPolicyIoPairs(['readBw' => " 5M\n", 'writeBw' => '10 M', 'writeIops' => 42],
                '/dev/fixtur01', false, true, $skipped));
        $this->assertSame(['writeBw'], $skipped);
    }
}
