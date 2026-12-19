<?php
/** Verify live-statistics read boundaries without probing host files. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';

class LiveStatsReadBoundarySafetyTest extends InputObservationTestCase
{
    public function testMalformedPathsStopBeforeFilesystemAccess(): void
    {
        $this->assertSame(array_fill(0, 5, [null, []]), $this->pmssRunInlinePhpJson(<<<'PHP'
namespace LiveStatsReadPathFixture;
function is_link($path) { throw new \RuntimeException('unexpected link probe'); }
function is_file($path) { throw new \RuntimeException('unexpected file probe'); }
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/liveStats.php', 'LiveStatsReadPathFixture').FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['', "\0", "\0/fixture/log", "/fixture/log\0", "/fixture/\0log"] as $path) {
    $rows[] = [pmssLiveStatsLastLine($path), pmssLiveStatsRingRead($path)];
}
PHP)));
    }

    public function testUnusableSizesCloseWithoutSeekingOrReading(): void
    {
        $this->assertSame(array_fill(0, 12, [null, ['size', 'close'], false]), $this->pmssRunInlinePhpJson($this->tailFixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, null, -1, PHP_INT_MIN, 0.0, 7.5, '7', true, [], new \stdClass(), INF, NAN] as $size) {
    $rows[] = tailObserve(['size' => $size]);
}
PHP)));
    }

    public function testUnusableHandleMetadataClosesWithoutSeekingOrReading(): void
    {
        $this->assertSame(array_fill(0, 8, [null, ['size', 'close'], false]), $this->pmssRunInlinePhpJson($this->tailFixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, null, [], ['ino' => 7], true, '7', 7, new \stdClass()] as $metadata) {
    $rows[] = tailObserve($metadata);
}
PHP)));
    }

    public function testValidSizesPreserveOffsetsReadBudgetAndResult(): void
    {
        $expected = [];
        foreach ([0, 7, 1024, 1025, 2048, PHP_INT_MAX] as $size) {
            $expected[] = ['latest', ['size', ['seek', max(0, $size - 1024)], ['read', 1024], 'close'], false];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->tailFixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([0, 7, 1024, 1025, 2048, PHP_INT_MAX] as $size) {
    $rows[] = tailObserve(['size' => $size], 'relative.log');
}
PHP)));
    }

    public function testRingPathsAndUnavailablePayloadsKeepTheirResults(): void
    {
        $paths = ['/fixture/ring.json', 'relative.json', './-ring.json'];
        $cases = ['valid' => '{"samples":[{"t":1}]}', 'empty' => '{"samples":[]}', 'invalid' => '{',
            'shape' => '{"samples":1}', 'failed' => false, 'link' => '', 'missing' => ''];
        $expected = [];
        foreach ($paths as $path) foreach ($cases as $case => $payload) {
            $events = [['link', $path]];
            if ($case !== 'link') $events[] = ['file', $path];
            if (!in_array($case, ['link', 'missing'], true)) $events[] = ['read', $path];
            $expected[] = [$case === 'valid' ? [['t' => 1]] : [], $events];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson(
            $this->pmssObservationLibraryFixture('LiveStatsRingReadFixture', 'scripts/lib/liveStats.php', <<<'PHP'
function is_link($path) { return observe(['link', $path], $GLOBALS['case'] === 'link', 'link'); }
function is_file($path) { return observe(['file', $path], $GLOBALS['case'] !== 'missing', 'file'); }
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['payload'], 'read'); }
PHP
            )
            .'[$paths, $cases] = '.var_export([$paths, $cases], true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($paths as $path) {
    foreach ($cases as $case => $payload) {
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssLiveStatsRingRead', [$path]);
    }
}
PHP)));
    }

    /** Replace acquisition and observations; only a private memory stream is opened. */
    private function tailFixture(): string
    {
        return $this->pmssObservationLibraryFixture('LiveStatsReadSizeFixture', 'scripts/lib/liveStats.php', <<<'PHP'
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
// Observe stream ownership after the reader finishes, before another case opens a handle.
function tailObserve($metadata, $path = '/fixture/log') {
    $GLOBALS['metadata'] = $metadata;
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssLiveStatsLastLine', [$path]);
    return [$result, $events, is_resource($GLOBALS['stream'])];
}
PHP
        );
    }
}
