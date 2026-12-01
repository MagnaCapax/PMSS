<?php
/** Verify mandatory fio job keys before allocation, quoting or command execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class StorageBenchmarkRequiredOptionsSafetyTest extends TestCase
{
    public function testEveryMissingKeyCombinationFailsBeforeSideEffects(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
$keys = ['name', 'rw', 'iodepth', 'numjobs', 'direct'];
// Convert undefined-key warnings to failures, even on the PHP 7.3 baseline.
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
try {
    for ($mask = 1; $mask < (1 << count($keys)); ++$mask) {
        $incomplete = $job;
        foreach ($keys as $index => $key) if ($mask & (1 << $index)) unset($incomplete[$key]);
        $GLOBALS['events'] = [];
        $rows[] = [fioRun('/fixture/data', 4096, 3, $incomplete), $GLOBALS['events']];
    }
    $GLOBALS['events'] = [];
    $rows[] = [fioRun('/fixture/data', 4096, 3, []), $GLOBALS['events']];
} finally {
    restore_error_handler();
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 32, [['ok' => false, 'error' => 'fio failed'], []]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testPresentNullAndFalseValuesKeepTheirLegacyConversions(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['name', 'rw', 'iodepth', 'numjobs', 'direct'] as $key) {
    foreach ([null, false, 0, ''] as $value) {
        $GLOBALS['events'] = [];
        $rows[] = [fioRun('/fixture/data', 4096, 3, array_replace($job, [$key => $value])), $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (['name', 'rw', 'iodepth', 'numjobs', 'direct'] as $key) {
            foreach ([null, false, 0, ''] as $value) {
                $options = array_replace(['name' => "'fixture'", 'rw' => "'read'", 'iodepth' => 1,
                    'numjobs' => 1, 'direct' => 1], [$key => in_array($key, ['name', 'rw'], true)
                        ? ($value === 0 ? "'0'" : "''") : 0]);
                $expected[] = $this->expected($options);
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testCompleteJobsKeepOptionalDefaultsAndExplicitOptions(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([[], ['runtime' => null, 'bs' => null, 'bssplit' => null, 'rwmixread' => null, 'readonly' => null],
    ['runtime' => 7, 'bs' => '4k', 'bssplit' => '4k/100', 'rwmixread' => 95, 'readonly' => true]] as $options) {
    $GLOBALS['events'] = [];
    $rows[] = [fioRun('/fixture/data', 4096, 3, array_replace($job, $options)), $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $options = ['name' => "'fixture'", 'rw' => "'read'", 'iodepth' => 1, 'numjobs' => 1, 'direct' => 1];
        $this->assertSame([$this->expected($options), $this->expected($options),
            $this->expected($options, 7, " --bs='4k' --bssplit='4k/100' --rwmixread=95 --readonly")],
            $this->pmssRunInlinePhpJson($script));
    }

    /** Pin command bytes, measurement shape and the allocation-to-cleanup sequence. */
    private function expected(array $options, int $runtime = 3, string $suffix = ''): array
    {
        $command = "fio --output-format=json --output '/fixture/fio.json' --name=".$options['name']
            ." --filename='/fixture/data' --size=4096 --time_based=1 --runtime=".$runtime.' --rw='.$options['rw']
            .' --ioengine=libaio --iodepth='.$options['iodepth'].' --numjobs='.$options['numjobs']
            .' --direct='.$options['direct'].' --group_reporting=1'.$suffix;
        return [['ok' => true, 'result' => ['read_bw_MBps' => 0, 'write_bw_MBps' => 0,
            'read_iops' => 2, 'write_iops' => 0, 'read_p95_ms' => 0, 'write_p95_ms' => 0,
            'raw' => ['jobs' => [['read' => ['iops' => 2]]]]]],
            ['allocate', ['execute', $command, true], 'read', 'unlink']];
    }

    /** Intercept scripts/lib/storageBenchmark/fio.php without touching files or launching fio. */
    private function fixture(): string
    {
        $script = <<<'PHP'
namespace BenchmarkRequiredOptionsFixture;
// Keep PHP 7.3 null-to-empty quoting observable without newer-runtime deprecations.
function escapeshellarg($value) { return \escapeshellarg((string) $value); }
function pmssCreatePrivateTempFile($prefix) { $GLOBALS['events'][] = 'allocate'; return '/fixture/fio.json'; }
function runCommand($command, $verbose) { $GLOBALS['events'][] = ['execute', $command, $verbose]; return 0; }
function file_get_contents($path) { $GLOBALS['events'][] = 'read'; return '{"jobs":[{"read":{"iops":2}}]}'; }
function unlink($path) { $GLOBALS['events'][] = 'unlink'; return true; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkRequiredOptionsFixture', ['storageBenchmark/fio.php']);
        return $script.<<<'PHP'
$job = ['name' => 'fixture', 'rw' => 'read', 'iodepth' => 1, 'numjobs' => 1, 'direct' => 1];
PHP;
    }
}
