<?php
/** Verify positive fio work bounds before allocation or command execution, with isolated probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/StorageBenchmarkFioTestCase.php';

class StorageBenchmarkFioBoundsSafetyTest extends StorageBenchmarkFioTestCase
{
    public function testNonpositiveSizesCannotAllocateOrLaunchFio(): void
    {
        $cases = [];
        foreach ([0, -1, -4096, -PHP_INT_MAX, PHP_INT_MIN] as $size) {
            foreach ([[], ['runtime' => 7]] as $options) $cases[] = [$size, 3, $options];
        }
        $this->assertSame(array_fill(0, count($cases), [['ok' => false, 'error' => 'fio failed'], []]),
            $this->observe($cases));
    }

    public function testNonpositiveFallbackDurationsCannotAllocateOrLaunchFio(): void
    {
        $cases = [];
        foreach ([0, -1, -3, -PHP_INT_MAX, PHP_INT_MIN] as $runtime) {
            foreach ([[], ['runtime' => null]] as $options) $cases[] = [4096, $runtime, $options];
        }
        $this->assertSame(array_fill(0, count($cases), [['ok' => false, 'error' => 'fio failed'], []]),
            $this->observe($cases));
    }

    public function testOverridesThatCastToNonpositiveDurationsCannotAllocateOrLaunchFio(): void
    {
        $cases = [];
        foreach ([0, -1, PHP_INT_MIN, false, '', 'not-a-number', '0', '-1', ' 0 ',
            0.9, -0.9, '0.9', '-0.9', '-1e1'] as $runtime) {
            $cases[] = [4096, 3, ['runtime' => $runtime]];
        }
        $this->assertSame(array_fill(0, count($cases), [['ok' => false, 'error' => 'fio failed'], []]),
            $this->observe($cases));
    }

    public function testPositiveBoundsKeepCommandsMetricsAndCleanup(): void
    {
        $cases = [[1, 1, []], [4096, 3, ['runtime' => null]], [PHP_INT_MAX, PHP_INT_MAX, []],
            [4096, 3, ['runtime' => ' 7 ']], [4096, 3, ['runtime' => 7.9]],
            [4096, 3, ['runtime' => '7e0']], [4096, 3, ['runtime' => true]],
            [4096, 3, ['runtime' => '7suffix']]];
        $expected = [];
        foreach ([1, 3, PHP_INT_MAX, 7, 7, 7, 1, 7] as $index => $runtime) {
            $expected[] = $this->expectedSuccess($cases[$index][0], $runtime);
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testPositiveOverridesStillReplaceUnusedNonpositiveFallbacks(): void
    {
        $cases = [];
        foreach ([0, -1, -3, -PHP_INT_MAX, PHP_INT_MIN] as $runtime) {
            $cases[] = [4096, $runtime, ['runtime' => 7]];
        }
        $this->assertSame(array_fill(0, count($cases), $this->expectedSuccess(4096, 7)),
            $this->observe($cases));
    }

    /** Pin command bytes and the complete output acquisition/cleanup sequence independently. */
    private function expectedSuccess(int $size, int $runtime): array
    {
        $command = "fio --output-format=json --output '/fixture/fio.json' --name='fixture'"
            ." --filename='/fixture/data' --size={$size} --time_based=1 --runtime={$runtime} --rw='read'"
            .' --ioengine=libaio --iodepth=1 --numjobs=1 --direct=1 --group_reporting=1';
        return $this->pmssFioSuccess(['allocate', ['execute', $command, true], 'read', 'unlink']);
    }

    /** Intercept scripts/lib/storageBenchmark/fio.php without touching files or starting processes. */
    private function observe(array $cases): array
    {
        $script = $this->pmssFioFixture('BenchmarkFioBoundsFixture', <<<'PHP'
function escapeshellarg($value) { $GLOBALS['quotes']++; return \escapeshellarg($value); }
PHP
        );
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$size, $runtime, $options]) {
    $GLOBALS['events'] = []; $GLOBALS['quotes'] = 0;
    $result = fioRun('/fixture/data', $size, $runtime, array_replace($job, $options));
    // Failed bounds must be rejected before shell quoting, as well as before acquisition.
    if (!$result['ok'] && $GLOBALS['quotes'] !== 0) throw new \RuntimeException('unexpected quoting');
    $rows[] = [$result, $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
