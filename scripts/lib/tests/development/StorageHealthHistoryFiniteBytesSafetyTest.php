<?php
/** Guard nonfinite free-byte history in scripts/lib/storageHealth/common.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../storageHealth/common.php';

class StorageHealthHistoryFiniteBytesSafetyTest extends TestCase
{
    public function testNonfiniteBytesRetainHistoryAndAllowLaterRecovery(): void
    {
        $script = $this->fixture().<<<'PHP'
$values = [INF, -INF, NAN, '1e400', '-1e400', str_repeat('9', 400), '-'.str_repeat('9', 400)];
// JSON accepts exponent notation whose decoded PHP value exceeds the float range.
foreach (['1e400', '-1e400', '9'.str_repeat('0', 399), '-9'.str_repeat('0', 399)] as $raw) {
    $values[] = json_decode('{"free_bytes":'.$raw.'}', true)['free_bytes'];
}
$first = ['kind' => 'fs', 'device' => '/fixture/mount', 'metrics' => ['free_bytes' => 1000000000]];
$other = ['kind' => 'smart', 'device' => '/dev/fixture0'];
$last = array_replace($first, ['metrics' => ['free_bytes' => 2000000000]]);
$rows = [];
foreach ($values as $value) {
    $bad = array_replace($first, ['metrics' => ['free_bytes' => $value]]);
    $GLOBALS['entries'] = [$first, $bad, array_replace($bad, ['device' => '/fixture/other']), $other];
    [$history, $events] = operationObserve(__NAMESPACE__.'\\pmssStorageHealthReadLastEntries', ['/fixture/history.jsonl']);
    $rows[] = [$history === ['fs::/fixture/mount' => $first, 'smart::/dev/fixture0' => $other],
        $events === [['read', '/fixture/history.jsonl']]];
    // A refused observation must not prevent the next finite record from replacing history.
    $GLOBALS['entries'] = [$first, $bad, $other, $last];
    $rows[] = pmssStorageHealthReadLastEntries('/fixture/history.jsonl')
        === ['fs::/fixture/mount' => $last, 'smart::/dev/fixture0' => $other];
}
echo json_encode($rows);
PHP;
        $expected = [];
        for ($case = 0; $case < 11; ++$case) {
            $expected[] = [true, true];
            $expected[] = true;
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testFiniteScalarsAndUnconsumedMetricsKeepTheirContracts(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([null, false, true, 0, 1, -1, PHP_INT_MAX, PHP_INT_MIN, PHP_FLOAT_MAX, -PHP_FLOAT_MAX,
    1.5, -1.5, '0', '-1.5', '1e300', '1e-400', '-1e-400', '0001000000000'] as $value) {
    $first = ['kind' => 'fs', 'device' => '/fixture/mount'];
    $last = $first + ['metrics' => ['free_bytes' => $value]];
    $GLOBALS['entries'] = [$first, $last];
    $rows[] = pmssStorageHealthReadLastEntries('/fixture/history.jsonl') === ['fs::/fixture/mount' => $last];
}
// Only filesystem bytes are divided by the report; other metrics remain opaque extensions.
foreach (['smart', 'nvme', 'raid', 'unknown'] as $kind) {
    $entry = ['kind' => $kind, 'device' => '/fixture/device', 'metrics' => ['free_bytes' => INF]];
    $GLOBALS['entries'] = [$entry];
    $rows[] = pmssStorageHealthReadLastEntries('/fixture/history.jsonl') === [$kind.'::/fixture/device' => $entry];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 22, true), $this->pmssRunInlinePhpJson($script));
    }

    public function testPersistedExponentOverflowCannotReplaceAUsableRecord(): void
    {
        $path = $this->pmssMakeTempFile('pmss-storage-finite-bytes-');
        // Write raw JSON: encoding an infinite PHP value would fail before ingestion.
        $first = '{"kind":"fs","device":"/fixture/mount","metrics":{"free_bytes":1000000000}}';
        $other = '{"kind":"fs","device":"/fixture/other","metrics":{"free_bytes":2000000000}}';
        foreach (['1e400', '-1e400', '"1e400"', '"-1e400"'] as $raw) {
            $bad = '{"kind":"fs","device":"/fixture/mount","metrics":{"free_bytes":'.$raw.'}}';
            $this->pmssWriteFile($path, $first."\n".$bad."\n".$other."\n");
            $this->assertSame([
                'fs::/fixture/mount' => ['kind' => 'fs', 'device' => '/fixture/mount', 'metrics' => ['free_bytes' => 1000000000]],
                'fs::/fixture/other' => ['kind' => 'fs', 'device' => '/fixture/other', 'metrics' => ['free_bytes' => 2000000000]],
            ], \pmssStorageHealthReadLastEntries($path));
        }
    }

    /** Intercept scripts/lib/storageHealth/common.php history traversal and reject unexpected warnings. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('StorageHistoryFiniteBytesFixture', ['observe', 'operationObserve']).<<<'PHP'
function pmssJsonLineFileEach($path, $handler) {
    observe(['read', $path]);
    foreach ($GLOBALS['entries'] as $entry) $handler($entry);
    return true;
}
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageHealth/common.php',
            'StorageHistoryFiniteBytesFixture');
    }
}
