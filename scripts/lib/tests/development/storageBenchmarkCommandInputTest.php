<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkCommandInputTest extends TestCase
{
    public function testMdSyncRejectsNulRootsBeforeFilesystemDiscovery(): void
    {
        // No filesystem operation may receive a NUL-containing probe root.
        $script = <<<'PHP'
namespace BenchmarkMdSyncInputFixture;
function glob($pattern) { throw new \RuntimeException('unexpected discovery'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkMdSyncInputFixture');
        $script .= <<<'PHP'
$cases = [];
foreach (["\0", "\0/fixture/sys/block", "/fixture/sys/block\0", "/fixture/sys/\0block",
    "/fixture/sys/block\0suffix", "/fixture/sys/block/\0/"] as $root) {
    $cases[] = storageBenchmarkMdSyncBusy($root);
}
echo json_encode($cases);
PHP;
        $this->assertSame(array_fill(0, 6, null), $this->pmssRunInlinePhpJson($script));
    }

    public function testMdSyncScanFailureKeepsPathNormalizationAndNullResult(): void
    {
        $script = <<<'PHP'
namespace BenchmarkMdSyncScanFixture;
function glob($pattern) { $GLOBALS['patterns'][] = $pattern; return false; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkMdSyncScanFixture');
        $script .= <<<'PHP'
$cases = [];
$GLOBALS['patterns'] = [];
foreach (['/fixture/sys/block', '/fixture/sys/block/', '/fixture/sys/block///', 'relative/block', '', '/'] as $root) {
    $cases[] = storageBenchmarkMdSyncBusy($root);
}
echo json_encode([$cases, $GLOBALS['patterns']]);
PHP;
        $pattern = '/fixture/sys/block/md*/md/sync_action';
        $this->assertSame([array_fill(0, 6, null), [$pattern, $pattern, $pattern,
            'relative/block/md*/md/sync_action', '/md*/md/sync_action', '/md*/md/sync_action']],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testFioRejectsMalformedArgumentsBeforeAllocatingOrExecuting(): void
    {
        // Stub every side effect: these cases must never launch fio or create a file.
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkCommandInputFixture', ['observe', 'operationObserve']).<<<'PHP'
function pmssCreatePrivateTempFile($prefix) { return observe('allocate', '/unused/fio.json'); }
function runCommand($command, $verbose) { return observe('execute', 0); }
function file_get_contents($path) { return observe('read', '{"jobs":[{}]}'); }
function unlink($path) { return observe('unlink', true); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkCommandInputFixture', ['storageBenchmark/fio.php']);
        $script .= <<<'PHP'
$job = ['name' => 'fixture', 'rw' => 'read', 'bs' => '4k', 'bssplit' => '4k/100',
    'iodepth' => 1, 'numjobs' => 1, 'direct' => 1];
$cases = [];
foreach (['', "\0", "\0/unused/data", "/unused/data\0", "/unused/da\0ta", "/unused/data\0suffix"] as $path) {
    $cases[] = operationObserve(__NAMESPACE__.'\\fioRun', [$path, 4096, 1, $job]);
}
foreach (['name', 'rw', 'bs', 'bssplit'] as $key) {
    foreach (["\0", "\0".$job[$key], $job[$key]."\0", $job[$key]."\0suffix"] as $raw) {
        $cases[] = operationObserve(__NAMESPACE__.'\\fioRun', ['/unused/data', 4096, 1, array_replace($job, [$key => $raw])]);
    }
}
echo json_encode($cases);
PHP;
        $this->assertSame(array_fill(0, 22, [['ok' => false, 'error' => 'fio failed'], []]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testFioRejectsMalformedIntegerOptionsBeforeSideEffects(): void
    {
        $script = <<<'PHP'
namespace BenchmarkIntegerInputFixture;
function pmssCreatePrivateTempFile($prefix) { throw new \RuntimeException('unexpected allocation'); }
function runCommand($command, $verbose) { throw new \RuntimeException('unexpected execution'); }
PHP;
        $script .= 'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkIntegerInputFixture', ['storageBenchmark/fio.php']);
        $script .= <<<'PHP'
$job = ['name' => 'fixture', 'rw' => 'read', 'iodepth' => 1, 'numjobs' => 1, 'direct' => 1];
$stream = fopen('php://memory', 'r+');
$cases = [];
try {
    // Every cast option must refuse malformed values without allocating or launching fio.
    foreach (\pmssTestingFieldMutations($job, ['runtime', 'iodepth', 'numjobs', 'direct', 'rwmixread'],
        [[], [1], new \stdClass(), $stream, "\0", "\0".'1', "1\0", "1\0suffix", "1\0002"]) as [, $options]) {
        $cases[] = fioRun('/unused/data', 4096, 1, $options);
    }
} finally {
    fclose($stream);
}
echo json_encode($cases);
PHP;
        $this->assertSame(array_fill(0, 45, ['ok' => false, 'error' => 'fio failed']),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testFioRejectsNonFiniteIntegerOptionsBeforeSideEffects(): void
    {
        $script = <<<'PHP'
namespace BenchmarkNonFiniteIntegerFixture;
function pmssCreatePrivateTempFile($prefix) { throw new \RuntimeException('unexpected allocation'); }
function runCommand($command, $verbose) { throw new \RuntimeException('unexpected execution'); }
PHP;
        $script .= 'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkNonFiniteIntegerFixture', ['storageBenchmark/fio.php']);
        $script .= <<<'PHP'
$job = ['name' => 'fixture', 'rw' => 'read', 'iodepth' => 1, 'numjobs' => 1, 'direct' => 1];
$cases = [];
// Refuse both native non-finite numbers and numeric strings that overflow a float.
foreach (\pmssTestingFieldMutations($job, ['runtime', 'iodepth', 'numjobs', 'direct', 'rwmixread'],
    [NAN, INF, -INF, '1e309', '-1e309', '1E9999', '-1E9999',
        str_repeat('9', 400), '-'.str_repeat('9', 400),
        ' 1e309', '1e309 ', "\t-1e309\r\n", ' '.str_repeat('9', 400).' ']) as [, $options]) {
    $cases[] = fioRun('/unused/data', 4096, 1, $options);
}
echo json_encode($cases);
PHP;
        $this->assertSame(array_fill(0, 65, ['ok' => false, 'error' => 'fio failed']),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testValidFioArgumentsKeepCommandBytesMetricsAndCleanup(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkValidCommandFixture', ['observe', 'operationObserve']).<<<'PHP'
function pmssCreatePrivateTempFile($prefix) { return observe($prefix, '/unused/fio.json'); }
function runCommand($command, $verbose) { return observe([$command, $verbose], 0, 'execute'); }
function file_get_contents($path) { return observe(['read', $path], '{"jobs":[{"read":{"bw_bytes":1048576,"iops":2}}]}', 'read'); }
function unlink($path) { return observe(['unlink', $path], true, 'unlink'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkValidCommandFixture', ['storageBenchmark/fio.php']);
        $script .= <<<'PHP'
$job = ['name' => 'fixture name', 'rw' => 'randrw', 'bs' => '4k', 'bssplit' => '4k/100',
    'rwmixread' => 95, 'iodepth' => 2, 'numjobs' => 3, 'direct' => 1, 'runtime' => 7, 'readonly' => true];
$ordinary = operationObserve(__NAMESPACE__.'\\fioRun', ["relative file's data", 4096, 1, $job]);
// Integer casts retain legacy scalar conversions and optional-null fallback semantics.
$coercions = [];
foreach ([['runtime' => '7', 'iodepth' => ' 02 ', 'numjobs' => 3.9, 'direct' => true, 'rwmixread' => '095'],
    ['runtime' => null, 'iodepth' => 2.9, 'numjobs' => '03', 'direct' => '01', 'rwmixread' => 95.9],
    ['runtime' => '7e0', 'iodepth' => '2e0', 'numjobs' => '3e0', 'direct' => '1e0', 'rwmixread' => '9.5e1']] as $values) {
    $coercions[] = operationObserve(__NAMESPACE__.'\\fioRun',
        ["relative file's data", 4096, 7, array_replace($job, $values)]) === $ordinary;
}
echo json_encode([$ordinary, $coercions]);
PHP;
        $command = "fio --output-format=json --output '/unused/fio.json' --name='fixture name'"
            ." --filename='relative file'\\''s data' --size=4096 --time_based=1 --runtime=7 --rw='randrw'"
            ." --ioengine=libaio --iodepth=2 --numjobs=3 --direct=1 --group_reporting=1 --bs='4k'"
            ." --bssplit='4k/100' --rwmixread=95 --readonly";
        $this->assertSame([[
            ['ok' => true, 'result' => ['read_bw_MBps' => 1, 'write_bw_MBps' => 0,
                'read_iops' => 2, 'write_iops' => 0, 'read_p95_ms' => 0, 'write_p95_ms' => 0,
                'raw' => ['jobs' => [['read' => ['bw_bytes' => 1048576, 'iops' => 2]]]]]],
            ['fio-', [$command, true], ['read', '/unused/fio.json'], ['unlink', '/unused/fio.json']],
        ], [true, true, true]], $this->pmssRunInlinePhpJson($script));
    }

    public function testDdRejectsMalformedPathsAndPreservesValidCommands(): void
    {
        // Capture commands and supply a successful summary without reading a device.
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkDdInputFixture', ['observe', 'operationObserve']).<<<'PHP'
function runCommand($command, $verbose) {
    observe([$command, $verbose], null, 'execute');
    $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = ['stdout' => "1048576 bytes copied, 0.5 s, 2.1 MB/s\n", 'stderr' => ''];
    return 0;
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkDdInputFixture', ['storageBenchmark/device.php']);
        $script .= <<<'PHP'
$cases = [];
foreach (['', "\0", "\0/unused/data", "/unused/data\0", "/unused/da\0ta", "/unused/data\0suffix",
    '/dev/fixture', 'relative file', "relative file's data"] as $path) {
    $cases[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkDdSeqread', [$path, 2, 3]);
}
echo json_encode($cases);
PHP;
        $expected = array_fill(0, 6, [['rc' => 1, 'mbps' => null, 'secs' => null], []]);
        foreach (["'/dev/fixture'", "'relative file'", "'relative file'\\''s data'"] as $quoted) {
            $expected[] = [['rc' => 0, 'mbps' => 2.1, 'secs' => 0.5],
                [["dd if={$quoted} of=/dev/null bs=1M count=2 skip=3 iflag=direct 2>&1", true]]];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
