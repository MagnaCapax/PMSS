<?php
/** Verify fio text-option container refusals and legacy text conversions without probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class StorageBenchmarkTextInputSafetyTest extends TestCase
{
    public function testContainersCannotReachQuotingAllocationOrExecution(): void
    {
        $script = $this->fixture().<<<'PHP'
$stream = pmssTestingMemoryStreamCreate();
$closed = pmssTestingClosedMemoryStreamCreate();
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
$rows = [];
try {
    foreach (['name', 'rw', 'bs', 'bssplit'] as $key) {
        // Arrays, non-convertible objects and both live and closed streams are unusable text.
        foreach ([[], [1], ['fixture' => 'read'], new \stdClass(), $stream, $closed] as $value) {
            $GLOBALS['events'] = [];
            $rows[] = [fioRun('/fixture/data', 4096, 1, array_replace($job, [$key => $value])), $GLOBALS['events']];
        }
    }
    $streamStillOpen = is_resource($stream);
} finally {
    restore_error_handler();
    fclose($stream);
}
echo json_encode([$rows, $streamStillOpen, is_resource($closed)]);
PHP;
        $this->assertSame([array_fill(0, 24, [['ok' => false, 'error' => 'fio failed'], []]), true, false],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testScalarsKeepQuotedCommandBytesResultAndCleanup(): void
    {
        $values = ['fixture', '', "a'b", " spaced \t", 0, 12, 1.5, false, true];
        $script = $this->fixture().'$values = '.var_export($values, true).';'.<<<'PHP'
$rows = [];
$values[] = pmssTestingStringableValue('fixture');
foreach (['name', 'rw', 'bs', 'bssplit'] as $key) {
    foreach ($values as $value) {
        $GLOBALS['events'] = [];
        $rows[] = [fioRun('/fixture/data', 4096, 1, array_replace($job, [$key => $value])), $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (['name', 'rw', 'bs', 'bssplit'] as $key) {
            foreach (["'fixture'", "''", "'a'\\''b'", "' spaced \t'", "'0'", "'12'", "'1.5'", "''", "'1'", "'fixture'"] as $quoted) {
                $options = array_replace(['name' => "'fixture'", 'rw' => "'read'", 'bs' => "'4k'", 'bssplit' => "'4k/100'"], [$key => $quoted]);
                $expected[] = $this->expected($options);
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testTextQuotingThrowablesKeepIdentityAndCleanup(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
$value = pmssTestingStringableValue('fixture');
foreach (['name', 'rw', 'bs', 'bssplit'] as $key) {
    foreach ([new \RuntimeException('quoting fault'), new \Error('quoting fault')] as $failure) {
        $GLOBALS['failure'] = $failure;
        $GLOBALS['events'] = [];
        $same = false;
        try { fioRun('/fixture/data', 4096, 1, array_replace($job, [$key => $value])); }
        catch (\Throwable $caught) { $same = $caught === $failure; }
        $rows[] = [$same, $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([1, 3, 4, 5] as $quotes) {
            foreach ([0, 1] as $_) $expected[] = [true, array_merge(['allocate'], array_fill(0, $quotes, 'quote'), ['unlink'])];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testMissingAndNullOptionalTextOptionsKeepOmission(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([[], ['bs' => null], ['bssplit' => null], ['bs' => null, 'bssplit' => null]] as $options) {
    $GLOBALS['events'] = [];
    unset($job['bs'], $job['bssplit']);
    $rows[] = [fioRun('/fixture/data', 4096, 1, array_replace($job, $options)), $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 4, $this->expected(['name' => "'fixture'", 'rw' => "'read'"])),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Pin the complete command and successful payload independently of fio's argument casts. */
    private function expected(array $options): array
    {
        $command = "fio --output-format=json --output '/fixture/fio.json' --name=".$options['name']
            ." --filename='/fixture/data' --size=4096 --time_based=1 --runtime=1 --rw=".$options['rw']
            .' --ioengine=libaio --iodepth=1 --numjobs=1 --direct=1 --group_reporting=1';
        foreach (['bs', 'bssplit'] as $key) if (isset($options[$key])) $command .= ' --'.$key.'='.$options[$key];
        return [['ok' => true, 'result' => ['read_bw_MBps' => 0, 'write_bw_MBps' => 0,
            'read_iops' => 2, 'write_iops' => 0, 'read_p95_ms' => 0, 'write_p95_ms' => 0,
            'raw' => ['jobs' => [['read' => ['iops' => 2]]]]]],
            array_merge(['allocate'], array_fill(0, count($options) + 2, 'quote'),
                [['execute', $command, true], 'read', 'unlink'])];
    }

    /** Intercept scripts/lib/storageBenchmark/fio.php boundaries; no file or process is acquired. */
    private function fixture(): string
    {
        $script = 'namespace BenchmarkTextInputFixture; require '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function escapeshellarg($value) {
    $GLOBALS['events'][] = 'quote';
    // Inject at the quoting boundary: PHP 7.3 cannot throw from __toString() itself.
    if (is_object($value) && isset($GLOBALS['failure'])) throw $GLOBALS['failure'];
    return \escapeshellarg($value);
}
function pmssCreatePrivateTempFile($prefix) { $GLOBALS['events'][] = 'allocate'; return '/fixture/fio.json'; }
function runCommand($command, $verbose) { $GLOBALS['events'][] = ['execute', $command, $verbose]; return 0; }
function file_get_contents($path) { $GLOBALS['events'][] = 'read'; return '{"jobs":[{"read":{"iops":2}}]}'; }
function unlink($path) { $GLOBALS['events'][] = 'unlink'; return true; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkTextInputFixture', ['storageBenchmark/fio.php']);
        return $script.<<<'PHP'
$job = ['name' => 'fixture', 'rw' => 'read', 'bs' => '4k', 'bssplit' => '4k/100',
    'iodepth' => 1, 'numjobs' => 1, 'direct' => 1];
PHP;
    }
}
