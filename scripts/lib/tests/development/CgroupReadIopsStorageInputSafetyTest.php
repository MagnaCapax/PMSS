<?php
/** Cover sysfs root and rotational input guards in scripts/lib/cgroup/readIopsStorage.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../cgroup/readIopsStorage.php';

class CgroupReadIopsStorageInputSafetyTest extends LibraryFixtureTestCase
{
    /** Name-derived classes cannot rescue a missing or corrupt sysfs selector. */
    public function testUnusableSysfsRootsRefuseBeforeProbingOrNameClassification(): void
    {
        $roots = ['', "\0", "\0/fixture/sys", "/fixture/s\0ys", "/fixture/sys\0", "/fixture/sys\0ignored"];
        $devices = ['sda', 'md0', 'nvme0n1', 'dm-0', 'missing', 'bad name'];
        $this->assertSame(array_fill(0, count($roots) * count($devices), [false, null]), $this->pmssRunInlinePhpJson(
            $this->pmssLibraryFixture('ReadIopsStorageRootFixture', 'scripts/lib/cgroup/readIopsStorage.php', <<<'PHP'
function is_dir($path) { throw new \RuntimeException('Unexpected directory probe'); }
function file_get_contents($path) { throw new \RuntimeException('Unexpected content probe'); }
function pmssBlockDeviceLeaves() { throw new \RuntimeException('Unexpected topology probe'); }
PHP
            )
            .'$roots = '.var_export($roots, true).'; $devices = '.var_export($devices, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($roots as $root) {
    foreach ($devices as $device) {
        $rows[] = [pmssCgroupPolicyHomeDeviceIsMdBacked('/dev/'.$device, $root),
            pmssCgroupPolicyHomeStorageClassResolve('/dev/'.$device, $root)];
    }
}
PHP)));
    }

    /** Test raw corruption before trim, including bytes outside the apparent flag. */
    public function testCorruptDirectAndBackingFlagsCannotSupplyAStorageClass(): void
    {
        foreach (['0', '1'] as $flag) {
            foreach (["\0".$flag, $flag."\0", " \t\0".$flag."\r\n", $flag."\n\0",
                $flag."\0ignored", "\0", " \0 \r\n"] as $raw) {
                $root = $this->storage(['sda' => $raw, 'dm-0' => false], ['dm-0' => ['sda']]);
                // The same raw record is read directly and again by the real topology visitor.
                $this->assertSame([null, null], [
                    \pmssCgroupPolicyHomeStorageClassResolve('/dev/sda', $root),
                    \pmssCgroupPolicyHomeStorageClassResolve('/dev/dm-0', $root),
                ]);
            }
        }
    }

    /** An unusable parent record still permits evidence from its backing devices. */
    public function testCorruptDirectFlagsCannotHideValidBackingClasses(): void
    {
        foreach ([["1\0", "0\n", 'ssd'], ["0\0", "1\n", 'hdd'],
            ["\0". '1', false, null]] as [$direct, $backing, $expected]) {
            $root = $this->storage(['dm-0' => $direct, 'sda' => $backing], ['dm-0' => ['sda']]);
            $this->assertSame($expected, \pmssCgroupPolicyHomeStorageClassResolve('/dev/dm-0', $root));
        }
        $root = $this->storage(['dm-0' => "1\0", 'nvme0n1' => false], ['dm-0' => ['nvme0n1']]);
        $this->assertSame('nvme', \pmssCgroupPolicyHomeStorageClassResolve('/dev/dm-0', $root));
    }

    /** Unknown nodes cannot change HDD precedence or erase SSD/NVMe evidence. */
    public function testCorruptBackingFlagsCannotOverrideValidSiblingOrParentClasses(): void
    {
        foreach ([[false, "0\n", "1\0", 'ssd'], ["0\n", false, "\0". '1', 'ssd'],
            [false, "1\0", "0\n", 'ssd'], [false, "1\n", "0\0", 'hdd'],
            ["1\n", "0\0", "1\0", 'hdd']] as [$parent, $first, $last, $expected]) {
            $root = $this->storage(['dm-0' => $parent, 'sda' => $first, 'sdb' => $last], ['dm-0' => ['sda', 'sdb']]);
            $this->assertSame($expected, \pmssCgroupPolicyHomeStorageClassResolve('/dev/dm-0', $root));
        }
        $root = $this->storage(['dm-0' => false, 'nvme0n1' => false, 'sda' => "1\0"], ['dm-0' => ['nvme0n1', 'sda']]);
        $this->assertSame('nvme', \pmssCgroupPolicyHomeStorageClassResolve('/dev/dm-0', $root));
    }

    /** Preserve whitespace, missing-record fallbacks and name-based classification. */
    public function testValidFlagsAndUnavailableReadsKeepExistingClassification(): void
    {
        foreach ([["0\n", 'ssd'], [" \t0\r\n", 'ssd'], ["1\n", 'hdd'], [" \t1\r\n", 'hdd'],
            [false, null], ['', null], [" \t\r\n", null], ['00', null], ['2', null], ['1suffix', null]] as [$raw, $expected]) {
            $root = $this->storage(['sda' => $raw, 'dm-0' => false], ['dm-0' => ['sda']]);
            $this->assertSame([$expected, $expected], [
                \pmssCgroupPolicyHomeStorageClassResolve('/dev/sda', $root),
                \pmssCgroupPolicyHomeStorageClassResolve('/dev/dm-0', $root),
            ]);
        }
        $root = $this->storage(['md0' => "1\n", 'sda' => "0\n"], ['md0' => ['sda']]);
        $this->assertTrue(\pmssCgroupPolicyHomeDeviceIsMdBacked('/dev/md0', $root));
        $this->assertSame('hdd', \pmssCgroupPolicyHomeStorageClassResolve('/dev/md0', $root));
        $this->assertSame('nvme', \pmssCgroupPolicyHomeStorageClassResolve('/dev/nvme0n1', $root));
    }

    /** Build only private sysfs fixtures; false represents an unavailable rotational read. */
    private function storage(array $flags, array $slaves = []): string
    {
        $root = $this->pmssMakeTempDir('pmss-read-iops-input-', 0700);
        foreach ($flags as $device => $raw) {
            $this->pmssEnsureDir($root.'/'.$device.'/slaves', 0700);
            if ($raw !== false) $this->pmssWriteFile($root.'/'.$device.'/queue/rotational', $raw, 0700);
        }
        foreach ($slaves as $device => $members) {
            foreach ($members as $member) {
                $this->pmssWriteSymlinks($root, [$device.'/slaves/'.$member => $root.'/'.$member], 0700);
            }
        }
        return $root;
    }
}
