<?php
/** Verify live-statistics read boundaries without probing host files. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class LiveStatsReadBoundarySafetyTest extends TestCase
{
    public function testMalformedPathsStopBeforeFilesystemAccess(): void
    {
        $script = <<<'PHP'
namespace LiveStatsReadPathFixture;
function is_link($path) { throw new \RuntimeException('unexpected link probe'); }
function is_file($path) { throw new \RuntimeException('unexpected file probe'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/liveStats.php', 'LiveStatsReadPathFixture');
        $script .= <<<'PHP'
$results = [];
foreach (['', "\0", "\0/fixture/log", "/fixture/log\0", "/fixture/\0log"] as $path) {
    $results[] = [pmssLiveStatsLastLine($path), pmssLiveStatsRingRead($path)];
}
echo json_encode($results);
PHP;
        $this->assertSame(array_fill(0, 5, [null, []]), $this->pmssRunInlinePhpJson($script));
    }

    public function testUnusableSizesCloseWithoutSeekingOrReading(): void
    {
        $script = $this->tailFixture().<<<'PHP'
$results = [];
foreach ([false, null, -1, PHP_INT_MIN, 0.0, 7.5, '7', true, [], new \stdClass(), INF, NAN] as $size) {
    $GLOBALS['metadata'] = ['size' => $size];
    $GLOBALS['events'] = [];
    $result = pmssLiveStatsLastLine('/fixture/log');
    $results[] = [$result, $GLOBALS['events'], is_resource($GLOBALS['stream'])];
}
echo json_encode($results);
PHP;
        $this->assertSame(array_fill(0, 12, [null, ['size', 'close'], false]), $this->pmssRunInlinePhpJson($script));
    }

    public function testUnusableHandleMetadataClosesWithoutSeekingOrReading(): void
    {
        $script = $this->tailFixture().<<<'PHP'
$results = [];
foreach ([false, null, [], ['ino' => 7], true, '7', 7, new \stdClass()] as $metadata) {
    $GLOBALS['metadata'] = $metadata;
    $GLOBALS['events'] = [];
    $result = pmssLiveStatsLastLine('/fixture/log');
    $results[] = [$result, $GLOBALS['events'], is_resource($GLOBALS['stream'])];
}
echo json_encode($results);
PHP;
        $this->assertSame(array_fill(0, 8, [null, ['size', 'close'], false]), $this->pmssRunInlinePhpJson($script));
    }

    public function testValidSizesPreserveOffsetsReadBudgetAndResult(): void
    {
        $script = $this->tailFixture().<<<'PHP'
$results = [];
foreach ([0, 7, 1024, 1025, 2048, PHP_INT_MAX] as $size) {
    $GLOBALS['metadata'] = ['size' => $size];
    $GLOBALS['events'] = [];
    $result = pmssLiveStatsLastLine('relative.log');
    $results[] = [$result, $GLOBALS['events'], is_resource($GLOBALS['stream'])];
}
echo json_encode($results);
PHP;
        $expected = [];
        foreach ([0, 7, 1024, 1025, 2048, PHP_INT_MAX] as $size) {
            $expected[] = ['latest', ['size', ['seek', max(0, $size - 1024)], ['read', 1024], 'close'], false];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testRingPathsAndUnavailablePayloadsKeepTheirResults(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('LiveStatsRingReadFixture', ['observe']).<<<'PHP'
function is_link($path) { return observe(['link', $path], $GLOBALS['case'] === 'link', 'link'); }
function is_file($path) { return observe(['file', $path], $GLOBALS['case'] !== 'missing', 'file'); }
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['payload'], 'read'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/liveStats.php', 'LiveStatsRingReadFixture');
        $paths = ['/fixture/ring.json', 'relative.json', './-ring.json'];
        $cases = ['valid' => '{"samples":[{"t":1}]}', 'empty' => '{"samples":[]}', 'invalid' => '{',
            'shape' => '{"samples":1}', 'failed' => false, 'link' => '', 'missing' => ''];
        $script .= '[$paths, $cases] = '.var_export([$paths, $cases], true).';'.<<<'PHP'
$results = [];
foreach ($paths as $path) {
    foreach ($cases as $case => $payload) {
        $GLOBALS['case'] = $case; $GLOBALS['payload'] = $payload; $GLOBALS['events'] = [];
        $results[] = [pmssLiveStatsRingRead($path), $GLOBALS['events']];
    }
}
echo json_encode($results);
PHP;
        $expected = [];
        foreach ($paths as $path) foreach ($cases as $case => $payload) {
            $events = [['link', $path]];
            if ($case !== 'link') $events[] = ['file', $path];
            if (!in_array($case, ['link', 'missing'], true)) $events[] = ['read', $path];
            $expected[] = [$case === 'valid' ? [['t' => 1]] : [], $events];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Replace acquisition and observations; only a private memory stream is opened. */
    private function tailFixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('LiveStatsReadSizeFixture', ['observe']).<<<'PHP'
function is_link($path) { return false; }
function is_file($path) { return true; }
function pmssRegularFileOpenVerified($path) { return $GLOBALS['stream'] = \fopen('php://temp', 'w+'); }
function filesize($path) { throw new \RuntimeException('unexpected pathname size lookup'); }
function fstat($handle) {
    if ($handle !== $GLOBALS['stream']) throw new \RuntimeException('unexpected metadata handle');
    return observe('size', $GLOBALS['metadata']);
}
function fseek($handle, $offset) { return observe(['seek', $offset], 0, 'seek'); }
function stream_get_contents($handle, $length) { return observe(['read', $length], "old\nlatest\npartial", 'read'); }
function fclose($handle) { observe('close'); return \fclose($handle); }
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/liveStats.php', 'LiveStatsReadSizeFixture');
    }
}
