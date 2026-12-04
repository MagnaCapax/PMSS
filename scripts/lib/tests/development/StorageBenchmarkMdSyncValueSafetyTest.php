<?php
/** Verify RAID activity raw-value guards and scan ordering through isolated filesystem probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkMdSyncValueSafetyTest extends TestCase
{
    public function testNonTextReadsSkipConversionAndContinueScanning(): void
    {
        $script = $this->fixture().<<<'PHP'
\set_error_handler(static function ($level, $message) { throw new \ErrorException($message, 0, $level); });
$containers = \pmssTestingTextContainerValues('resync', $stream, 'conversion fault');
$values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN], array_values($containers));
$rows = [];
try {
    foreach ($values as $raw) {
        foreach ([false, true] as $withBusy) {
            $GLOBALS['values'] = [$first => $raw];
            if ($withBusy) $GLOBALS['values'] += [$second => "recover\n", $third => "repair\n"];
            $GLOBALS['events'] = [];
            $rows[] = [storageBenchmarkMdSyncBusy('/fixture/sys/block'), $GLOBALS['events']];
        }
    }
    $stillOpen = is_resource($stream);
} finally {
    \fclose($stream);
}
echo json_encode([$rows, $stillOpen, is_resource($containers['closed']),
    $containers['stringable']->calls, $containers['exception']->calls, $containers['error']->calls]);
PHP;
        $expected = [];
        foreach (range(1, 18) as $_) {
            $expected[] = [null, $this->scanEvents(['md0'])];
            $expected[] = ['md1 recover', $this->scanEvents(['md0', 'md1'])];
        }
        $this->assertSame([$expected, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testNulValuesCannotBecomeRecognizedActivitiesAfterTrimming(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['resync', 'recover', 'check', 'repair', 'reshape'] as $action) {
    foreach (["\0".$action, $action."\0", " \0".$action."\0\n", $action."\0suffix",
        substr($action, 0, 2)."\0".substr($action, 2)] as $raw) {
        $GLOBALS['values'] = [$first => $raw];
        $GLOBALS['events'] = [];
        $rows[] = [storageBenchmarkMdSyncBusy('/fixture/sys/block'), $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 25, [null, $this->scanEvents(['md0'])]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testValidActivityNamesKeepWhitespaceNormalizationAndResultBytes(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['resync', 'recover', 'check', 'repair', 'reshape'] as $action) {
    foreach ([$action, $action."\n", " \t".$action."\r\n"] as $raw) {
        $GLOBALS['values'] = [$first => $raw];
        $GLOBALS['events'] = [];
        $rows[] = [storageBenchmarkMdSyncBusy('/fixture/sys/block///'), $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (['resync', 'recover', 'check', 'repair', 'reshape'] as $action) {
            $expected = array_merge($expected, array_fill(0, 3, ['md0 '.$action, $this->scanEvents(['md0'])]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testUnavailableAndInactiveValuesKeepNullAndContinueToTheFirstBusyArray(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([false, '', " \t\r\n", "idle\n", "frozen\n", "unknown\n", "\0resync\0\n"] as $raw) {
    // Test both no activity and a later busy array; a third busy array must never be read.
    foreach ([false, true] as $withBusy) {
        $GLOBALS['values'] = [$first => $raw];
        if ($withBusy) $GLOBALS['values'] += [$second => "recover\n", $third => "repair\n"];
        $GLOBALS['events'] = [];
        $rows[] = [storageBenchmarkMdSyncBusy('/fixture/sys/block'), $GLOBALS['events']];
    }
}
// An unreadable file must never reach the reader, even if its fixture value is busy.
$GLOBALS['values'] = [$first => 'resync', $second => 'reshape'];
$GLOBALS['unreadable'] = $first;
$GLOBALS['events'] = [];
$rows[] = [storageBenchmarkMdSyncBusy('/fixture/sys/block'), $GLOBALS['events']];
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (range(1, 7) as $_) {
            $expected[] = [null, $this->scanEvents(['md0'])];
            $expected[] = ['md1 recover', $this->scanEvents(['md0', 'md1'])];
        }
        $events = $this->scanEvents(['md0', 'md1']);
        array_splice($events, 2, 1);
        $expected[] = ['md1 reshape', $events];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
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
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkMdSyncValueFixture', ['observe']).'require_once '
            .var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function glob($pattern) { return observe(['glob', $pattern], array_keys($GLOBALS['values']), 'glob'); }
function is_readable($path) { return observe(['readable', $path], ($GLOBALS['unreadable'] ?? null) !== $path, 'readable'); }
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['values'][$path], 'read'); }
$first = '/fixture/sys/block/md0/md/sync_action';
$second = '/fixture/sys/block/md1/md/sync_action';
$third = '/fixture/sys/block/md2/md/sync_action';
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkMdSyncValueFixture');
    }
}
