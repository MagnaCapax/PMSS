<?php
/** Verify RAID activity raw-value guards and scan ordering through isolated filesystem probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';

class StorageBenchmarkMdSyncValueSafetyTest extends CaseRowsTestCase
{
    use TextContainerEvidenceTestTrait;
    private const ACTIONS = ['resync', 'recover', 'check', 'repair', 'reshape'];

    public function testMdSyncRejectsNulRootsBeforeFilesystemDiscovery(): void
    {
        // No filesystem operation may receive a NUL-containing probe root.
        $this->assertSame(array_fill(0, 6, null), $this->pmssRunObservationRowsFixture($this->pmssObservationLibraryFixture(
            'BenchmarkMdSyncInputFixture', 'scripts/lib/storageBenchmark.php', <<<'PHP'
function glob($pattern) { throw new \RuntimeException('unexpected discovery'); }
PHP
            ), <<<'PHP'
foreach (["\0", "\0/fixture/sys/block", "/fixture/sys/block\0", "/fixture/sys/\0block",
    "/fixture/sys/block\0suffix", "/fixture/sys/block/\0/"] as $root) {
    $rows[] = storageBenchmarkMdSyncBusy($root);
}
PHP));
    }

    public function testMdSyncScanFailureKeepsPathNormalizationAndNullResult(): void
    {
        $pattern = '/fixture/sys/block/md*/md/sync_action';
        $this->assertSame([array_fill(0, 6, null), [$pattern, $pattern, $pattern,
            'relative/block/md*/md/sync_action', '/md*/md/sync_action', '/md*/md/sync_action']],
            $this->pmssRunObservationRowsFixture($this->pmssObservationLibraryFixture(
            'BenchmarkMdSyncScanFixture', 'scripts/lib/storageBenchmark.php', <<<'PHP'
function glob($pattern) { $GLOBALS['patterns'][] = $pattern; return false; }
PHP
            ), <<<'PHP'
foreach (['/fixture/sys/block', '/fixture/sys/block/', '/fixture/sys/block///', 'relative/block', '', '/'] as $root) {
    $cases[] = storageBenchmarkMdSyncBusy($root);
}
PHP, '[$cases, $GLOBALS[\'patterns\']]', '$cases = []; $GLOBALS[\'patterns\'] = [];'));
    }

    public function testNonTextReadsSkipConversionAndContinueScanning(): void
    {
        $this->assertSame([array_merge(...array_fill(0, 18, [
            [null, $this->scanEvents(['md0'])], ['md1 recover', $this->scanEvents(['md0', 'md1'])],
        ])), true, false, 0, 0, 0], $this->pmssRunTextContainerFixture($this->fixture(), 'resync', <<<'PHP'
    return $scan(array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], $containers));
PHP, ['$scan']));
    }

    public function testNulValuesCannotBecomeRecognizedActivitiesAfterTrimming(): void
    {
        $this->assertSame(array_fill(0, 25, [null, $this->scanEvents(['md0'])]),
            $this->pmssRunCaseRowsFixture($this->fixture(), self::ACTIONS, <<<'PHP'
    foreach (["\0".$case, $case."\0", " \0".$case."\0\n", $case."\0suffix",
        substr($case, 0, 2)."\0".substr($case, 2)] as $raw) {
        $GLOBALS['values'] = [$first => $raw];
        $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkMdSyncBusy', ['/fixture/sys/block']);
    }
PHP));
    }

    public function testValidActivityNamesKeepWhitespaceNormalizationAndResultBytes(): void
    {
        $expected = [];
        foreach (self::ACTIONS as $action) {
            $expected = array_merge($expected, array_fill(0, 3, ['md0 '.$action, $this->scanEvents(['md0'])]));
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), self::ACTIONS, <<<'PHP'
    foreach ([$case, $case."\n", " \t".$case."\r\n"] as $raw) {
        $GLOBALS['values'] = [$first => $raw];
        $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkMdSyncBusy', ['/fixture/sys/block///']);
    }
PHP));
    }

    public function testUnavailableAndInactiveValuesKeepNullAndContinueToTheFirstBusyArray(): void
    {
        $expected = array_merge(...array_fill(0, 7, [
            [null, $this->scanEvents(['md0'])], ['md1 recover', $this->scanEvents(['md0', 'md1'])],
        ]));
        $events = $this->scanEvents(['md0', 'md1']);
        array_splice($events, 2, 1);
        $expected[] = ['md1 reshape', $events];
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
$rows = $scan([false, '', " \t\r\n", "idle\n", "frozen\n", "unknown\n", "\0resync\0\n"]);
// An unreadable file must never reach the reader, even if its fixture value is busy.
$GLOBALS['values'] = [$first => 'resync', $second => 'reshape'];
$GLOBALS['unreadable'] = $first;
$rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkMdSyncBusy', ['/fixture/sys/block']);
PHP));
    }

    /** Pin discovery and observation order independently of the scan implementation. */
    private function scanEvents(array $devices): array
    {
        $events = [['glob', '/fixture/sys/block/md*/md/sync_action']];
        foreach ($devices as $device) {
            $path = '/fixture/sys/block/'.$device.'/md/sync_action';
            $events[] = ['readable', $path];
            $events[] = ['read', $path];
        }
        return $events;
    }

    /** Load scripts/lib/storageBenchmark.php with all RAID discovery and reads intercepted. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('BenchmarkMdSyncValueFixture', 'scripts/lib/storageBenchmark.php', <<<'PHP'
function glob($pattern) { return observe(['glob', $pattern], array_keys($GLOBALS['values']), 'glob'); }
function is_readable($path) { return observe(['readable', $path], ($GLOBALS['unreadable'] ?? null) !== $path, 'readable'); }
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['values'][$path], 'read'); }
$first = '/fixture/sys/block/md0/md/sync_action';
$second = '/fixture/sys/block/md1/md/sync_action';
$third = '/fixture/sys/block/md2/md/sync_action';
// Test both no activity and a later busy array; a third busy array must never be read.
$scan = static function (array $values) use ($first, $second, $third): array {
    $rows = [];
    foreach ($values as $raw) foreach ([false, true] as $withBusy) {
        $GLOBALS['values'] = [$first => $raw];
        if ($withBusy) $GLOBALS['values'] += [$second => "recover\n", $third => "repair\n"];
        $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkMdSyncBusy', ['/fixture/sys/block']);
    }
    return $rows;
};
PHP
        );
    }
}
