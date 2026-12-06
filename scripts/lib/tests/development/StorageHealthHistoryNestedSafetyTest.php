<?php
/** Guard consumed nested report values in scripts/lib/storageHealth/common.php before history replacement. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageHealthHistoryNestedSafetyTest extends TestCase
{
    public function testMalformedNestedValuesRetainHistoryWithoutConversionOrConsumption(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('nested', static function ($containers) {
    $rows = [];
    foreach ($containers as $value) {
        foreach (['smart', 'nvme', 'fs'] as $kind) {
            $fields = $kind === 'smart' ? ['flags', 'health']
                : ($kind === 'fs' ? ['flags', 'free_bytes', 'free_percent', 'inode_free_percent'] : ['flags']);
            foreach ($fields as $field) {
                $first = ['kind' => $kind, 'device' => '/fixture/device', 'timestamp' => 'fixture'];
                $bad = $field === 'flags' ? $first + ['flags' => ['kept', $value]]
                    : $first + ['metrics' => [$field => $value]];
                $later = ['kind' => 'raid', 'array' => 'md0'];
                $GLOBALS['entries'] = [$first, $bad, array_replace($bad, ['device' => '/fixture/other']), $later];
                [$history, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthReadLastEntries', ['/fixture/history.jsonl']);
                $rows[] = [$history === [$kind.'::/fixture/device' => $first, 'raid::md0' => $later],
                    $events === [['read', '/fixture/history.jsonl']]];
                // A later usable record must still replace the retained entry in encounter order.
                $last = $first + ['flags' => ['fixture']];
                $GLOBALS['entries'] = [$first, $bad, $last];
                $rows[] = pmssStorageHealthReadLastEntries('/fixture/history.jsonl') === [$kind.'::/fixture/device' => $last];
            }
        }
    }
    return $rows;
}));
PHP;
        $expected = [];
        for ($case = 0; $case < 63; ++$case) {
            $expected[] = [true, true];
            $expected[] = true;
        }
        $this->assertSame([$expected, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testNonnumericFilesystemBytesCannotReplaceUsableHistory(): void
    {
        $script = $this->fixture().<<<'PHP'
$first = ['kind' => 'fs', 'device' => '/fixture/mount'];
$rows = [];
foreach (['', 'not-a-number', '1GB', '12suffix', '0x10', '1 2'] as $value) {
    $GLOBALS['entries'] = [$first, $first + ['metrics' => ['free_bytes' => $value]]];
    $rows[] = pmssStorageHealthReadLastEntries('/fixture/history.jsonl') === ['fs::/fixture/mount' => $first];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 6, true), $this->pmssRunInlinePhpJson($script));
    }

    public function testCompatibleNestedValuesKeepRecordsOrderAndTableCells(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['smart', 'nvme', 'fs'] as $kind) {
    foreach ([[], ['flags' => null], ['flags' => 'ignored'], ['metrics' => null], ['metrics' => 'ignored'],
        ['flags' => [null, '', false, true, 0, 1.5, 'fixture']],
        ['metrics' => ['health' => null, 'free_bytes' => null, 'free_percent' => null]],
        ['metrics' => ['health' => true, 'free_bytes' => false, 'free_percent' => 0, 'inode_free_percent' => 1.5]],
        ['metrics' => ['health' => 'PASSED', 'free_bytes' => '1000000000', 'free_percent' => '10', 'inode_free_percent' => '90']],
        ['metrics' => ['health' => 42, 'free_bytes' => -1.5, 'free_percent' => true, 'inode_free_percent' => false]]] as $fields) {
        $first = ['kind' => $kind, 'device' => '/fixture/device'];
        $last = $first + $fields + ['extension' => ['kept' => []]];
        $later = ['kind' => 'raid', 'array' => 'md0'];
        $GLOBALS['entries'] = [$first, $later, $last];
        $history = pmssStorageHealthReadLastEntries('/fixture/history.jsonl');
        $rows[] = $history === [$kind.'::/fixture/device' => $last, 'raid::md0' => $later];
    }
}
// Non-consumed metric fields and RAID flags remain opaque extension data.
foreach (['smart', 'nvme', 'raid', 'unknown'] as $kind) {
    $entry = ['kind' => $kind, 'device' => '/fixture/device', 'metrics' => ['free_bytes' => [],
        'free_percent' => [], 'inode_free_percent' => [], 'extension' => []]];
    if ($kind !== 'smart') $entry['metrics']['health'] = [];
    if ($kind === 'raid' || $kind === 'unknown') $entry['flags'] = [[]];
    $GLOBALS['entries'] = [$entry];
    $rows[] = pmssStorageHealthReadLastEntries('/fixture/history.jsonl') === [$kind.'::/fixture/device' => $entry];
}
// Pin rendered cells independently, including mixed scalar flags and numeric-string division.
$entry = ['kind' => 'fs', 'device' => '/fixture/mount', 'flags' => ['kept', 0],
    'metrics' => ['free_bytes' => '1000000000', 'free_percent' => '10', 'inode_free_percent' => '90']];
$GLOBALS['entries'] = [$entry];
$history = pmssStorageHealthReadLastEntries('/fixture/history.jsonl');
$cells = \pmssStorageHealthReportRow($history['fs::/fixture/mount'], 'fs', 12);
$entry = ['kind' => 'smart', 'device' => '/dev/fixture0', 'metrics' => ['health' => true],
    'flags' => [null, '', false, true, 0, 1.5, 'fixture']];
$GLOBALS['entries'] = [$entry];
$history = pmssStorageHealthReadLastEntries('/fixture/history.jsonl');
echo json_encode([$rows, $cells, \pmssStorageHealthReportRow($history['smart::/dev/fixture0'], 'smart', 12)]);
PHP;
        $this->assertSame([array_fill(0, 34, true), ['/fixture/mount', '1 GB', '10%', '90%', 'kept,0'],
            ['/dev/fixture0', '', '', '1', '-', '-', '-', '-', ',,,1,0,1.5,fixture']],
            $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept JSONL traversal and promote warnings; report projections remain the real implementation. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('StorageHistoryNestedFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageHealth/reportRows.php'), true).';'.<<<'PHP'
function pmssJsonLineFileEach($path, $handler) {
    observe(['read', $path]);
    foreach ($GLOBALS['entries'] as $entry) $handler($entry);
    return true;
}
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageHealth/common.php', 'StorageHistoryNestedFixture');
    }
}
