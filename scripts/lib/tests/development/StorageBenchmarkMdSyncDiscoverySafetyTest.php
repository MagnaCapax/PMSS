<?php
/** Guard RAID activity discovery in scripts/lib/storageBenchmark.php without host filesystem probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkMdSyncDiscoverySafetyTest extends TestCase
{
    public function testMalformedDiscoveryContainersNeverReachPathProbesOrIteratorHooks(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture($path, static function ($containers) use ($path) {
    $iterator = new class implements \IteratorAggregate {
        public function getIterator(): \Traversable { throw new \RuntimeException('unexpected iteration'); }
    };
    $values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN, '', $path,
        new \ArrayIterator([$path]), $iterator], array_values(array_filter($containers, static function ($value) {
            return !is_array($value);
        })));
    $rows = [];
    foreach ($values as $value) $rows[] = scanObserve($value);
    return $rows;
}));
PHP;
        $this->assertSame([array_fill(0, 20, [null, $this->scanEvents([])]), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testMalformedPathsAreSkippedBeforeReadabilityChecksAndLaterArraysStillCount(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture($path, static function ($containers) use ($path, $later) {
    $values = array_merge([null, false, true, 0, 1, -1, 1.5, INF, NAN, '',
        "\0".$path, $path."\0", "/fixture/\0sys/block/md0/md/sync_action"], array_values($containers));
    $rows = [];
    foreach ($values as $value) {
        $rows[] = scanObserve([$value]);
        $rows[] = scanObserve([9 => $value, 3 => $later]);
    }
    return $rows;
}));
PHP;
        $expected = array_merge(...array_fill(0, 22, [
            [null, $this->scanEvents([])], ['md1 recover', $this->scanEvents(['md1'])],
        ]));
        $this->assertSame([$expected, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testOnlyNativeReadabilitySuccessAuthorizesReadsWithoutHidingLaterActivity(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('readable', static function ($containers) use ($path, $later) {
    $rows = [];
    foreach (array_merge([null, false, 0, 1, -1, 1.5, INF, NAN, '', '0', '1', [], ['1']],
        array_values($containers)) as $value) {
        $rows[] = scanObserve([$path], [$path => $value]);
        $rows[] = scanObserve([$path, $later], [$path => $value]);
    }
    return $rows;
}));
PHP;
        $expected = array_merge(...array_fill(0, 22, [
            [null, $this->scanEvents(['md0'], ['md0'])],
            ['md1 recover', $this->scanEvents(['md0', 'md1'], ['md0'])],
        ]));
        $this->assertSame([$expected, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeDiscoveryRetainsFailureEmptyUnreadableAndFirstBusyResults(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode([
    scanObserve(false), scanObserve([]),
    scanObserve([$path, $later, $last]),
    scanObserve([$path, $later, $last], [$path => false]),
    scanObserve([$path, $later, $last], [], [$path => " idle\r\n"]),
    scanObserve([7 => $last, 1 => $path, 4 => $later]),
]);
PHP;
        $this->assertSame([
            [null, $this->scanEvents([])], [null, $this->scanEvents([])],
            ['md0 resync', $this->scanEvents(['md0'])],
            ['md1 recover', $this->scanEvents(['md0', 'md1'], ['md0'])],
            ['md1 recover', $this->scanEvents(['md0', 'md1'])],
            ['md2 reshape', $this->scanEvents(['md2'])],
        ], $this->pmssRunInlinePhpJson($script));
    }

    /** Pin discovery, readability and read order independently of the guarded traversal. */
    private function scanEvents(array $devices, array $unreadable = []): array
    {
        $events = [['glob', '/fixture/sys/block/md*/md/sync_action']];
        foreach ($devices as $device) {
            $path = '/fixture/sys/block/'.$device.'/md/sync_action';
            $events[] = ['readable', $path];
            if (!in_array($device, $unreadable, true)) $events[] = ['read', $path];
        }
        return $events;
    }

    /** Intercept scripts/lib/storageBenchmark.php discovery and reads; no command or disk access occurs. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkMdSyncDiscoveryFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function glob($pattern) { return observe(['glob', $pattern], $GLOBALS['paths'], 'glob'); }
function is_readable($path) {
    return observe(['readable', $path], array_key_exists($path, $GLOBALS['availability'])
        ? $GLOBALS['availability'][$path] : true, 'readable');
}
function file_get_contents($path) {
    return observe(['read', $path], $GLOBALS['contents'][$path] ?? " resync\r\n", 'read');
}
function scanObserve($paths, array $availability = [], array $contents = []): array {
    $GLOBALS['paths'] = $paths;
    $GLOBALS['availability'] = $availability;
    $GLOBALS['contents'] = $contents + ['/fixture/sys/block/md1/md/sync_action' => "recover\n",
        '/fixture/sys/block/md2/md/sync_action' => "reshape\n"];
    return operationObserve(__NAMESPACE__.'\\storageBenchmarkMdSyncBusy', ['/fixture/sys/block///']);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
$path = '/fixture/sys/block/md0/md/sync_action';
$later = '/fixture/sys/block/md1/md/sync_action';
$last = '/fixture/sys/block/md2/md/sync_action';
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark.php',
            'BenchmarkMdSyncDiscoveryFixture');
    }
}
