<?php
/** Cover raw inventory rejection in scripts/lib/storageHealth/common.php without device probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/storageHealth/common.php';

class StorageHealthInventoryInputSafetyTest extends TestCase
{
    public function testNulInventoryReturnsNoDevicesBeforeNormalization(): void
    {
        $row = 'sda disk 1 FixtureModel FIXTURESER 1T';
        foreach ([
            "\0".$row, $row."\0", " \t\0".$row."\0\t ",
            "sd\0a disk 1 FixtureModel FIXTURESER 1T",
            "sda di\0sk 1 FixtureModel FIXTURESER 1T",
            "sda disk 1 Fixture\0Model FIXTURESER 1T",
            "sda disk 1 FixtureModel FIXTURE\0SER 1T",
            "sda disk 1 FixtureModel FIXTURESER 1\0T",
            "\0", " \0 \r\n",
        ] as $corrupt) {
            $this->assertSame([], \pmssStorageHealthDiskInventoryFromLsblk($corrupt));
            // An intact neighbouring row cannot certify a corrupt command observation.
            $this->assertSame([], \pmssStorageHealthDiskInventoryFromLsblk(
                $row."\n".$corrupt."\n".$row
            ));
        }
    }

    public function testCleanInventoryRetainsWhitespaceMetadataAndEncounterOrder(): void
    {
        $this->assertSame([
            ['path' => '/dev/dm-0', 'kname' => 'dm-0', 'rota' => 0,
                'model' => 'Fixture Mapper', 'serial' => 'FIXTUREDM', 'size' => '2T'],
            ['path' => '/dev/cciss!c0d0', 'kname' => 'cciss!c0d0', 'rota' => 1,
                'model' => 'Fixture Array', 'serial' => 'FIXTURECC', 'size' => '3T'],
        ], \pmssStorageHealthDiskInventoryFromLsblk(
            " \tdm-0\tdisk 0 Fixture Mapper FIXTUREDM 2T \r\n"
            ."loop0 disk 0 Fixture Loop FIXTURELOOP 1G\r\n"
            ."sda part 0 Fixture Partition FIXTUREPART 1G\r\n"
            ."cciss!c0d0 disk 1 Fixture Array FIXTURECC 3T\t\r\n\r\n"
        ));
        foreach (['', " \t\r\n", 'incomplete row'] as $empty) {
            $this->assertSame([], \pmssStorageHealthDiskInventoryFromLsblk($empty));
        }
    }

    public function testMalformedRotationalFlagsCannotInventDiskClasses(): void
    {
        $first = 'sda disk 1 Fixture HDD FIXTUREHDD 1T';
        $last = 'nvme0n1 disk 0 Fixture SSD FIXTURESSD 2T';
        $expected = [
            ['path' => '/dev/sda', 'kname' => 'sda', 'rota' => 1,
                'model' => 'Fixture HDD', 'serial' => 'FIXTUREHDD', 'size' => '1T'],
            ['path' => '/dev/nvme0n1', 'kname' => 'nvme0n1', 'rota' => 0,
                'model' => 'Fixture SSD', 'serial' => 'FIXTURESSD', 'size' => '2T'],
        ];
        foreach (['-1', '2', '00', '01', '0.0', '1.0', '+1', '-0', '1e0',
            'true', 'false', 'unknown', '1suffix', str_repeat('9', 400)] as $flag) {
            $corrupt = "sdb disk {$flag} Fixture Model FIXTURESER 3T";
            $this->assertSame([], \pmssStorageHealthDiskInventoryFromLsblk($corrupt), $flag);
            // A corrupt row cannot change valid neighbours or their encounter order.
            $this->assertSame($expected, \pmssStorageHealthDiskInventoryFromLsblk(
                $first."\n".$corrupt."\n".$last
            ), $flag);
        }
    }

    public function testCommandReaderRejectsMalformedCaptureFieldsWithoutConversions(): void
    {
        $script = 'namespace StorageInventoryResultFixture; require_once '.
            var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function pmssCommandCapture($command, $timeout) {
    $GLOBALS['captures'][] = [$command, $timeout];
    return $GLOBALS['result'];
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/storageHealth/common.php', 'StorageInventoryResultFixture');
        $script .= <<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
$row = 'sda disk 1 FixtureModel FIXTURESER 1T';
$object = \pmssTestingStringableValue('', new \RuntimeException('Unexpected conversion'));
$stream = fopen('php://memory', 'r+');
$badFields = [null, false, true, 0, 0.0, [], $object, $stream];
$cases = [null, false, true, 0, 0.0, 'result', $object, $stream, [],
    ['rc' => 0], ['stdout' => $row]];
foreach ([null, false, true, 0.0, 0.5, -0.5, '0', 'success', '', [], $object, $stream] as $status) {
    $cases[] = ['rc' => $status, 'stdout' => $row];
}
foreach ($badFields as $output) $cases[] = ['rc' => 0, 'stdout' => $output];
$rows = [];
foreach ($cases as $result) {
    $captures = [];
    $rows[] = [pmssStorageHealthDiskInventoryRead() === [],
        $captures === [['lsblk -dn -o KNAME,TYPE,ROTA,MODEL,SERIAL,SIZE', 30]]];
}
// stderr is unused: even non-string diagnostics cannot invalidate a valid inventory.
$disk = ['path' => '/dev/sda', 'kname' => 'sda', 'rota' => 1,
    'model' => 'FixtureModel', 'serial' => 'FIXTURESER', 'size' => '1T'];
foreach (array_merge([['rc' => 0, 'stdout' => $row]], array_map(static function ($stderr) use ($row) {
    return ['rc' => 0, 'stdout' => $row, 'stderr' => $stderr];
}, $badFields)) as $result) {
    $captures = [];
    $rows[] = [pmssStorageHealthDiskInventoryRead() === [$disk],
        $captures === [['lsblk -dn -o KNAME,TYPE,ROTA,MODEL,SERIAL,SIZE', 30]]];
}
fclose($stream);
restore_error_handler();
echo json_encode($rows);
PHP;
        foreach ($this->pmssRunInlinePhpJson($script) as $index => $observations) {
            $this->assertSame([true, true], $observations, 'capture '.$index);
        }
    }

    public function testCommandReaderKeepsFailureResultsAndExactCaptureArguments(): void
    {
        $script = <<<'PHP'
namespace StorageInventoryInputFixture;
function pmssCommandCapture($command, $timeout) {
    $GLOBALS['captures'][] = [$command, $timeout];
    return $GLOBALS['result'];
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/storageHealth/common.php', 'StorageInventoryInputFixture');
        $script .= <<<'PHP'
$row = 'sda disk 1 FixtureModel FIXTURESER 1T';
$GLOBALS['captures'] = [];
$entries = [];
// A successful process can still return corrupt data; failed partial data stays unavailable.
foreach ([[0, $row], [0, "\0".$row], [0, $row."\0"], [0, ''],
    [1, $row], [75, $row], [124, $row]] as [$rc, $stdout]) {
    $GLOBALS['result'] = ['rc' => $rc, 'stdout' => $stdout, 'stderr' => 'fixture diagnostic'];
    $entries[] = pmssStorageHealthDiskInventoryRead();
}
echo json_encode([$entries, $GLOBALS['captures']]);
PHP;
        $disk = ['path' => '/dev/sda', 'kname' => 'sda', 'rota' => 1,
            'model' => 'FixtureModel', 'serial' => 'FIXTURESER', 'size' => '1T'];
        $this->assertSame([
            [[$disk], [], [], [], [], [], []],
            array_fill(0, 7, ['lsblk -dn -o KNAME,TYPE,ROTA,MODEL,SERIAL,SIZE', 30]),
        ], $this->pmssRunInlinePhpJson($script));
    }
}
