<?php
/** Guard partition discovery in scripts/lib/cgroup/readIopsStorage.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

class CgroupPartitionDiscoverySafetyTest extends TextContainerTestCase
{
    /** The discovery pattern is fixed independently of the observed paths. */
    private const DISCOVERY_EVENTS = [['glob', '/sys/block/*/sda1/partition']];

    /** Non-text singleton entries cannot run conversion hooks or reach sysfs reads. */
    public function testMalformedSingletonEntriesStopBeforeReading(): void
    {
        $this->assertSame([array_fill(0, 36, [null, self::DISCOVERY_EVENTS]), true, false, 0, 0, 0],
            $this->pmssRunTextContainerFixture($this->fixture(), '/sys/block/sda/sda1/partition', <<<'PHP'
    $rows = [];
    foreach (array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], $containers) as $value) {
        foreach ([false, true] as $injected) $rows[] = resolveObserve([$value], $injected);
    }
    return $rows;
PHP
        ));
    }

    /** NUL bytes cannot disappear through dirname(), including bytes in the partition suffix. */
    public function testCorruptAndEmptyPathsStopBeforeReading(): void
    {
        $path = '/sys/block/sda/sda1/partition';
        $this->assertSame(array_fill(0, (strlen($path) + 2) * 2, [null, self::DISCOVERY_EVENTS]),
            $this->pmssRunInlinePhpJson($this->fixture().'$path = '.var_export($path, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (array_merge([''], iterator_to_array(\pmssTestingNulInsertions($path))) as $value) {
    foreach ([false, true] as $injected) $rows[] = resolveObserve([$value], $injected);
}
PHP)
        ));
    }

    /** A singleton with no native zero index is not evidence for a parent disk. */
    public function testMissingListIndexStopsBeforeReading(): void
    {
        $this->assertSame(array_fill(0, 6, [null, self::DISCOVERY_EVENTS]), $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[-1 => '/sys/block/sda/sda1/partition'], [7 => '/sys/block/sda/sda1/partition'],
    ['parent' => '/sys/block/sda/sda1/partition']] as $paths) {
    foreach ([false, true] as $injected) $rows[] = resolveObserve($paths, $injected);
}
PHP)
        ));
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
        $this->assertSame(array_fill(0, count($paths) * 2, [null, self::DISCOVERY_EVENTS]),
            $this->pmssRunInlinePhpJson($this->fixture().'$paths = '.var_export($paths, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($paths as $path) {
    foreach ([false, true] as $injected) $rows[] = resolveObserve([$path], $injected);
}
PHP)
        ));
    }

    /** Complete sysfs paths retain the same token reads for supported disk-name punctuation. */
    public function testValidParentNamesRetainTheirReadTargets(): void
    {
        $names = ['sda', 'nvme0n1', 'md0', 'dm-0', 'disk_0', 'disk.0', '.disk', 'disk+0', 'disk!0'];
        $expected = [];
        foreach ($names as $name) {
            array_push($expected, ...array_fill(0, 2,
                ['8:0', array_merge(self::DISCOVERY_EVENTS, [['read', '/sys/block/'.$name.'/dev']])]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().'$names = '.var_export($names, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($names as $name) {
    foreach ([false, true] as $injected) $rows[] = resolveObserve(['/sys/block/'.$name.'/sda1/partition'], $injected);
}
PHP)
        ));
    }

    /** Retain partition mapping and legacy whole-device fallback for absent or ambiguous parents. */
    public function testValidDiscoveryRetainsReadTargetsAndNormalization(): void
    {
        $expected = [];
        foreach (['/sys/block/sda/dev', '/sys/block/sda1/dev', '/sys/block/sda1/dev', '/sys/block/sda1/dev'] as $path) {
            array_push($expected, ...array_fill(0, 2, ['8:0', array_merge(self::DISCOVERY_EVENTS, [['read', $path]])]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([['/sys/block/sda/sda1/partition'], [], false,
    ['/sys/block/sda/sda1/partition', '/sys/block/sdb/sda1/partition']] as $paths) {
    foreach ([false, true] as $injected) $rows[] = resolveObserve($paths, $injected);
}
PHP)
        ));
    }

    /** Inject discovery and intercept default or injected reads without filesystem access. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('CgroupPartitionDiscoveryFixture',
            'scripts/lib/cgroup/readIopsStorage.php', <<<'PHP'
function glob($pattern) { return observe(['glob', $pattern], $GLOBALS['paths'], 'glob'); }
function file_get_contents($path) { return observe(['read', $path], " \t8:0\r\n", 'read'); }
function resolveObserve($paths, $injected): array {
    $GLOBALS['paths'] = $paths;
    return operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyDeviceMajorMinorResolve',
        ['/dev/sda1', $injected ? __NAMESPACE__.'\\file_get_contents' : null, __NAMESPACE__.'\\glob']);
}
PHP
        );
    }
}
