<?php
/** Verify slice-health input boundaries in scripts/lib/user/userCgroupSliceHealth.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/user/userCgroupSliceHealth.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';

class UserCgroupSliceHealthInputSafetyTest extends TestCase
{
    public function testNonTextPropertiesRemainUnreadableWithoutConversions(): void
    {
        // Warnings and string hooks must not escape the unavailable observation path.
        set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
        try {
            $observed = \pmssTestingTextContainerCapture('1048576', function ($containers): bool {
                foreach (array_merge([null, false, true, 0, 1048576, 1048576.0, INF, NAN], array_values($containers)) as $raw) {
                    $this->assertSame($this->unreadablePlan(), \pmssUserCgroupSliceMemoryRefreshPlan(
                        'fixtur01', ['ramMiB' => 1024], ['MemoryMax' => $raw], 16384
                    ));
                }
                return true;
            });
        } finally {
            restore_error_handler();
        }
        $this->assertSame([true, true, false, 0, 0, 0], $observed);
    }

    public function testCorruptAndUnavailableTextKeepsTheUnreadablePlan(): void
    {
        foreach (array_merge(['', 'infinity', '[not set]', 'bad', '0'],
            iterator_to_array(\pmssTestingNulInsertions('1048576'))) as $raw) {
            $this->assertSame($this->unreadablePlan(), \pmssUserCgroupSliceMemoryRefreshPlan(
                'fixtur01', ['ramMiB' => 1024], ['MemoryMax' => $raw], 16384
            ));
        }
        $this->assertSame($this->unreadablePlan(), \pmssUserCgroupSliceMemoryRefreshPlan(
            'fixtur01', ['ramMiB' => 1024], [], 16384
        ));
    }

    public function testNativeTextKeepsComparisonWhitespaceAndDeviceQualifiedValues(): void
    {
        $expected = 1280 * 1048576;
        foreach ([['1048576', 1048576], [" \t1048576\r\n", 1048576],
            ['0001048576', 1048576], ['/dev/fixture 1048576', 1048576],
            [(string) $expected, $expected], [(string) ($expected + 1), $expected + 1]] as [$raw, $current]) {
            $this->assertSame([
                'needed' => $current < $expected,
                'reason' => $current < $expected ? 'memory_max_below_plan' : 'memory_max_at_or_above_plan',
                'expectedMemoryMaxBytes' => $expected, 'currentMemoryMaxBytes' => $current,
            ], \pmssUserCgroupSliceMemoryRefreshPlan('fixtur01', ['ramMiB' => 1024], ['MemoryMax' => $raw], 16384));
        }
    }

    public function testUnrepresentableStoredAndDerivedBytesKeepMissingBaselineResult(): void
    {
        $limit = intdiv(PHP_INT_MAX, 1048576);
        // A zero host size retains the sizing helper's uncapped burst allowance.
        foreach ([$limit - 1, $limit, $limit + 1, PHP_INT_MAX, (string) PHP_INT_MAX] as $ramMiB) {
            $this->assertSame(0, \pmssUserCgroupSliceExpectedMemoryMaxBytes(['ramMiB' => $ramMiB], 0));
            $this->assertSame([
                'needed' => false, 'reason' => 'missing_ram_baseline',
                'expectedMemoryMaxBytes' => 0, 'currentMemoryMaxBytes' => null,
            ], \pmssUserCgroupSliceMemoryRefreshPlan('fixtur01', ['ramMiB' => $ramMiB], ['MemoryMax' => '1048576'], 0));
        }
    }

    public function testRepresentableByteBoundariesKeepExactIntegerProducts(): void
    {
        $limit = intdiv(PHP_INT_MAX, 1048576);
        foreach ([$limit - 1, $limit] as $ramMiB) {
            // A host cap below MemoryHigh keeps the established MemoryHigh floor.
            $this->assertSame($ramMiB * 1048576,
                \pmssUserCgroupSliceExpectedMemoryMaxBytes(['ramMiB' => $ramMiB], $ramMiB));
        }
        foreach ([[1024, 16384, 1280], [900, 1024, 972], [1, 16384, 312],
            [8192, 32768, 10240], [1024, 0, 1280]] as [$ramMiB, $totalMiB, $maxMiB]) {
            $this->assertSame($maxMiB * 1048576,
                \pmssUserCgroupSliceExpectedMemoryMaxBytes(['ramMiB' => $ramMiB], $totalMiB));
        }
    }

    /** Retain the full unavailable result, including the canonical expected byte count. */
    private function unreadablePlan(): array
    {
        return ['needed' => false, 'reason' => 'memory_max_unset_or_unreadable',
            'expectedMemoryMaxBytes' => 1280 * 1048576, 'currentMemoryMaxBytes' => null];
    }
}
