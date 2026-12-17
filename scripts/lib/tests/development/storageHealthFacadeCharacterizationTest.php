<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/storageHealth.php';

final class StorageHealthFacadeCharacterizationTest extends TestCase
{
    public function testSmartAndRaidPayloadSnapshot(): void
    {
        $smart = static function (string $health, int $temperature, int $rota = 1, ?array $previous = null, string $extra = ''): array {
            $out = ($health === '' ? '' : 'SMART Health Status: '.$health)."\nCurrent Drive Temperature: {$temperature} C\nElements in grown defect list: 0\n".$extra;
            return \pmssStorageHealthParseSmartctlOutput($out, ['path' => '/dev/sda', 'rota' => $rota], $previous, '2025-01-01T00:00:00+00:00');
        };
        $expect = function (array $entry, string $severity, array $flags, string $label): void {
            $this->assertSame([$severity, $severity === 'ok'], [$entry['severity'], $entry['ok']], $label);
            foreach ($flags as $flag) $this->assertTrue(in_array($flag, $entry['flags'], true), $label.': flag '.$flag);
        };

        // A passed health check is fine; any failed, bad or missing one is not.
        foreach (['OK', 'PASSED'] as $health) $expect($smart($health, 30), 'ok', [], 'health '.$health);
        foreach (['FAILED', 'BAD', 'OK FAIL'] as $health) $expect($smart($health, 30), 'fail', ['health_not_ok'], 'health '.$health);
        $expect($smart('', 30), 'warn', ['health_unknown'], 'no health line');
        // Heat: a spinning disk warns from 50, a solid state one from 70.
        $expect($smart('OK', 49, 1), 'ok', [], 'hdd 49');
        $expect($smart('OK', 50, 1), 'warn', ['hot_hdd'], 'hdd 50');
        $expect($smart('OK', 69, 0), 'ok', [], 'ssd 69');
        $expect($smart('OK', 70, 0), 'warn', ['hot_ssd'], 'ssd 70');
        // Growth of the link error counter is only informational; a grown defect list is a warning.
        $expect($smart('OK', 30, 1, ['link_errors' => 2], "Non-medium error count: 5\n"), 'ok', ['link_errors_increase'], 'link errors grew');
        $expect($smart('OK', 30, 1, ['link_errors' => 5], "Non-medium error count: 5\n"), 'ok', [], 'link errors steady');
        $grown = \pmssStorageHealthParseSmartctlOutput("SMART Health Status: OK\nElements in grown defect list: 3\n", ['path' => '/dev/sda', 'rota' => 1], ['reallocated' => 1], '2025-01-01T00:00:00+00:00');
        $expect($grown, 'warn', ['reallocated_sectors', 'reallocated_increase'], 'grown defects');

        // RAID: a missing member is a failure, a running rebuild is flagged and named.
        $raid = static function (string $detail, string $activity = ''): array {
            return \pmssStorageHealthRaidEntriesParse("md0 : active raid1 {$detail}".($activity === '' ? '' : "\n {$activity} = 10.0% finish=2min speed=100K/sec"), '2025-01-01T00:00:00+00:00')[0];
        };
        $expect($raid('[2/2] [UU]'), 'ok', [], 'healthy array');
        $expect($raid('[2/1] [U_]'), 'fail', ['degraded'], 'degraded array');
        foreach (['check', 'resync', 'recovery', 'reshape'] as $operation) {
            $entry = $raid('[2/2] [UU]', $operation);
            $expect($entry, 'warn', ['rebuild_in_progress'], 'array '.$operation);
            $this->assertSame($operation, $entry['operation']);
        }
    }
    public function testDiskInventoryParserMatchesSharedLsblkShape(): void
    {
        $lsblk = "sda disk 0 Samsung SSD SN123 1.8T\n"
            ."loop0 loop 0 Loop Dev L0 1G\n"
            ."ram0 disk 0 Ram Disk R0 64M\n"
            ."nvme0n1 disk 0 Samsung 980 PRO S6XYZ 3.5T\n";

        $this->assertSame(
            [
                ['path' => '/dev/sda', 'kname' => 'sda', 'rota' => 0, 'model' => 'Samsung SSD', 'serial' => 'SN123', 'size' => '1.8T'],
                ['path' => '/dev/nvme0n1', 'kname' => 'nvme0n1', 'rota' => 0, 'model' => 'Samsung 980 PRO', 'serial' => 'S6XYZ', 'size' => '3.5T'],
            ],
            \pmssStorageHealthDiskInventoryFromLsblk($lsblk)
        );
    }

    public function testDiskInventoryParserRejectsUnsafeKernelNames(): void
    {
        $lsblk = "../sda disk 0 Bad Traversal BAD 1T\n"
            ."sdb/evil disk 0 Bad Slash BAD 1T\n"
            ."sdc\\evil disk 0 Bad Backslash BAD 1T\n"
            .". disk 0 Bad Dot BAD 1T\n"
            .'$(id) disk 0 Bad Shell BAD 1T'."\n"
            ."semi;colon disk 0 Bad Semicolon BAD 1T\n"
            ."pipe|name disk 0 Bad Pipe BAD 1T\n"
            .'back`tick disk 0 Bad Backtick BAD 1T'."\n"
            ."dm-0 disk 0 MapperVol DMSER 1T\n"
            ."cciss!c0d0 disk 1 SmartArray HPSER 1T\n";

        $this->assertSame(
            [
                ['path' => '/dev/dm-0', 'kname' => 'dm-0', 'rota' => 0, 'model' => 'MapperVol', 'serial' => 'DMSER', 'size' => '1T'],
                ['path' => '/dev/cciss!c0d0', 'kname' => 'cciss!c0d0', 'rota' => 1, 'model' => 'SmartArray', 'serial' => 'HPSER', 'size' => '1T'],
            ],
            \pmssStorageHealthDiskInventoryFromLsblk($lsblk)
        );
    }

    public function testPureDeviceParsingKeepsCompleteRecordsWithoutLoadingProbes(): void
    {
        $output = $this->pmssRunRepoInlinePhpRequire('scripts/lib/storageHealth/deviceParse.php', <<<'PHP'
$disk = ['path' => '/fixture/device', 'kname' => 'fixture'];
echo json_encode([
    pmssStorageHealthParseSmartctlOutput('Device is in STANDBY', $disk, null, 'fixture'),
    pmssStorageHealthParseNvmeOutput('unknown output', $disk, null, 'fixture'),
]);
PHP
        );
        $base = ['timestamp' => 'fixture', 'kind' => 'smart', 'device' => '/fixture/device',
            'kname' => 'fixture', 'model' => '', 'serial' => '', 'rota' => 1, 'size' => ''];
        $this->assertSame([
            $base + ['metrics' => ['health' => 'STANDBY', 'reallocated' => null, 'pending' => null,
                'udma_crc' => null, 'temp_c' => null, 'power_on_hours' => null, 'link_errors' => null],
                'flags' => ['standby'], 'severity' => 'ok', 'ok' => true],
            array_replace($base, ['kind' => 'nvme', 'rota' => 0]) + ['metrics' => [
                'critical_warnings' => null, 'temperature' => null, 'media_errors' => null,
                'num_err_log_entries' => null, 'percentage_used' => null],
                'flags' => [], 'severity' => 'ok', 'ok' => true],
        ], json_decode($output, true));
    }

    public function testReportKeepsMixedKindEncounterOrder(): void
    {
        $base = ['timestamp' => '2025-01-01T00:00:00+00:00'];
        $entries = [ // scripts/lib/storageHealth/report.php keeps NVMe and SMART in encounter order.
            $base + ['kind' => 'raid', 'array' => 'md0', 'severity' => 'warn'],
            $base + ['kind' => 'nvme', 'device' => '/dev/nvme0n1', 'severity' => 'fail'],
            $base + ['kind' => 'fs', 'device' => '/', 'severity' => 'ok'],
            $base + ['kind' => 'smart', 'device' => '/dev/sda', 'severity' => 'ok'],
        ];
        $jsonPath = $this->pmssMakeTempFile('pmss-storage-grouping-');
        $this->pmssAppendFixtureLines($jsonPath, $entries);
        $expected = implode('', array_map(static function (array $entry): string { return json_encode($entry, JSON_UNESCAPED_SLASHES).PHP_EOL; }, [$entries[1], $entries[3], $entries[0], $entries[2]]));
        $this->assertSame($expected, $this->pmssRunRepoPhpScript('scripts/storageHealth.php', ['--json', $jsonPath, '--raw']));
    }
}
