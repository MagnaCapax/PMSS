<?php
/** Guard partition discovery in scripts/lib/cgroup/readIopsStorage.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class CgroupPartitionDiscoverySafetyTest extends TestCase
{
    /** Non-text singleton entries cannot run conversion hooks or reach sysfs reads. */
    public function testMalformedSingletonEntriesStopBeforeReading(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('/sys/block/sda/sda1/partition', static function ($containers) {
    $rows = [];
    foreach (array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers)) as $value) {
        foreach ([false, true] as $injected) $rows[] = resolveObserve([$value], $injected);
    }
    return $rows;
}));
PHP;
        $this->assertSame([array_fill(0, 36, [null, $this->discoveryEvents()]), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    /** NUL bytes cannot disappear through dirname(), including bytes in the partition suffix. */
    public function testCorruptAndEmptyPathsStopBeforeReading(): void
    {
        $path = '/sys/block/sda/sda1/partition';
        $script = $this->fixture().'$path = '.var_export($path, true).';'.<<<'PHP'
$rows = [];
foreach (array_merge([''], iterator_to_array(\pmssTestingNulInsertions($path))) as $value) {
    foreach ([false, true] as $injected) $rows[] = resolveObserve([$value], $injected);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, (strlen($path) + 2) * 2, [null, $this->discoveryEvents()]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** A singleton with no native zero index is not evidence for a parent disk. */
    public function testMissingListIndexStopsBeforeReading(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([[-1 => '/sys/block/sda/sda1/partition'], [7 => '/sys/block/sda/sda1/partition'],
    ['parent' => '/sys/block/sda/sda1/partition']] as $paths) {
    foreach ([false, true] as $injected) $rows[] = resolveObserve($paths, $injected);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 6, [null, $this->discoveryEvents()]), $this->pmssRunInlinePhpJson($script));
    }

    /** A plausible disk basename is insufficient when discovery returns an unrelated path. */
    public function testPathsOutsideTheRequestedLookupStopBeforeReading(): void
    {
        $paths = [
            '/other/block/sda/sda1/partition', 'sys/block/sda/sda1/partition',
            '/sys/block/sda/sdb1/partition', '/sys/block/sda/sda1/dev',
            '/sys/block/sda/sda1/partition/extra', '/sys/block/sda/extra/sda1/partition',
            '/sys/block/./sda1/partition', '/sys/block/../sda1/partition',
            '/sys/block//sda1/partition', '/sys/block/sda//sda1/partition',
            '/sys//block/sda/sda1/partition', '/sys/block/sda/sda1/partition/',
            '/sys/block/sd*/sda1/partition', '/sys/block/sd?/sda1/partition',
            '/sys/block/sd[ab]/sda1/partition', '/sys/block/sd a/sda1/partition',
            "\n/sys/block/sda/sda1/partition", "/sys/block/sda/sda1/partition\n",
            "/sys/block/sda/sda1/partition\r", "/sys/block/sd\na/sda1/partition",
        ];
        $script = $this->fixture().'$paths = '.var_export($paths, true).';'.<<<'PHP'
$rows = [];
foreach ($paths as $path) {
    foreach ([false, true] as $injected) $rows[] = resolveObserve([$path], $injected);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, count($paths) * 2, [null, $this->discoveryEvents()]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Complete sysfs paths retain the same token reads for supported disk-name punctuation. */
    public function testValidParentNamesRetainTheirReadTargets(): void
    {
        $names = ['sda', 'nvme0n1', 'md0', 'dm-0', 'disk_0', 'disk.0', '.disk', 'disk+0', 'disk!0'];
        $script = $this->fixture().'$names = '.var_export($names, true).';'.<<<'PHP'
$rows = [];
foreach ($names as $name) {
    foreach ([false, true] as $injected) $rows[] = resolveObserve(['/sys/block/'.$name.'/sda1/partition'], $injected);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($names as $name) {
            foreach ([false, true] as $injected) {
                $expected[] = ['8:0', array_merge($this->discoveryEvents(), [['read', '/sys/block/'.$name.'/dev']])];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Retain partition mapping and legacy whole-device fallback for absent or ambiguous parents. */
    public function testValidDiscoveryRetainsReadTargetsAndNormalization(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([['/sys/block/sda/sda1/partition'], [], false,
    ['/sys/block/sda/sda1/partition', '/sys/block/sdb/sda1/partition']] as $paths) {
    foreach ([false, true] as $injected) $rows[] = resolveObserve($paths, $injected);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (['/sys/block/sda/dev', '/sys/block/sda1/dev', '/sys/block/sda1/dev', '/sys/block/sda1/dev'] as $path) {
            foreach ([false, true] as $injected) {
                $expected[] = ['8:0', array_merge($this->discoveryEvents(), [['read', $path]])];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** The discovery pattern is fixed independently of the observed paths. */
    private function discoveryEvents(): array
    {
        return [['glob', '/sys/block/*/sda1/partition']];
    }

    /** Inject discovery and intercept default or injected reads without filesystem access. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('CgroupPartitionDiscoveryFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function glob($pattern) { return observe(['glob', $pattern], $GLOBALS['paths'], 'glob'); }
function file_get_contents($path) { return observe(['read', $path], " \t8:0\r\n", 'read'); }
function resolveObserve($paths, $injected): array {
    $GLOBALS['paths'] = $paths;
    return operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyDeviceMajorMinorResolve',
        ['/dev/sda1', $injected ? __NAMESPACE__.'\\file_get_contents' : null, __NAMESPACE__.'\\glob']);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/cgroup/readIopsStorage.php', 'CgroupPartitionDiscoveryFixture');
    }
}
