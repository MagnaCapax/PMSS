<?php
/** Verify fio text-option container refusals and legacy text conversions without probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/StorageBenchmarkFioTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class StorageBenchmarkTextInputSafetyTest extends StorageBenchmarkFioTestCase
{
    /** Keep field order shared by the child mutations and independent command expectations. */
    private const TEXT_FIELDS = ['name', 'rw', 'bs', 'bssplit'];

    public function testContainersCannotReachQuotingAllocationOrExecution(): void
    {
        $this->assertSame([array_fill(0, 24, [['ok' => false, 'error' => 'fio failed'], []]), true, false],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$stream = pmssTestingMemoryStreamCreate();
$closed = pmssTestingClosedMemoryStreamCreate();
\PMSS\Testing\ProcessFixture\warningsThrow();
$rows = [];
try {
    // Arrays, non-convertible objects and both live and closed streams are unusable text.
    foreach (\pmssTestingFieldMutations($job, $fields,
        [[], [1], ['fixture' => 'read'], new \stdClass(), $stream, $closed]) as [, $options]) {
        $rows[] = fioObserve('/fixture/data', 4096, 1, $options);
    }
    $streamStillOpen = is_resource($stream);
} finally {
    restore_error_handler();
    fclose($stream);
}
echo json_encode([$rows, $streamStillOpen, is_resource($closed)]);
PHP));
    }

    public function testScalarsKeepQuotedCommandBytesResultAndCleanup(): void
    {
        $values = ['fixture', '', "a'b", " spaced \t", 0, 12, 1.5, false, true];
        $expected = [];
        foreach (\pmssTestingFieldMutations(['name' => "'fixture'", 'rw' => "'read'", 'bs' => "'4k'", 'bssplit' => "'4k/100'"],
            self::TEXT_FIELDS,
            ["'fixture'", "''", "'a'\\''b'", "' spaced \t'", "'0'", "'12'", "'1.5'", "''", "'1'", "'fixture'"]) as [, $options]) $expected[] = $this->expected($options);
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().'$values = '.var_export($values, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$values[] = pmssTestingStringableValue('fixture');
foreach (\pmssTestingFieldMutations($job, $fields, $values) as [, $options]) {
    $rows[] = fioObserve('/fixture/data', 4096, 1, $options);
}
PHP)));
    }

    public function testTextQuotingThrowablesKeepIdentityAndCleanup(): void
    {
        $expected = [];
        foreach ([1, 3, 4, 5] as $quotes) {
            array_push($expected, ...array_fill(0, 2, [true, array_merge(['allocate'], array_fill(0, $quotes, 'quote'), ['unlink'])]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$value = pmssTestingStringableValue('fixture');
foreach (\pmssTestingFieldMutations($job, $fields, [$value]) as [, $options]) {
    foreach (operationFaultRows(['quote' => 'quoting fault'], __NAMESPACE__.'\\fioRun',
        ['/fixture/data', 4096, 1, $options]) as [, $sameFault, $events]) {
        $rows[] = [$sameFault, $events];
    }
}
PHP)));
    }

    public function testMissingAndNullOptionalTextOptionsKeepOmission(): void
    {
        $this->assertSame(array_fill(0, 4, $this->expected(['name' => "'fixture'", 'rw' => "'read'"])),
            $this->pmssRunInlinePhpJson($this->fixture().\pmssTestingCaseRowsSource(
                [[], ['bs' => null], ['bssplit' => null], ['bs' => null, 'bssplit' => null]], <<<'PHP'
    unset($job['bs'], $job['bssplit']);
    $rows[] = fioObserve('/fixture/data', 4096, 1, array_replace($job, $case));
PHP)));
    }

    /** Pin the complete command and successful payload independently of fio's argument casts. */
    private function expected(array $options): array
    {
        $command = "fio --output-format=json --output '/fixture/fio.json' --name=".$options['name']
            ." --filename='/fixture/data' --size=4096 --time_based=1 --runtime=1 --rw=".$options['rw']
            .' --ioengine=libaio --iodepth=1 --numjobs=1 --direct=1 --group_reporting=1';
        foreach (['bs', 'bssplit'] as $key) if (isset($options[$key])) $command .= ' --'.$key.'='.$options[$key];
        return $this->pmssFioSuccess(array_merge(['allocate'], array_fill(0, count($options) + 2, 'quote'),
            [['execute', $command, true], 'read', 'unlink']));
    }

    /** Intercept scripts/lib/storageBenchmark/fio.php boundaries; no file or process is acquired. */
    private function fixture(): string
    {
        return $this->pmssFioFixture('BenchmarkTextInputFixture',
            <<<'PHP'
use function PMSS\Testing\ProcessFixture\{operationFaultRows, observe};
function escapeshellarg($value) {
    // Inject at the quoting boundary: PHP 7.3 cannot throw from __toString() itself.
    observe('quote', null, is_object($value) ? 'quote' : '');
    return \escapeshellarg($value);
}
PHP,
            ['name' => 'fixture', 'rw' => 'read', 'bs' => '4k', 'bssplit' => '4k/100',
                'iodepth' => 1, 'numjobs' => 1, 'direct' => 1])
            .'$fields = '.var_export(self::TEXT_FIELDS, true).';';
    }
}
