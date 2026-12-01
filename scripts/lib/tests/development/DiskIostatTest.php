<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/diskIostat.php';

class DiskIostatTest extends TestCase
{
    public function testPsiFullAvg300RejectsMalformedValues(): void
    {
        $path = $this->pmssMakeTempFile('pmss-iostat-psi-');
        foreach (['0.00' => 0.0, '12.34' => 12.34, '100' => 100.0] as $raw => $expected) {
            $this->pmssWriteFile($path, "some avg300=99.00\nfull avg10=1.00 avg60=2.00 avg300={$raw} total=123\n");
            $this->assertSame($expected, \pmssDiskIostatReadPsiFullAvg300($path));
        }
        foreach (['...', '1..2', '.5', '12bad', '', '100.01', '101'] as $raw) {
            $this->pmssWriteFile($path, "full avg10=1.00 avg60=2.00 avg300={$raw} total=123\n");
            $this->assertSame(null, \pmssDiskIostatReadPsiFullAvg300($path));
        }
        $this->pmssWriteFile($path, 'full avg300='.str_repeat('9', 400)." total=123\n");
        $this->assertSame(null, \pmssDiskIostatReadPsiFullAvg300($path));
    }

    public function testIopingHomeRejectsMalformedAndNonFiniteLatency(): void
    {
        $script = <<<'PHP'
namespace DiskIostatIopingFixture;
function pmssSystemStatsIopingMs($path) { return $GLOBALS['latency']; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/diskIostat/observe.php', 'DiskIostatIopingFixture');
        $script .= <<<'PHP'
$GLOBALS['latency'] = getenv('PMSS_TEST_IOPING_LATENCY');
echo json_encode(['value' => pmssDiskIostatReadIopingHomeMs()], JSON_PRESERVE_ZERO_FRACTION);
PHP;
        foreach (['0ms' => 0.0, '0.2ms' => 0.2, '12.34ms' => 12.34] as $raw => $expected) {
            $this->assertSame(['value' => $expected], $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_IOPING_LATENCY' => $raw]));
        }
        foreach (['na', '1..2ms', '.5ms', '12badms', "1ms\n", '1ms extra', str_repeat('9', 400).'ms'] as $raw) {
            $this->assertSame(['value' => null], $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_IOPING_LATENCY' => $raw]));
        }
    }

    /** Build a fake class/block tree with kernel-style partition links. */
    private function homeTree(array $chains): array
    {
        $root = $this->pmssMakeTempDir('pmss-iostat-home-');
        $class = $root.'/class/block';
        $devices = $root.'/devices';
        $this->pmssEnsureDir($class, 0755);
        $links = [];
        foreach ($chains as $parent => $children) {
            $this->pmssEnsureDir($devices.'/'.$parent.'/slaves', 0755);
            $links['class/block/'.$parent] = $devices.'/'.$parent;
            foreach ($children as $child) {
                $this->pmssEnsureDir($devices.'/'.$child, 0755);
                $links['class/block/'.$child] = $links['devices/'.$parent.'/slaves/'.$child] = $devices.'/'.$child;
            }
        }
        // Shared leaves need one class link even when several parents name them.
        $this->pmssWriteSymlinks($root, $links);
        return [$root, $class, $devices];
    }

    /** Resolve a fake /home source without invoking findmnt. */
    private function homeDevices(array $sampled, string $source, string $class, string $devRoot): ?array
    {
        return \pmssDiskIostatHomeDevices($sampled, $class, self::pmssMakeCallbacks(['mountRunner' => $source])['mountRunner'], $devRoot);
    }

    /** Select the same devices used by the cron command, with a fake mount. */
    private function sampleDevices(array $discovered, string $source, string $class, string $devRoot): array
    {
        return \pmssDiskIostatSampleDevices($discovered, $class, self::pmssMakeCallbacks(['mountRunner' => $source])['mountRunner'], $devRoot);
    }

    /** Lock the shared walk's order, deduplication, and incomplete-scan signal. */
    public function testSharedTopologyWalkPreservesLeafContract(): void
    {
        list($root, $class, $devices) = $this->homeTree(['md0' => ['md1', 'md2'], 'md1' => ['sda'], 'md2' => ['sda']]);
        $this->assertSame(['leaves' => ['sda'], 'complete' => true], \pmssBlockDeviceLeaves('md0', $class));
        $this->assertSame(['sda'], $this->homeDevices(['sda'], $root.'/dev/md0', $class, $root.'/dev'));
        $this->assertSame(['leaves' => [], 'complete' => false], \pmssBlockDeviceLeaves('missing', $class));
    }

    /** Dot components must never turn a device lookup into a parent-directory walk. */
    public function testSharedTopologyWalkRejectsDotAndMalformedDeviceNames(): void
    {
        list($root, $class) = $this->homeTree(['disk.name' => []]);
        $visited = [];
        foreach (['', '.', '..', 'disk/name', "disk\nname"] as $name) {
            $result = \pmssBlockDeviceLeaves($name, $class, null,
                static function (string $device) use (&$visited): void { $visited[] = $device; });
            $this->assertSame(['leaves' => [], 'complete' => false], $result);
        }
        $this->assertSame([], $visited);
        $this->assertSame(['leaves' => ['disk.name'], 'complete' => true],
            \pmssBlockDeviceLeaves('disk.name', $class));
    }

    public function testGuestSamplesOnlyHomeDiskAndKeepsLegacySnapshotKeys(): void
    {
        list($root, $class) = $this->homeTree(['vda' => [], 'vdb' => []]);
        $devices = $this->sampleDevices(['vda', 'vdb'], $root.'/dev/vda', $class, $root.'/dev');
        $this->assertSame(['vda'], $devices);
        $this->assertSame("'/usr/bin/iostat' -xm 120 2 -g grp1 'vda' 2>&1", \pmssDiskIostatBuildCommand($devices, '/usr/bin/iostat'));
        $raw = "Device r/s w/s r_await w_await %util\n"
            ."vda 4 5 12 34 99\n"
            ."grp1 4 5 12 34 99\n";
        $parsed = \pmssDiskIostatParseLatestSample($raw, count($devices), 123);
        $stored = unserialize(serialize($parsed));
        $this->assertSame(['iopsRead' => '4', 'iopsWrite' => '5', 'throughputRead' => '0', 'throughputWrite' => '0',
            'diskAwait' => '12', 'diskServiceTime' => '34', 'diskUtil' => '99', 'avgQueueSize' => '0',
            'diskQuantity' => 1, 'time' => 123], array_intersect_key($stored, array_flip([
            'iopsRead', 'iopsWrite', 'throughputRead', 'throughputWrite', 'diskAwait', 'diskServiceTime',
            'diskUtil', 'avgQueueSize', 'diskQuantity', 'time',
        ])));
        foreach (['psiFullAvg300', 'psiMemFullAvg300', 'psiCpuFullAvg300', 'iopingHomeMs'] as $key) $this->assertTrue(array_key_exists($key, $stored));
        $this->assertSame(23, count($stored));
    }

    public function testMdRaidSamplesOnlySixMemberDisks(): void
    {
        list($root, $class, $devices) = $this->homeTree(['md0' => []]);
        $sampled = [];
        foreach (range('a', 'f') as $letter) {
            $disk = 'sd'.$letter;
            $part = $disk.'1';
            $this->pmssWriteFiles($devices, [$disk.'/'.$part.'/partition' => '1']);
            $this->pmssWriteSymlinks($class, [$disk => $devices.'/'.$disk, $part => $devices.'/'.$disk.'/'.$part]);
            $this->pmssWriteSymlinks($devices, ['md0/slaves/'.$part => $devices.'/'.$disk.'/'.$part]);
            $sampled[] = $disk;
        }
        $sampled[] = 'nvme0n1';
        $devices = $this->sampleDevices($sampled, $root.'/dev/md0', $class, $root.'/dev');
        $this->assertSame(array_slice($sampled, 0, 6), $devices);
        $this->assertSame("'/usr/bin/iostat' -xm 120 2 -g grp1 'sda' 'sdb' 'sdc' 'sdd' 'sde' 'sdf' 2>&1", \pmssDiskIostatBuildCommand($devices, '/usr/bin/iostat'));
        $parsed = \pmssDiskIostatParseLatestSample("Device r_await w_await\ngrp1 43 27\n", count($devices), 123);
        $this->assertSame(6, $parsed['diskQuantity']);
    }

    public function testBcacheThroughMdAndMapperResolveLeaves(): void
    {
        list($root, $class, $devices) = $this->homeTree(['bcache0' => ['md1'], 'md1' => []]);
        $this->pmssWriteFiles($devices, ['sda/sda1/partition' => '1']);
        $this->pmssWriteSymlinks($class, ['sda' => $devices.'/sda', 'sda1' => $devices.'/sda/sda1']);
        $this->pmssWriteSymlinks($devices, ['md1/slaves/sda1' => $devices.'/sda/sda1']);
        $this->assertSame(['sda'], $this->homeDevices(['sda'], $root.'/dev/bcache0', $class, $root.'/dev'));

        $this->pmssWriteFiles($devices, ['sdb/sdb2/partition' => '2']);
        $this->pmssWriteSymlinks($class, ['dm-0' => $devices.'/dm-0', 'sdb' => $devices.'/sdb', 'sdb2' => $devices.'/sdb/sdb2']);
        $this->pmssWriteSymlinks($devices, ['dm-0/slaves/sdb2' => $devices.'/sdb/sdb2']);
        $this->pmssWriteSymlinks($root, ['dev/mapper/vg-home' => $root.'/dev/dm-0']);
        $this->pmssWriteFile($root.'/dev/dm-0', '');
        $this->assertSame(['sdb'], $this->homeDevices(['sdb'], $root.'/dev/mapper/vg-home', $class, $root.'/dev'));
    }

    public function testUnknownHomeFallsBackToDiscoveredDevices(): void
    {
        list($root, $class) = $this->homeTree(['vda' => []]);
        foreach (['', $root.'/dev/vdb'] as $source) {
            $devices = $this->sampleDevices(['vda', 'vdb'], $source, $class, $root.'/dev');
            $this->assertSame(['vda', 'vdb'], $devices);
            $this->assertSame("'/usr/bin/iostat' -xm 120 2 -g grp1 'vda' 'vdb' 2>&1", \pmssDiskIostatBuildCommand($devices, '/usr/bin/iostat'));
            $parsed = \pmssDiskIostatParseLatestSample("Device r_await w_await\ngrp1 90 80\n", count($devices), 123);
            $this->assertSame(2, $parsed['diskQuantity']);
        }
        $this->assertSame(['vdb'], $this->sampleDevices(['vdb'], $root.'/dev/vda', $class, $root.'/dev'));
        $this->assertSame(null, $this->homeDevices(['vdb'], $root.'/dev/vda', $class, $root.'/dev'));
        $this->assertSame(null, $this->homeDevices(['vda'], '', $class, $root.'/dev'));
    }

    public function testFailedSlaveScanDoesNotSelectParentAsHomeLeaf(): void
    {
        list($root, $class) = $this->homeTree(['md0' => []]);
        $script = <<<'PHP'
namespace DiskIostatSlaveScanFixture;
function glob($pattern) { return false; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/diskIostat/devices.php', 'DiskIostatSlaveScanFixture');
        $script .= <<<'PHP'
[$class, $source, $devRoot] = json_decode(getenv('PMSS_TEST_IOSTAT_TOPOLOGY'), true);
$runner = static function () use ($source): string { return $source; };
echo json_encode([
    pmssDiskIostatHomeDevices(['md0'], $class, $runner, $devRoot),
    pmssDiskIostatSampleDevices(['md0', 'sda'], $class, $runner, $devRoot),
]);
PHP;
        $this->assertSame([null, ['md0', 'sda']], $this->pmssRunInlinePhpJson($script, [
            'PMSS_TEST_IOSTAT_TOPOLOGY' => json_encode([$class, $root.'/dev/md0', $root.'/dev']),
        ]));
    }

    public function testDiscoverDevicesMatchesSharedDataDeviceFilter(): void
    {
        $sysBlock = $this->pmssMakeTempDir('pmss-sys-block-');
        foreach (['sda', 'sdb', 'vda', 'xvda', 'nvme0n1', 'mmcblk0', 'sda1', 'nvme0n1p1', 'mmcblk0p1', 'loop0', 'md0', 'sd;bad'] as $entry) {
            $this->pmssEnsureDir($sysBlock.'/'.$entry, 0755);
        }

        $this->assertEquals(['mmcblk0', 'nvme0n1', 'sda', 'sdb', 'vda', 'xvda'], \pmssDiskIostatDiscoverDevices($sysBlock));
    }

    public function testBuildCommandShellEscapesValidatedDevices(): void
    {
        $this->assertEquals("'/usr/bin/iostat' -xm 120 2 -g grp1 'sda' 'sdb' 2>&1", \pmssDiskIostatBuildCommand(['sda', 'sdb'], '/usr/bin/iostat'));
    }

    public function testBuildCommandKeepsNoDeviceFallbackForEmptyDiscovery(): void
    {
        $this->assertEquals("'/usr/bin/iostat' -xm 120 2 -g grp1 2>&1", \pmssDiskIostatBuildCommand([], '/usr/bin/iostat'));
    }

    public function testBuildCommandRejectsUnsafeDeviceNames(): void
    {
        $this->assertThrowsRuntime(static function (): void {
            \pmssDiskIostatBuildCommand(['sda;rm'], '/usr/bin/iostat');
        }, 'Unsafe block device name for iostat');
    }

    public function testIostatCaptureUsesBoundedSharedCommandWrapper(): void
    {
        $this->pmssAssertRepoFileContainsAndOmitsStrings(
            'scripts/lib/diskIostat.php',
            [
                'const PMSS_DISK_IOSTAT_TIMEOUT_SECONDS = 180;',
                '$result = pmssCommandCapture($command, PMSS_DISK_IOSTAT_TIMEOUT_SECONDS);',
                'return (string) ($result[\'stdout\'] ?? \'\');',
            ],
            ['@shell'.'_exec($command)']
        );
    }

    public function testCronEntryPointUsesNonBlockingSingleInstanceLock(): void
    {
        $this->pmssAssertRepoFileContainsString('scripts/cron/diskIostat.php',
            "\$pmssDiskIostatLock = pmssCronLockAcquire('diskIostat', 'pmssCronLockSkipLog')");
    }

    public function testFailedCapturesCannotPublishParseablePartialSamples(): void
    {
        $script = <<<'PHP'
namespace DiskIostatCaptureFixture;
class RuntimeException extends \RuntimeException {}
function pmssDiskIostatDiscoverDevices() { return ['sda']; }
function pmssDiskIostatSampleDevices($devices) { return $devices; }
function pmssDiskIostatBuildCommand($devices) { return 'fixture-iostat'; }
function pmssCommandCapture($command, $timeout) {
    $GLOBALS['captures'][] = [$command, $timeout];
    return $GLOBALS['captureResult'];
}
function pmssDiskIostatParseSampleFields($raw) {
    $GLOBALS['parsed'][] = $raw;
    return ['diskAwait' => '1'];
}
function is_readable($path) { return false; }
function pmssReadRegularFileContents($path) { return null; }
function pmssProcMeminfoFieldsRead($path) { return []; }
function pmssSystemStatsIopingMs($path) { return 'na'; }
function pmssPathTargetIsSafe($path, $directory, $missing) { return true; }
function pmssFileWriteComplete($path, $content, $flags = 0) {
    $GLOBALS['writes'][] = [$path, $flags];
    return true;
}
function copy($source, $destination) { $GLOBALS['copies']++; return true; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/diskIostat.php', 'DiskIostatCaptureFixture', ['diskIostat/observe.php']);
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/testing/outputFixture.php', 'DiskIostatCaptureFixture');
        $script .= <<<'PHP'
$GLOBALS['captureResult'] = json_decode(getenv('PMSS_TEST_IOSTAT_CAPTURE'), true);
$GLOBALS['captures'] = $GLOBALS['parsed'] = $GLOBALS['writes'] = [];
$GLOBALS['copies'] = 0;
echo json_encode(array_merge(pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssDiskIostatMain'),
    [$GLOBALS['captures'], $GLOBALS['parsed'], $GLOBALS['writes'], $GLOBALS['copies']]));
PHP;
        $raw = "Device r_await w_await\ngrp1 1 2\n";
        foreach ([1, 124, 127, 137, -1, null, 0] as $rc) {
            $result = ['stdout' => $raw, 'stderr' => 'fixture diagnostic'];
            if ($rc !== null) $result['rc'] = $rc;
            $success = $rc === 0;
            $this->assertSame([
                0, $success ? '' : 'Unable to collect iostat sample (rc='.($rc ?? 1).")\n",
                [['fixture-iostat', 180]], $success ? [$raw] : [],
                $success ? [
                    ['/var/run/pmss/iostat', 0],
                    [PMSS_DISK_IOSTAT_HISTORY_LOG, FILE_APPEND],
                    [PMSS_DISK_IOSTAT_HISTORY_RAW_LOG, FILE_APPEND],
                ] : [],
                $success ? 1 : 0,
            ], $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_IOSTAT_CAPTURE' => json_encode($result)]));
        }
    }

    public function testParseLatestSampleUsesHeaderNames(): void
    {
        $raw = "Device r/s rMB/s rrqm/s %rrqm r_await rareq-sz w/s wMB/s wrqm/s %wrqm w_await wareq-sz d/s dMB/s drqm/s %drqm d_await dareq-sz f/s f_await aqu-sz %util\n"
            ."sda 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0 0\n"
            ."Device r/s rMB/s rrqm/s %rrqm r_await rareq-sz w/s wMB/s wrqm/s %wrqm w_await wareq-sz d/s dMB/s drqm/s %drqm d_await dareq-sz f/s f_await aqu-sz %util\n"
            ."grp1 1.10 2.20 0.00 0.00 12.50 128.00 3.30 4.40 0.00 0.00 34.25 256.00 0.00 0.00 0.00 0.00 0.00 0.00 0.10 0.20 1.25 88.80\n";

        $parsed = \pmssDiskIostatParseLatestSample($raw, 2, 123456);

        $this->assertSame([
            'iopsRead' => '1.10',
            'iopsWrite' => '3.30',
            'throughputRead' => '2.20',
            'throughputWrite' => '4.40',
            'diskAwait' => '12.50',
            'diskServiceTime' => '34.25',
            'diskUtil' => '88.80',
            'avgQueueSize' => '1.25',
            'diskQuantity' => 2,
            'time' => 123456,
        ], array_intersect_key($parsed, array_flip([
            'iopsRead', 'iopsWrite', 'throughputRead', 'throughputWrite', 'diskAwait',
            'diskServiceTime', 'diskUtil', 'avgQueueSize', 'diskQuantity', 'time',
        ])));
    }

    public function testParseLatestSampleKeepsLegacyAwaitFallbacks(): void
    {
        $raw = "Device r/s w/s rMB/s wMB/s avgqu-sz await svctm %util\n"
            ."grp1 5.00 6.00 7.00 8.00 0.50 9.90 10.10 11.10\n";

        $parsed = \pmssDiskIostatParseLatestSample($raw, 1, 123456);

        $this->assertSame([
            'diskAwait' => '9.90',
            'diskServiceTime' => '10.10',
            'avgQueueSize' => '0.50',
        ], array_intersect_key($parsed, array_flip(['diskAwait', 'diskServiceTime', 'avgQueueSize'])));
    }

    public function testParseLatestSampleReportsMissingHeader(): void
    {
        $this->assertThrowsRuntime(static function (): void {
            \pmssDiskIostatParseLatestSample("not iostat\n", 1, 123456);
        }, 'No iostat Device header found');
    }

    public function testWriteSnapshotFilesChecksEachOutput(): void
    {
        $root = $this->pmssMakeTempDir('pmss-iostat-write-');
        $path = $root.'/iostat';
        $historyPath = $root.'/iostat-history.log';
        $historyRawPath = $root.'/iostat-history-raw.log';
        $payload = ['iopsRead' => '1.00', 'diskQuantity' => 1, 'time' => 123456];

        $this->assertTrue(\pmssDiskIostatWriteSnapshotFiles($path, $payload, 'raw', $historyPath, $historyRawPath));
        $this->assertSame(serialize($payload), (string) file_get_contents($path));
        $this->assertStringContainsString(serialize($payload), (string) file_get_contents($historyPath));
        $this->assertStringContainsString("raw\n---\n", (string) file_get_contents($historyRawPath));

        $this->assertFalse(\pmssDiskIostatWriteSnapshotFiles($root.'/missing/iostat', $payload, 'raw'));
    }

    public function testWriteSnapshotFilesRejectsMalformedPathsBeforePublishing(): void
    {
        $root = $this->pmssMakeTempDir('pmss-iostat-path-write-');
        $paths = [$root.'/iostat', $root.'/history', $root.'/raw'];
        foreach ([0, 1, 2] as $index) {
            foreach (['', "bad\0path"] as $invalid) {
                $targets = $paths;
                $targets[$index] = $invalid;
                $this->pmssAssertNoPhpWarnings(function () use ($targets): void {
                    $this->assertFalse(\pmssDiskIostatWriteSnapshotFiles($targets[0], ['time' => 1], 'raw', $targets[1], $targets[2]));
                });
                foreach ($paths as $path) $this->assertFalse(file_exists($path));
            }
        }
    }

    public function testWriteSnapshotFilesRejectsRedirectedTargetsBeforePublishing(): void
    {
        $root = $this->pmssMakeTempDir('pmss-iostat-redirect-');
        $victim = $this->pmssWriteFile($root.'/victim', 'keep');
        $paths = [$root.'/iostat', $root.'/history', $root.'/raw'];
        $redirect = $root.'/redirect';
        $this->assertTrue(symlink($root, $redirect));
        foreach ([0, 1, 2] as $index) {
            foreach ([$root.'/linked-'.$index, $redirect.'/victim'] as $unsafe) {
                if (strpos($unsafe, '/linked-') !== false) $this->assertTrue(symlink($victim, $unsafe));
                $targets = $paths;
                $targets[$index] = $unsafe;
                $this->assertFalse(\pmssDiskIostatWriteSnapshotFiles($targets[0], ['time' => 1], 'raw', $targets[1], $targets[2]));
                $this->assertSame('keep', file_get_contents($victim));
                foreach ($paths as $path) $this->assertFalse(file_exists($path));
            }
        }
    }

    public function testWriteSnapshotFilesRejectsShortWritesAtEachOutput(): void
    {
        $script = <<<'PHP'
namespace DiskIostatWriteFixture;
function file_put_contents($path, $data, $flags = 0) {
    $index = $GLOBALS['writeIndex']++;
    return \file_put_contents($path, $index === $GLOBALS['shortIndex'] ? substr($data, 0, -1) : $data, $flags);
}
PHP;
        $script .= $this->pmssInlinePhpFileWriteCompleteShim();
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/diskIostat.php', 'DiskIostatWriteFixture');
        $script .= <<<'PHP'
[$paths, $GLOBALS['shortIndex']] = json_decode(getenv('PMSS_TEST_IOSTAT_WRITES'), true);
$GLOBALS['writeIndex'] = 0;
$ok = pmssDiskIostatWriteSnapshotFiles($paths[0], ['time' => 1], 'raw', $paths[1], $paths[2]);
echo json_encode([$ok, $GLOBALS['writeIndex'], array_map('file_exists', $paths)]);
PHP;
        foreach ([0, 1, 2, -1] as $shortIndex) {
            $root = $this->pmssMakeTempDir('pmss-iostat-short-write-');
            $paths = [$root.'/iostat', $root.'/history', $root.'/raw'];
            $expectedCalls = $shortIndex < 0 ? 3 : $shortIndex + 1;
            $this->assertSame([$shortIndex < 0, $expectedCalls, array_map(static function (int $index) use ($expectedCalls): bool {
                return $index < $expectedCalls;
            }, [0, 1, 2])], $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_IOSTAT_WRITES' => json_encode([$paths, $shortIndex])]));
        }
    }

    public function testDiscoveryRejectsMalformedPathsWithoutPhpWarnings(): void
    {
        $root = $this->pmssMakeTempDir('pmss-iostat-path-');
        $this->pmssEnsureDir($root.'/sda', 0755);
        foreach (['', "\0", "\0".$root, $root."\0", $root."\0/child"] as $path) {
            $this->pmssAssertNoPhpWarnings(function () use ($path): void {
                $this->assertSame([], \pmssDiskIostatDiscoverDevices($path));
            });
        }
        $this->assertSame(['sda'], \pmssDiskIostatDiscoverDevices($root));
    }

    public function testDeviceValidationRejectsTrailingAndEmbeddedControlBytes(): void
    {
        foreach (["sda\n", "\nsda", "sd\na", "sda\r", "sda\0", "sda\t", ''] as $device) {
            $this->assertFalse(\pmssDiskIostatDeviceNameIsSafe($device));
            $this->assertThrowsRuntime(static function () use ($device): void {
                \pmssDiskIostatBuildCommand([$device], '/usr/bin/iostat');
            }, 'Unsafe block device name for iostat');
        }
        foreach (['sda', 'nvme0n1', 'dm-0', 'disk.name', 'disk_name', 'disk+name'] as $device) {
            $this->assertTrue(\pmssDiskIostatDeviceNameIsSafe($device));
        }
    }

    public function testCommandRejectsNulExecutablePathsBeforeShellQuoting(): void
    {
        foreach (["\0", "\0iostat", "io\0stat", "iostat\0", "/usr/bin/iostat\0ignored"] as $binary) {
            $this->assertThrowsRuntime(static function () use ($binary): void {
                \pmssDiskIostatBuildCommand(['sda'], $binary);
            }, 'Unsafe iostat binary path');
        }
        // Quoting remains byte-compatible even for paths with shell punctuation.
        $this->assertSame("'/tmp/io stat' -xm 120 2 -g grp1 'sda' 2>&1", \pmssDiskIostatBuildCommand(['sda'], '/tmp/io stat'));
    }
}
