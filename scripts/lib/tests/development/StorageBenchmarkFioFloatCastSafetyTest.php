<?php
/** Verify native float-to-integer fio option bounds without file or process acquisition. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/StorageBenchmarkFioTestCase.php';

class StorageBenchmarkFioFloatCastSafetyTest extends StorageBenchmarkFioTestCase
{
    private const OPTIONS = ['runtime', 'iodepth', 'numjobs', 'direct', 'rwmixread'];

    public function testOutOfRangeNativeFloatsFailBeforeAnySideEffect(): void
    {
        $upper = -(float) PHP_INT_MIN;
        $cases = array_column(iterator_to_array(\pmssTestingFieldMutations([], self::OPTIONS,
            [$upper, $upper + 4096.0, $upper * 2.0, PHP_FLOAT_MAX,
                (float) PHP_INT_MIN - 4096.0, (float) PHP_INT_MIN * 2.0, -PHP_FLOAT_MAX])), 1);
        $this->assertSame(array_fill(0, count($cases), [['ok' => false, 'error' => 'fio failed'], []]),
            $this->observe($cases));
    }

    public function testRepresentableFloatsKeepTruncationCommandsMetricsAndCleanup(): void
    {
        $floats = []; $integers = [];
        foreach (\pmssTestingFieldMutations([], self::OPTIONS,
            [0.0, -0.0, 0.9, -0.9, 1.0, 1.9, -1.9,
                -(float) PHP_INT_MIN - 4096.0, (float) PHP_INT_MIN]) as [$key, $options]) {
            $value = $options[$key];
            // Duration has an independent positive-work guard, unchanged by float validation.
            if ($key === 'runtime' && (int) $value <= 0) continue;
            $floats[] = $options;
            $integers[] = [$key => (int) $value];
        }
        $expected = $this->observe($integers);
        foreach ($expected as [$result, $events]) {
            $this->assertSame([true, 2, 'allocate', ['read', 'unlink']],
                [$result['ok'], $result['result']['read_iops'], $events[0], array_slice($events, -2)]);
        }
        $this->assertSame($expected, $this->observe($floats));
    }

    public function testIntegerLimitsAndLegacyScalarConversionsRemainAvailable(): void
    {
        $cases = [];
        foreach (self::OPTIONS as $key) {
            // Text conversion remains distinct from native float conversion, including at the limit.
            foreach (\pmssTestingFieldMutations([], [$key],
                [PHP_INT_MAX, (string) PHP_INT_MAX, ' 7 ', '7e0', '7suffix', true, null]) as [, $options]) $cases[] = $options;
            if ($key !== 'runtime') $cases[] = [$key => PHP_INT_MIN];
        }
        foreach ($this->observe($cases) as [$result, $events]) {
            $this->assertSame([true, 'allocate', ['read', 'unlink']],
                [$result['ok'], $events[0], array_slice($events, -2)]);
        }
    }

    /** Intercept scripts/lib/storageBenchmark/fio.php to observe refusals before quoting or allocation. */
    private function observe(array $cases): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssFioFixture('BenchmarkFioFloatCastFixture', <<<'PHP'
function escapeshellarg($value) { $GLOBALS['events'][] = ['quote', $value]; return \escapeshellarg($value); }
PHP
        ).'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $options) {
    $rows[] = fioObserve('/fixture/data', 4096, 3, array_replace($job, $options));
}
echo json_encode($rows);
PHP
        );
    }
}
