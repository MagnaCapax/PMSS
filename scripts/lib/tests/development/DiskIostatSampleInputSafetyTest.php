<?php
/** Guard scripts/lib/diskIostat/sample.php raw captures without running host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/diskIostat.php';

class DiskIostatSampleInputSafetyTest extends TestCase
{
    public function testCorruptCapturesCannotSupplyDiskOrCpuFields(): void
    {
        $disk = "Device r/s w/s\ngrp1 1 2\n";
        $cpu = "avg-cpu: %user %nice %system %iowait %steal %idle\n1 2 3 40 4 50\n";
        $nulls = array_fill_keys(['cpuIowaitPct', 'cpuBusyPct', 'cpuStealPct', 'cpuIdlePct'], null);
        // Include hidden edge bytes, damaged selectors, and corruption outside consumed columns.
        foreach (["\0".$disk.$cpu, $disk.$cpu."\0", "Device\0 r/s w/s\ngrp1 1 2\n".$cpu,
            "Device r/s w/s\ngr\0p1 1 2\n".$cpu, "Device r/s w/s\ngrp1 1\0 2\n".$cpu,
            $disk.$cpu."unrelated\0diagnostic\n", $disk.$cpu."avg-\0cpu: %idle\n0\n",
            "broken\0report\n".$disk.$cpu, $disk.$cpu.$disk."grp1 3 4\0\n"] as $raw) {
            $this->assertThrowsRuntime(static function () use ($raw): void {
                \pmssDiskIostatParseSampleFields($raw);
            }, 'No iostat Device header found');
            $this->assertSame($nulls, \pmssDiskIostatParseCpuFields($raw));
        }
    }

    public function testValidCapturesRetainLegacySelectionAndStringBytes(): void
    {
        $zero = ['iopsRead' => '0', 'iopsWrite' => '0', 'throughputRead' => '0', 'throughputWrite' => '0',
            'diskAwait' => '0', 'diskServiceTime' => '0', 'diskUtil' => '0', 'avgQueueSize' => '0'];
        // Preserve partial rows, duplicates, first-group selection and newer-column precedence.
        foreach ([
            [" Device\tr/s w/s \r\n grp1\t01 2.00 \r\n", ['iopsRead' => '01', 'iopsWrite' => '2.00']],
            ["Device r/s\ngrp1 0\ngrp1 9\n", []],
            ["Device r/s\ngrp1 9\nDevice w/s\ngrp1 2\n", ['iopsWrite' => '2']],
            ["Device r/s r/s\ngrp1 1 2\n", ['iopsRead' => '2']],
            ["Device r/s w/s\ngrp1 \n", []],
            ["Device await r_await svctm w_await avgqu-sz aqu-sz\ngrp1 1 2 3 4 5 6\n",
                ['diskAwait' => '2', 'diskServiceTime' => '4', 'avgQueueSize' => '6']],
        ] as [$raw, $fields]) {
            $this->assertSame(array_replace($zero, $fields), \pmssDiskIostatParseSampleFields($raw));
        }
        $this->assertSame(['cpuIowaitPct' => 40.0, 'cpuBusyPct' => 6.0, 'cpuStealPct' => 4.0, 'cpuIdlePct' => 50.0],
            \pmssDiskIostatParseCpuFields("avg-cpu: %user %nice %system %iowait %steal %idle\n90 0 0 1 0 9\n"
                ."avg-cpu: %idle %steal %iowait %system %nice %user\r\n50 4 40 3 2 1\r\n"));
    }

    public function testCorruptCaptureSkipsSupplementalProbesAndPublication(): void
    {
        // Inline the real parser and controller; every downstream host effect is a refusal.
        $script = <<<'PHP'
namespace DiskIostatSampleSafetyFixture;
class RuntimeException extends \RuntimeException {}
function pmssDiskIostatDiscoverDevices() { return ['sda']; }
function pmssDiskIostatSampleDevices($devices) { return $devices; }
function pmssDiskIostatBuildCommand($devices) { return 'fixture-iostat'; }
function is_readable($path) { throw new \RuntimeException('unexpected PSI probe'); }
function pmssSystemStatsIopingMs($path) { throw new \RuntimeException('unexpected latency probe'); }
function pmssReadRegularFileContents($path) { throw new \RuntimeException('unexpected contention probe'); }
function pmssProcMeminfoFieldsRead($path) { throw new \RuntimeException('unexpected memory probe'); }
function pmssPathTargetIsSafe($path, $directory, $missing) { throw new \RuntimeException('unexpected publication'); }
function pmssFileWriteComplete($path, $content, $flags = 0) { throw new \RuntimeException('unexpected write'); }
function copy($source, $target) { throw new \RuntimeException('unexpected copy'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/diskIostat.php', 'DiskIostatSampleSafetyFixture',
            ['diskIostat/sample.php', 'diskIostat/observe.php']);
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/testing/outputFixture.php', 'DiskIostatSampleSafetyFixture');
        $script .= <<<'PHP'
$calls = [];
$runner = static function ($command) use (&$calls) {
    $calls[] = $command;
    return "Device r/s\ngrp1 1\n\0";
};
echo json_encode([pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssDiskIostatMain', [$runner]), $calls]);
PHP;
        $this->assertSame([[0, "No iostat Device header found\n"], ['fixture-iostat']], $this->pmssRunInlinePhpJson($script));
    }
}
