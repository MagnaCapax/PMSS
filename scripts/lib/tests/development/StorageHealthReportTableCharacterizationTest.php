<?php
/** Characterize exact storage table bytes across disk, RAID and filesystem sections. */
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/storageHealth/reportTable.php';

final class StorageHealthReportTableCharacterizationTest extends TestCase
{
    /** A captured child stdout fixes non-TTY output regardless of the test runner's terminal. */
    private function tableOutput(array $disks, array $raid, array $fs = []): string
    {
        $script = 'require '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).'; require '
            .var_export(dirname(__DIR__, 2).'/runtime.php', true).'; require '
            .var_export(dirname(__DIR__, 2).'/storageHealth/reportTable.php', true).';'
            .'[, $output] = pmssTestingStdoutCapture("pmssStorageHealthPrintTable", '.var_export([$disks, $raid, 'fixture', '/fixture/history.jsonl', $fs], true).'); echo json_encode([$output]);';
        return $this->pmssRunInlinePhpJson($script)[0];
    }

    public function testEverySectionRetainsHeadersWidthsCellsAndBlankLines(): void
    {
        $disks = [
            ['kname' => 'sdz', 'severity' => 'ok', 'model' => 'Fixture HDD', 'size' => '2T',
                'metrics' => ['health' => 'PASSED', 'temp_c' => 34, 'reallocated' => 0, 'pending' => 0, 'udma_crc' => 3]],
            ['kind' => 'nvme', 'kname' => 'nvme0n1', 'severity' => 'fail', 'model' => 'Fixture NVMe', 'size' => '1T',
                'metrics' => ['temperature' => 72, 'media_errors' => 2, 'percentage_used' => 95], 'flags' => ['hot_nvme']],
        ];
        $raid = [['array' => 'md0', 'level' => 'raid1', 'state' => 'active', 'detail' => '[2/1] [U_]',
            'severity' => 'fail', 'message' => 'Fixture recovery risk']];
        $fs = [['device' => '/home', 'severity' => 'warn', 'metrics' => [
            'free_bytes' => 1500000000, 'free_percent' => 9.5, 'inode_free_percent' => 8.0], 'flags' => ['low_free_space']]];
        // Explicit legacy formats lock bytes; expected rows do not call the new cell projection.
        $diskFormat = "%-4s %-4s %-5s %-5s %-12s %-10s %-5s %-7s %-6s %-6s %s\n";
        $raidFormat = "%-4s %-4s %-6s %-6s %-10s %s\n";
        $fsFormat = "%-4s %-4s %-7s %-10s %-7s %-7s %s\n";
        $title = 'Storage health (latest snapshot fixture)';
        $diskHeader = sprintf($diskFormat, 'MARK', 'SEV', 'DEV', 'SIZE', 'MODEL', 'HEALTH', 'TEMP', 'REALLOC', 'PEND', 'LINK', 'FLAGS');
        $expected = $title."\n".str_repeat('=', strlen($title))."\n\nSummary: 1 ok, 1 warn, 2 fail\n\nDisks\n-----\n"
            .$diskHeader.str_repeat('-', strlen(rtrim($diskHeader)))."\n"
            .sprintf($diskFormat, 'XX', 'FAIL', 'nvme0n1', '1T', 'Fixture NVMe', 'NVME', '72C', '-', '2', '95', 'hot_nvme')
            .sprintf($diskFormat, 'OK', 'OK', 'sdz', '2T', 'Fixture HDD', 'PASSED', '34C', '0', '0', '3', '')
            ."\nMD RAID\n-------\n".sprintf($raidFormat, 'MARK', 'SEV', 'ARRAY', 'LEVEL', 'STATE', 'DETAIL')
            .str_repeat('-', 72)."\n".sprintf($raidFormat, 'XX', 'FAIL', 'md0', 'raid1', 'active', '[2/1] [U_]')
            ."     Fixture recovery risk\n\nFilesystem space\n----------------\n"
            .sprintf($fsFormat, 'MARK', 'SEV', 'MOUNT', 'FREE', 'FREE%', 'INODE%', 'FLAGS')
            .str_repeat('-', 60)."\n".sprintf($fsFormat, '!!', 'WARN', '/home', '1.5 GB', '9.5%', '8%', 'low_free_space')
            ."\nJSONL: /fixture/history.jsonl\n";
        $this->assertSame($expected, $this->tableOutput($disks, $raid, $fs));
    }

    public function testEmptyAndUnknownSectionsKeepFallbacks(): void
    {
        $title = 'Storage health (latest snapshot fixture)';
        $this->assertSame($title."\n".str_repeat('=', strlen($title))
            ."\n\nSummary: 0 ok, 0 warn, 0 fail\n\nJSONL: /fixture/history.jsonl\n", $this->tableOutput([], []));
        $output = $this->tableOutput([], [['severity' => 'future']],
            [['metrics' => 'malformed', 'message' => 'must not print']]);
        $this->assertStringContainsAndOmitsStrings(['Summary: 0 ok, 2 warn, 0 fail', '?    FUTURE', '!!   WARN'],
            ['must not print', 'Disks'], $output);
    }

    public function testWideModelsAndNonIntegerMetricsKeepLegacyProjection(): void
    {
        // scripts/lib/storageHealth/reportRows.php preserves the existing table's truncation and nullable cells.
        $entry = ['device' => '/dev/fixture', 'model' => str_repeat('M', 40), 'metrics' => [
            'health' => 'LONG HEALTH STATUS', 'temp_c' => '40', 'pending' => 0, 'link_errors' => null, 'udma_crc' => 2]];
        $this->assertSame(['/dev/fixture', '', str_repeat('M', 34), 'LONG HEALT', '-', '-', '0', '2', ''],
            \pmssStorageHealthReportRow($entry, 'smart', 34));
        $this->assertSame(['', '-', '-', '-', ''], \pmssStorageHealthReportRow(['metrics' => false], 'fs', 12));
        $this->assertSame(['', '', '', ''], \pmssStorageHealthReportRow([], 'raid', 12));
        foreach ([null, 1.5, '1', false] as $value) $this->assertSame('-', \pmssStorageHealthReportInt($value, 'C'));
        $this->assertSame('0C', \pmssStorageHealthReportInt(0, 'C'));
    }
}
