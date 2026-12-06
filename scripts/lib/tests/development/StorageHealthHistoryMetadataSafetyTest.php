<?php
/** Verify top-level storage-health report metadata cannot corrupt retained history. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageHealthHistoryMetadataSafetyTest extends TestCase
{
    private const FIELDS = ['severity', 'kname', 'size', 'model', 'array', 'level', 'state', 'detail', 'operation', 'message'];

    public function testMalformedMetadataCannotReplaceHistoryOrEnterTheReport(): void
    {
        $script = $this->fixture().'$fields = '.var_export(self::FIELDS, true).';'.<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('metadata', static function ($containers) use ($fields) {
    $rows = [];
    foreach ($fields as $field) {
        foreach ($containers as $value) {
            $first = ['kind' => 'smart', 'device' => '/dev/fixture0', 'timestamp' => '2025-01-01'];
            $later = ['kind' => 'raid', 'array' => 'md0', 'timestamp' => '2025-01-02'];
            $bad = array_replace($first, [$field => $value]);
            // Both an existing key and a new key refuse corrupt metadata.
            $GLOBALS['entries'] = [$first, $bad, array_replace($bad, ['device' => '/dev/fixture1']), $later];
            [$history, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthReadLastEntries', ['/fixture/history.jsonl']);
            $rows[] = [$history === ['smart::/dev/fixture0' => $first, 'raid::md0' => $later],
                $events === [['read', '/fixture/history.jsonl']],
                \pmssStorageHealthReportModelBuild($history, null, false) === [
                    'groups' => ['smart' => [$first], 'raid' => [$later], 'fs' => []], 'timestamp' => '2025-01-02']];
        }
    }
    return $rows;
}));
PHP;
        // Includes conversion traps and resources; the guard must not consume them.
        $this->assertSame([array_fill(0, count(self::FIELDS) * 9, [true, true, true]), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testMissingNullAndScalarMetadataKeepExactRecordsAndOrder(): void
    {
        $script = $this->fixture().'$fields = '.var_export(self::FIELDS, true).';'.<<<'PHP'
$rows = [];
foreach ($fields as $field) {
    foreach ([[], [$field => null], [$field => ''], [$field => 'fixture'],
        [$field => false], [$field => true], [$field => 42], [$field => 1.5]] as $metadata) {
        // The device still selects the key when scalar array metadata is present.
        $first = ['kind' => 'smart', 'device' => '/dev/fixture0', 'timestamp' => '2025-01-01'];
        $later = ['kind' => 'raid', 'array' => 'md0', 'timestamp' => '2025-01-02'];
        $last = $first + $metadata + ['extension' => ['kept' => true]];
        $GLOBALS['entries'] = [$first, $later, $last];
        [$history, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthReadLastEntries', ['/fixture/history.jsonl']);
        $rows[] = [$history === ['smart::/dev/fixture0' => $last, 'raid::md0' => $later],
            $events === [['read', '/fixture/history.jsonl']]];
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, count(self::FIELDS) * 8, [true, true]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testLaterValidRaidRecordReplacesHistoryAfterMalformedMetadata(): void
    {
        $script = $this->fixture().'$fields = '.var_export(self::FIELDS, true).';'.<<<'PHP'
$rows = [];
foreach ($fields as $field) {
    $first = ['kind' => 'raid', 'array' => 'md0', 'timestamp' => '2025-01-01'];
    $bad = array_replace($first, [$field => []]);
    $last = $first + ['severity' => 'warn', 'detail' => 'fixture detail'];
    $GLOBALS['entries'] = [$first, $bad, $last];
    $rows[] = pmssStorageHealthReadLastEntries('/fixture/history.jsonl') === ['raid::md0' => $last];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, count(self::FIELDS), true), $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/storageHealth/common.php traversal with in-memory records. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('StorageHistoryMetadataFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function pmssJsonLineFileEach($path, $handler) {
    observe(['read', $path]);
    foreach ($GLOBALS['entries'] as $entry) $handler($entry);
    return true;
}
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageHealth/common.php',
            'StorageHistoryMetadataFixture');
    }
}
