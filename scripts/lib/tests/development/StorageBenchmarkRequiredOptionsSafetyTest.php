<?php
/** Verify mandatory fio job keys before allocation, quoting or command execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/StorageBenchmarkFioTestCase.php';

class StorageBenchmarkRequiredOptionsSafetyTest extends StorageBenchmarkFioTestCase
{
    public function testEveryMissingKeyCombinationFailsBeforeSideEffects(): void
    {
        $this->assertSame(array_fill(0, 32, [['ok' => false, 'error' => 'fio failed'], []]),
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$keys = ['name', 'rw', 'iodepth', 'numjobs', 'direct'];
// Convert undefined-key warnings to failures, even on the PHP 7.3 baseline.
\PMSS\Testing\ProcessFixture\warningsThrow();
try {
    for ($mask = 1; $mask < (1 << count($keys)); ++$mask) {
        $incomplete = $job;
        foreach ($keys as $index => $key) if ($mask & (1 << $index)) unset($incomplete[$key]);
        $rows[] = fioObserve('/fixture/data', 4096, 3, $incomplete);
    }
    $rows[] = fioObserve('/fixture/data', 4096, 3, []);
} finally {
    restore_error_handler();
}
PHP)));
    }

    public function testPresentNullAndFalseValuesKeepTheirLegacyConversions(): void
    {
        $expected = [];
        foreach (\pmssTestingFieldMutations(['name' => "'fixture'", 'rw' => "'read'", 'iodepth' => 1,
            'numjobs' => 1, 'direct' => 1], ['name', 'rw', 'iodepth', 'numjobs', 'direct'],
            [null, false, 0, '']) as [$key, $options]) {
            $options[$key] = in_array($key, ['name', 'rw'], true) ? ($options[$key] === 0 ? "'0'" : "''") : 0;
            $expected[] = $this->expected($options);
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (\pmssTestingFieldMutations($job, ['name', 'rw', 'iodepth', 'numjobs', 'direct'],
    [null, false, 0, '']) as [, $options]) {
    $rows[] = fioObserve('/fixture/data', 4096, 3, $options);
}
PHP)));
    }

    public function testCompleteJobsKeepOptionalDefaultsAndExplicitOptions(): void
    {
        $options = ['name' => "'fixture'", 'rw' => "'read'", 'iodepth' => 1, 'numjobs' => 1, 'direct' => 1];
        $this->assertSame([$this->expected($options), $this->expected($options),
            $this->expected($options, 7, " --bs='4k' --bssplit='4k/100' --rwmixread=95 --readonly")],
            $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[], ['runtime' => null, 'bs' => null, 'bssplit' => null, 'rwmixread' => null, 'readonly' => null],
    ['runtime' => 7, 'bs' => '4k', 'bssplit' => '4k/100', 'rwmixread' => 95, 'readonly' => true]] as $options) {
    $rows[] = fioObserve('/fixture/data', 4096, 3, array_replace($job, $options));
}
PHP)));
    }

    /** Pin command bytes, measurement shape and the allocation-to-cleanup sequence. */
    private function expected(array $options, int $runtime = 3, string $suffix = ''): array
    {
        $command = "fio --output-format=json --output '/fixture/fio.json' --name=".$options['name']
            ." --filename='/fixture/data' --size=4096 --time_based=1 --runtime=".$runtime.' --rw='.$options['rw']
            .' --ioengine=libaio --iodepth='.$options['iodepth'].' --numjobs='.$options['numjobs']
            .' --direct='.$options['direct'].' --group_reporting=1'.$suffix;
        return $this->pmssFioSuccess(['allocate', ['execute', $command, true], 'read', 'unlink']);
    }

    /** Intercept scripts/lib/storageBenchmark/fio.php without touching files or launching fio. */
    private function fixture(): string
    {
        return $this->pmssFioFixture('BenchmarkRequiredOptionsFixture', <<<'PHP'
// Keep PHP 7.3 null-to-empty quoting observable without newer-runtime deprecations.
function escapeshellarg($value) { return \escapeshellarg((string) $value); }
PHP
        );
    }
}
