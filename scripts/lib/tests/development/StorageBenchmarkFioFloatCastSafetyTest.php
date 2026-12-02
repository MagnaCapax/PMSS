<?php
/** Verify native float-to-integer fio option bounds without file or process acquisition. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class StorageBenchmarkFioFloatCastSafetyTest extends TestCase
{
    public function testOutOfRangeNativeFloatsFailBeforeAnySideEffect(): void
    {
        $cases = [];
        $upper = -(float) PHP_INT_MIN;
        foreach (['runtime', 'iodepth', 'numjobs', 'direct', 'rwmixread'] as $key) {
            foreach ([$upper, $upper + 4096.0, $upper * 2.0, PHP_FLOAT_MAX,
                (float) PHP_INT_MIN - 4096.0, (float) PHP_INT_MIN * 2.0, -PHP_FLOAT_MAX] as $value) {
                $cases[] = [$key => $value];
            }
        }
        $this->assertSame(array_fill(0, count($cases), [['ok' => false, 'error' => 'fio failed'], []]),
            $this->observe($cases));
    }

    public function testRepresentableFloatsKeepTruncationCommandsMetricsAndCleanup(): void
    {
        $floats = []; $integers = [];
        foreach (['runtime', 'iodepth', 'numjobs', 'direct', 'rwmixread'] as $key) {
            foreach ([0.0, -0.0, 0.9, -0.9, 1.0, 1.9, -1.9,
                -(float) PHP_INT_MIN - 4096.0, (float) PHP_INT_MIN] as $value) {
                // Duration has an independent positive-work guard, unchanged by float validation.
                if ($key === 'runtime' && (int) $value <= 0) continue;
                $floats[] = [$key => $value];
                $integers[] = [$key => (int) $value];
            }
        }
        $expected = $this->observe($integers);
        foreach ($expected as [$result, $events]) {
            $this->assertTrue($result['ok']);
            $this->assertSame(2, $result['result']['read_iops']);
            $this->assertSame('allocate', $events[0]);
            $this->assertSame(['read', 'unlink'], array_slice($events, -2));
        }
        $this->assertSame($expected, $this->observe($floats));
    }

    public function testIntegerLimitsAndLegacyScalarConversionsRemainAvailable(): void
    {
        $cases = [];
        foreach (['runtime', 'iodepth', 'numjobs', 'direct', 'rwmixread'] as $key) {
            // Text conversion remains distinct from native float conversion, including at the limit.
            foreach ([PHP_INT_MAX, (string) PHP_INT_MAX, ' 7 ', '7e0', '7suffix', true, null] as $value) {
                $cases[] = [$key => $value];
            }
            if ($key !== 'runtime') $cases[] = [$key => PHP_INT_MIN];
        }
        foreach ($this->observe($cases) as [$result, $events]) {
            $this->assertTrue($result['ok']);
            $this->assertSame('allocate', $events[0]);
            $this->assertSame(['read', 'unlink'], array_slice($events, -2));
        }
    }

    /** Intercept scripts/lib/storageBenchmark/fio.php to observe refusals before quoting or allocation. */
    private function observe(array $cases): array
    {
        $script = <<<'PHP'
namespace BenchmarkFioFloatCastFixture;
function escapeshellarg($value) { $GLOBALS['events'][] = ['quote', $value]; return \escapeshellarg($value); }
function pmssCreatePrivateTempFile($prefix) { $GLOBALS['events'][] = 'allocate'; return '/fixture/fio.json'; }
function runCommand($command, $verbose) { $GLOBALS['events'][] = ['execute', $command, $verbose]; return 0; }
function file_get_contents($path) { $GLOBALS['events'][] = 'read'; return '{"jobs":[{"read":{"iops":2}}]}'; }
function unlink($path) { $GLOBALS['events'][] = 'unlink'; return true; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkFioFloatCastFixture', ['storageBenchmark/fio.php']);
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$job = ['name' => 'fixture', 'rw' => 'read', 'iodepth' => 1, 'numjobs' => 1, 'direct' => 1];
$rows = [];
foreach ($cases as $options) {
    $GLOBALS['events'] = [];
    $result = fioRun('/fixture/data', 4096, 3, array_replace($job, $options));
    $rows[] = [$result, $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
