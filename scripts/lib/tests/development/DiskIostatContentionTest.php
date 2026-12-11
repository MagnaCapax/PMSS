<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/diskIostat.php';

/** Hermetic fixtures for scripts/lib/diskIostat/observe.php and scripts/lib/diskIostat/sample.php. */
class DiskIostatContentionTest extends TestCase
{
    public function testCpuUsesLastReportAndHeaderNames(): void
    {
        $header = "avg-cpu: %user %nice %system %iowait %steal %idle\n";
        $expected = ['cpuIowaitPct' => 40.0, 'cpuBusyPct' => 6.0, 'cpuStealPct' => 4.0, 'cpuIdlePct' => 50.0];
        $this->assertSame($expected, \pmssDiskIostatParseCpuFields($header."90 0 0 1 0 9\nDevice r/s\ngrp1 1\n".$header."1 2 3 40 4 50\n"));
        $this->assertSame($expected, \pmssDiskIostatParseCpuFields("avg-cpu: %idle %steal %iowait %system %nice %user\r\n50 4 40 3 2 1\r\n"));
        $this->assertSame(['cpuIowaitPct' => 0.0, 'cpuBusyPct' => 0.0, 'cpuStealPct' => 0.0, 'cpuIdlePct' => 100.0],
            \pmssDiskIostatParseCpuFields($header."0 0 0 0 0 100\n"));
    }

    public function testMalformedOrMissingFinalCpuIsNullable(): void
    {
        $header = "avg-cpu: %user %nice %system %iowait %steal %idle\n";
        $nulls = array_fill_keys(['cpuIowaitPct', 'cpuBusyPct', 'cpuStealPct', 'cpuIdlePct'], null);
        foreach (['', 'Device r/s', $header, $header."1 2 3\n", $header."1 2 3 bad 4 50\n",
            "\0".$header."1 2 3 40 4 50\n", rtrim($header)."\0\n1 2 3 40 4 50\n",
            $header."1 2 3 101 4 50\n", $header."1 2 3 -1 4 50\n", $header."1 2 3 1e1 4 50\n",
            $header."1 2 3 40\0 4 50\n", $header."1 2 3 40 4 50\0\n", $header."1 2 3 40 4 50\n".$header] as $raw) {
            $this->assertSame($nulls, \pmssDiskIostatParseCpuFields($raw));
        }
    }

    public function testProcEvidenceIncludesSyncKindsAndRetainsZero(): void
    {
        $root = $this->pmssMakeTempDir('pmss-contention-');
        $this->pmssWriteFiles($root, ['pressure/io' => "some avg300=4.25\nfull avg300=1\n",
            'stat' => "cpu 1 2 3\nprocs_blocked 0\n", 'meminfo' => "Dirty: 128 kB\nWriteback: 0 kB\n"]);
        foreach (['resync', 'recovery', 'check', 'reshape', 'idle'] as $kind) {
            $this->pmssWriteFile($root.'/mdstat', $kind === 'idle' ? "md0 : active raid1\n" : " [=>...] $kind = 2.5%\n");
            $this->assertSame(['psiSomeAvg300' => 4.25, 'procsBlocked' => 0, 'dirtyKb' => 128,
                'writebackKb' => 0, 'mdSyncActive' => $kind !== 'idle'], \pmssDiskIostatReadContention($root));
        }
    }

    public function testMissingAndMalformedProcEvidenceStaysUnavailable(): void
    {
        $root = $this->pmssMakeTempDir('pmss-contention-missing-');
        $nulls = array_fill_keys(['psiSomeAvg300', 'procsBlocked', 'dirtyKb', 'writebackKb', 'mdSyncActive'], null);
        $this->assertSame($nulls, \pmssDiskIostatReadContention($root));
        foreach (['-1', 'bad', '1 extra', str_repeat('9', 30), "1\0"] as $value) {
            $this->pmssWriteFile($root.'/stat', 'procs_blocked '.$value."\n");
            $this->assertSame(null, \pmssDiskIostatReadContention($root)['procsBlocked']);
        }
        $this->pmssWriteFiles($root, ['pressure/io' => "some avg300=101\n", 'meminfo' => 'Dirty: '.str_repeat('9', 30)." kB\nWriteback: invalid\n"]);
        $this->assertSame($nulls, \pmssDiskIostatReadContention($root));
    }

    public function testCorruptProcRecordsCannotCertifyCountersOrIdleRaid(): void
    {
        $root = $this->pmssMakeTempDir('pmss-contention-corrupt-');
        $stat = "cpu 1 2 3\nprocs_blocked 7\n";
        $md = "md0 : active raid1\n [=>...] resync = 2.5%\n";
        $this->pmssWriteFiles($root, ['pressure/io' => "some avg300=4.25\n",
            'meminfo' => "Dirty: 128 kB\nWriteback: 0 kB\n"]);
        $expected = ['psiSomeAvg300' => 4.25, 'procsBlocked' => 7, 'dirtyKb' => 128,
            'writebackKb' => 0, 'mdSyncActive' => true];
        // Corruption before, inside, after, or outside a selected row invalidates its record.
        foreach (['stat' => [$stat, 'procsBlocked', "procs_blocked 7\0\n"],
            'mdstat' => [$md, 'mdSyncActive', "resync\0 = 2.5%\n"]] as $file => $case) {
            [$raw, $field, $corruptField] = $case;
            foreach (["\0".$raw, $raw."\0", $raw."unrelated\0record\n",
                substr_replace($raw, "\0", 2, 0), $corruptField,
                "unrelated\0record\n".$raw] as $corrupt) {
                $this->pmssWriteFiles($root, ['stat' => $stat, 'mdstat' => $md, $file => $corrupt]);
                $this->assertSame(array_replace($expected, [$field => null]), \pmssDiskIostatReadContention($root));
            }
        }
        // An inactive-looking damaged record must stay unknown rather than certify idle.
        foreach (["md0 : active raid1\0\n", "\0idle\n", "idle\n\0", "resy\0nc = 2.5%\n", "\0"] as $corrupt) {
            $this->pmssWriteFiles($root, ['stat' => $stat."\0", 'mdstat' => $corrupt]);
            $this->assertSame(array_replace($expected, ['procsBlocked' => null, 'mdSyncActive' => null]),
                \pmssDiskIostatReadContention($root));
        }
    }

    public function testValidProcRecordFormattingAndFirstCounterRemainUnchanged(): void
    {
        $root = $this->pmssMakeTempDir('pmss-contention-valid-');
        foreach ([["procs_blocked 0\n", 0], ["procs_blocked\t0007\r\n", 7],
            ["cpu 1 2 3\nprocs_blocked 2\nprocs_blocked 9\n", 2]] as $case) {
            [$stat, $blocked] = $case;
            $this->pmssWriteFiles($root, ['stat' => $stat, 'mdstat' => "md0 : active raid1\r\n"]);
            $this->assertSame(['psiSomeAvg300' => null, 'procsBlocked' => $blocked,
                'dirtyKb' => null, 'writebackKb' => null, 'mdSyncActive' => false], \pmssDiskIostatReadContention($root));
        }
    }
}
