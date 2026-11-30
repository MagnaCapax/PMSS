<?php
/** Verify cgroup-v1 root refusals and valid-root probes without reading host counters. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class ResourceV1RootInputSafetyTest extends TestCase
{
    public function testMalformedRootsCannotReachCounterOrPressureReaders(): void
    {
        $script = $this->rootFixture();
        $script .= <<<'PHP'
$rows = [];
foreach (['', "\0", "\0/fixture/cgroup", "/fixture/cg\0roup", "/fixture/cgroup\0"] as $root) {
    foreach ([null, [], ['cpu_usage_nsec']] as $wanted) {
        $GLOBALS['calls'] = [];
        $rows[] = [pmssResourceV1ReadMetrics(1234, $root, $wanted), $GLOBALS['calls']];
    }
    $GLOBALS['calls'] = [];
    $rows[] = [pmssResourceLogReadCountersV1(1234, $root), $GLOBALS['calls']];
    $GLOBALS['calls'] = [];
    $rows[] = [pmssUserMetricsCollect(1234, $root), $GLOBALS['calls']];
}
echo json_encode($rows);
PHP;
        $expected = [];
        // Billing keeps its null sample; shared acquisition and telemetry keep empty arrays.
        for ($i = 0; $i < 5; ++$i) {
            foreach ([[], [], [], null, []] as $sample) $expected[] = [$sample, []];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testValidRootsPreserveSelectionDefaultsAndPressurePaths(): void
    {
        $script = $this->rootFixture();
        $script .= <<<'PHP'
$rows = [];
foreach ([null, '/fixture/cgroup', '/fixture/cgroup///', 'relative-cgroup', '/', '///', '0', ' '] as $root) {
    $GLOBALS['calls'] = [];
    $selected = pmssResourceV1ReadMetrics(1234, $root, ['cpu_usage_nsec', 'mem_rss']);
    $selectedCalls = $GLOBALS['calls'];
    $GLOBALS['calls'] = [];
    $telemetry = pmssUserMetricsCollect(1234, $root);
    $rows[] = [$selected, $selectedCalls, $telemetry, count($GLOBALS['calls']), array_slice($GLOBALS['calls'], -3)];
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([null, '/fixture/cgroup', '/fixture/cgroup///', 'relative-cgroup', '/', '///', '0', ' '] as $root) {
            $root = rtrim($root ?? '/sys/fs/cgroup', '/');
            $slice = '/user.slice/user-1234.slice/';
            $expected[] = [
                ['cpu_usage_nsec' => 7],
                [['scalar', $root.'/cpuacct'.$slice.'cpuacct.usage'],
                    ['stat', $root.'/memory'.$slice.'memory.stat', ['rss']],
                    ['blkio', $root.'/blkio'.$slice, 'blkio.bfq.io_service_bytes_recursive', 'blkio.throttle.io_service_bytes_recursive', null]],
                ['cpu_usage_nsec' => 7], 16,
                [['pressure', $root.'/unified'.$slice.'io.pressure'],
                    ['pressure', $root.'/unified'.$slice.'cpu.pressure'],
                    ['pressure', $root.'/unified'.$slice.'memory.pressure']],
            ];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Load real collectors behind reader stubs, including scripts/lib/resources/v1.php. */
    private function rootFixture(): string
    {
        $script = <<<'PHP'
namespace ResourceV1RootFixture;
function pmssResourceLogReadSysfsCounter($path) {
    $GLOBALS['calls'][] = ['scalar', $path];
    return basename($path) === 'cpuacct.usage' ? 7 : null;
}
function pmssResourceLogReadMemoryStatFields($path, $fields) {
    $GLOBALS['calls'][] = ['stat', $path, $fields];
    return [];
}
function pmssResourceLogReadBlkioBytesWithSource($path, $bfq, $throttle, $devices) {
    $GLOBALS['calls'][] = ['blkio', $path, $bfq, $throttle, $devices];
    return null;
}
function pmssReadRegularFileContents($path) {
    $GLOBALS['calls'][] = ['pressure', $path];
    return null;
}
PHP;
        // The global includes define dependencies; these namespaced readers own every probe.
        foreach (['v1.php', 'v1Billing.php', 'metrics.php'] as $file) {
            $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/resources/'.$file, 'ResourceV1RootFixture');
        }
        return $script;
    }
}
