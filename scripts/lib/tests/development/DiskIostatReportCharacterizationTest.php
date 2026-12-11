<?php
/** Characterize scripts/lib/diskIostat/sample.php report selection and distinct value policies. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/diskIostat.php';

class DiskIostatReportCharacterizationTest extends TestCase
{
    private const CPU_HEADER = "avg-cpu: %user %nice %system %iowait %steal %idle\n";
    private const CPU_NULLS = ['cpuIowaitPct' => null, 'cpuBusyPct' => null, 'cpuStealPct' => null, 'cpuIdlePct' => null];
    private const DISK_ZERO = ['iopsRead' => '0', 'iopsWrite' => '0', 'throughputRead' => '0', 'throughputWrite' => '0',
        'diskAwait' => '0', 'diskServiceTime' => '0', 'diskUtil' => '0', 'avgQueueSize' => '0'];

    public function testInterleavedReportsKeepIndependentHeadersAndFirstRows(): void
    {
        $raw = self::CPU_HEADER."90 0 0 1 0 9\nDevice r/s\ngrp1 999\n"
            ." avg-cpu: %idle %steal %iowait %system %nice %user\r\n\t \r\n50 4 40 3 2 1\r\n99 0 0 0 0 1\n"
            ."Device w/s r/s r/s await r_await\nsda 8 8 8 8 8\n grp1 2.00 3 01 9 4\n grp1 99 99 99 99 99\n";
        $this->assertSame(array_replace(self::DISK_ZERO, ['iopsRead' => '01', 'iopsWrite' => '2.00', 'diskAwait' => '4']),
            \pmssDiskIostatParseSampleFields($raw));
        $this->assertSame(['cpuIowaitPct' => 40.0, 'cpuBusyPct' => 6.0, 'cpuStealPct' => 4.0, 'cpuIdlePct' => 50.0],
            \pmssDiskIostatParseCpuFields($raw));
    }

    public function testDiskCellsRetainBytesRatherThanCpuNumericPolicy(): void
    {
        foreach (['bad', '-1', '1e2', '101', '1..2', '000.50'] as $value) {
            $raw = "Device r/s await\ngrp1 {$value} {$value}\n".self::CPU_HEADER."1 2 3 {$value} 4 50\n";
            $this->assertSame(array_replace(self::DISK_ZERO, ['iopsRead' => $value, 'diskAwait' => $value]),
                \pmssDiskIostatParseSampleFields($raw));
            $this->assertSame($value === '000.50'
                ? ['cpuIowaitPct' => 0.5, 'cpuBusyPct' => 6.0, 'cpuStealPct' => 4.0, 'cpuIdlePct' => 50.0] : self::CPU_NULLS,
                \pmssDiskIostatParseCpuFields($raw));
        }
    }

    public function testCpuTakesFirstNonemptyRowEvenWhenItIsNotNumeric(): void
    {
        foreach (["# comment\n", "Device r/s\n", "grp1 1\n", "\f\n", "1 2 3\n"] as $first) {
            $this->assertSame(self::CPU_NULLS,
                \pmssDiskIostatParseCpuFields(self::CPU_HEADER." \t\r\n".$first."1 2 3 40 4 50\n"));
        }
        // A form feed is not trimmed away by PHP; it consumes the first CPU row.
        $this->assertSame(['cpuIowaitPct' => 40.0, 'cpuBusyPct' => 6.0, 'cpuStealPct' => 4.0, 'cpuIdlePct' => 50.0],
            \pmssDiskIostatParseCpuFields(self::CPU_HEADER." \t\r\n1 2 3 40 4 50\n"));
    }

    public function testFinalHeadersInvalidateEarlierCompleteReports(): void
    {
        $complete = "Device r/s\ngrp1 9\n".self::CPU_HEADER."1 2 3 40 4 50\n";
        foreach ([self::CPU_HEADER, self::CPU_HEADER."1 2 3\n", "avg-cpu:\n"] as $last) {
            $this->assertSame(self::CPU_NULLS, \pmssDiskIostatParseCpuFields($complete.$last));
            $this->assertSame(array_replace(self::DISK_ZERO, ['iopsRead' => '9']), \pmssDiskIostatParseSampleFields($complete.$last));
        }
        foreach (["Device w/s\n", "Device w/s\ngrp1\n"] as $last) {
            $this->assertThrowsRuntime(static function () use ($complete, $last): void {
                \pmssDiskIostatParseSampleFields($complete.$last);
            }, 'No grp1 line after iostat header');
        }
    }

    public function testPartialDiskRowsAndBareHeadersRetainTheirSelectionRules(): void
    {
        foreach (["Device r/s\ngrp1 \n", "Device r/s\ngrp1\t\n", "Device r/s\ngrp1 0\n"] as $raw) {
            $this->assertSame(self::DISK_ZERO, \pmssDiskIostatParseSampleFields($raw));
        }
        foreach (["Device\ngrp1 1\n", "Device \ngrp1 1\n", "device r/s\ngrp1 1\n", ''] as $raw) {
            $this->assertThrowsRuntime(static function () use ($raw): void {
                \pmssDiskIostatParseSampleFields($raw);
            }, 'No iostat Device header found');
        }
    }

    public function testDuplicateCpuColumnsAndBusyOverflowRemainIndependent(): void
    {
        $this->assertSame(['cpuIowaitPct' => 40.0, 'cpuBusyPct' => 6.0, 'cpuStealPct' => 4.0, 'cpuIdlePct' => 50.0],
            \pmssDiskIostatParseCpuFields("avg-cpu: %user %nice %system %iowait %steal %idle %idle\n1 2 3 40 4 0 50\n"));
        $this->assertSame(['cpuIowaitPct' => 1.0, 'cpuBusyPct' => null, 'cpuStealPct' => 0.0, 'cpuIdlePct' => 0.0],
            \pmssDiskIostatParseCpuFields(self::CPU_HEADER."100 1 0 1 0 0\n"));
    }

    public function testCorruptionOutsideConsumedRowsInvalidatesBothReports(): void
    {
        $raw = "Device r/s\ngrp1 1\n".self::CPU_HEADER."1 2 3 40 4 50\n";
        foreach (["\0".$raw, $raw."\0", $raw."ignored\0diagnostic\n", str_replace('grp1', "gr\0p1", $raw),
            str_replace('%idle', "%idle\0", $raw)] as $corrupt) {
            $this->assertSame(self::CPU_NULLS, \pmssDiskIostatParseCpuFields($corrupt));
            $this->assertThrowsRuntime(static function () use ($corrupt): void {
                \pmssDiskIostatParseSampleFields($corrupt);
            }, 'No iostat Device header found');
        }
    }
}
