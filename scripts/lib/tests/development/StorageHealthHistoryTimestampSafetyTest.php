<?php
/** Verify storage-health history timestamp guards before report selection without filesystem access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageHealthHistoryTimestampSafetyTest extends TestCase
{
    public function testMalformedTimestampsCannotReplaceHistoryOrEnterTheReport(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('timestamp', static function ($containers) {
    $rows = [];
    foreach ($containers as $timestamp) {
        $first = ['kind' => 'smart', 'device' => '/dev/fixture0', 'timestamp' => '2025-01-01'];
        $later = ['kind' => 'raid', 'array' => 'md0', 'timestamp' => '2025-01-02'];
        $bad = array_replace($first, ['timestamp' => $timestamp]);
        $GLOBALS['entries'] = [$first, $bad, array_replace($bad, ['device' => '/dev/fixture1']), $later];
        [$history, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthReadLastEntries', ['/fixture/history.jsonl']);
        $expected = ['smart::/dev/fixture0' => $first, 'raid::md0' => $later];
        $rows[] = [$history === $expected, $events === [['read', '/fixture/history.jsonl']],
            \pmssStorageHealthReportModelBuild($history, null, false) === [
                'groups' => ['smart' => [$first], 'raid' => [$later], 'fs' => []], 'timestamp' => '2025-01-02']];
    }
    return $rows;
}));
PHP;
        // All nine malformed containers are refused without conversion or resource consumption.
        $this->assertSame([array_fill(0, 9, [true, true, true]), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testMissingNullAndScalarTimestampsKeepLastRecordAndReportContracts(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([[], ['timestamp' => null], ['timestamp' => ''], ['timestamp' => '2025-01-03'],
    ['timestamp' => false], ['timestamp' => true], ['timestamp' => 42], ['timestamp' => 1.5]] as $fields) {
    $first = ['kind' => 'smart', 'device' => '/dev/fixture0', 'timestamp' => '2025-01-01'];
    $last = ['kind' => 'smart', 'device' => '/dev/fixture0'] + $fields;
    $GLOBALS['entries'] = [$first, $last];
    [$history, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthReadLastEntries', ['/fixture/history.jsonl']);
    $rows[] = [$history === ['smart::/dev/fixture0' => $last], $events === [['read', '/fixture/history.jsonl']],
        \pmssStorageHealthReportModelBuild($history, null, false) === [
            'groups' => ['smart' => [$last], 'raid' => [], 'fs' => []], 'timestamp' => (string) ($fields['timestamp'] ?? '')]];
}
// Encounter order still selects the last valid record, including after a corrupt one.
$last = array_replace($first, ['timestamp' => '2024-01-01']);
$GLOBALS['entries'] = [$first, array_replace($first, ['timestamp' => []]), $last];
$rows[] = pmssStorageHealthReadLastEntries('/fixture/history.jsonl') === ['smart::/dev/fixture0' => $last];
echo json_encode($rows);
PHP;
        $this->assertSame(array_merge(array_fill(0, 8, [true, true, true]), [true]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/storageHealth/common.php traversal; reportModel.php stays pure. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('StorageHistoryTimestampFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function pmssJsonLineFileEach($path, $handler) {
    observe(['read', $path]);
    foreach ($GLOBALS['entries'] as $entry) $handler($entry);
    return true;
}
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageHealth/common.php',
            'StorageHistoryTimestampFixture');
    }
}
