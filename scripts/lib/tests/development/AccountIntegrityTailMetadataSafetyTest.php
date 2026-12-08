<?php
/** Verify account-integrity tail metadata guards without opening host logs. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class AccountIntegrityTailMetadataSafetyTest extends TestCase
{
    public function testMalformedMetadataClosesBeforeSeekingReadingOrLookingUpMtime(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
$values = [null, true, 0, 1, 0.0, '', '12', [], new \stdClass()];
$sizes = [null, false, true, -1, PHP_INT_MIN, 0.0, 1.0, INF, NAN, '', '0', '12', [], new \stdClass()];
foreach (array_merge($values, array_map(static function ($size) { return ['size' => $size]; }, $sizes)) as $metadata) {
    $rows[] = runTail($metadata, "discard\nkeep\n", 5);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 23, [null, true, 0, ['link', 'file', 'open', 'stat', 'close'], [], []]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeSizesKeepOffsetsByteLimitsPartialLinesAndFieldOrder(): void
    {
        $cases = [[0, '', 5, '', false], [5, "keep\n", 5, "keep\n", false],
            [5, "keep\n", 10, "keep\n", false], [13, "discard\nkeep\n", 7, "keep\n", true],
            [13, "discard\nkeep\n", 5, '', true], [8, 'longline', 3, '', true],
            [PHP_INT_MAX, '', 5, '', true], [PHP_INT_MAX, "keep\n", PHP_INT_MAX, "keep\n", false]];
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$size, $content, $limit]) $rows[] = runTail(['size' => $size], $content, $limit);
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [$size, $content, $limit, $text, $truncated]) {
            $events = ['link', 'file', 'open', 'stat'];
            if ($truncated) $events[] = 'seek';
            $expected[] = [['text' => $text, 'truncated' => $truncated, 'mtime' => 123], true, 0,
                array_merge($events, ['read', 'close', 'mtime']), $truncated ? [$size - $limit] : [], [$limit]];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeStatFailureAndFalseCloseKeepLegacyReadResults(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode([runTail(false, "discard\nkeep\n", 5),
    runTail(['size' => 13], "discard\nkeep\n", 7, false)]);
PHP;
        $this->assertSame([
            [['text' => 'disca', 'truncated' => false, 'mtime' => 123], true, 0,
                ['link', 'file', 'open', 'stat', 'read', 'close', 'mtime'], [], [5]],
            [['text' => "keep\n", 'truncated' => true, 'mtime' => 123], true, 0,
                ['link', 'file', 'open', 'stat', 'seek', 'read', 'close', 'mtime'], [6], [7]],
        ], $this->pmssRunInlinePhpJson($script));
    }

    public function testMetadataRefusalStillPropagatesCloseFaults(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('close'), new \Error('close')] as $failure) {
    $rows[] = runTail(['size' => -1], "keep\n", 5, true, $failure);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 2, [null, true, 0, ['link', 'file', 'open', 'stat', 'close'], [], []]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Timestamp observations must not invent freshness through scalar or container conversion. */
    public function testMtimeTypesRetainNativeTimestampsAndFailedLookupFallback(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([null, true, 0.0, 1.0, 1.5, INF, -INF, NAN, '', '0', '123', [], [123], new \stdClass(),
    false, 0, -1, 123, PHP_INT_MIN, PHP_INT_MAX] as $mtime) {
    $GLOBALS['mtime'] = $mtime;
    $rows[] = runTail(['size' => 5], "keep\n", 5);
    $rows[] = runTail(['size' => 13], "discard\nkeep\n", 7);
}
echo json_encode($rows);
PHP;
        $expected = [];
        // Negative native timestamps remain valid, and only native false retains the legacy zero.
        foreach (array_merge(array_fill(0, 14, null), [0, 0, -1, 123, PHP_INT_MIN, PHP_INT_MAX]) as $mtime) {
            foreach ([false, true] as $truncated) {
                $events = ['link', 'file', 'open', 'stat'];
                if ($truncated) $events[] = 'seek';
                $result = $mtime === null ? null : ['text' => "keep\n", 'truncated' => $truncated, 'mtime' => $mtime];
                $expected[] = [$result, true, 0, array_merge($events, ['read', 'close', 'mtime']),
                    $truncated ? [6] : [], [$truncated ? 7 : 5]];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/accountIntegrity/logs.php; only private memory streams perform native I/O. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('AccountIntegrityTailMetadataFixture',
            ['caseStart', 'observe', 'releaseThenObserve']).<<<'PHP'
\PMSS\Testing\ProcessFixture\warningsThrow();
function is_link($path) { return observe('link', false); }
function is_file($path) { return observe('file', true); }
function fopen($path, $mode) {
    observe('open');
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate($GLOBALS['content']);
}
function fstat($handle) { return observe('stat', $GLOBALS['metadata']); }
function fseek($handle, $offset) {
    $GLOBALS['offsets'][] = $offset;
    // Keep extreme offsets hermetic without asking a memory stream to seek past its address range.
    return observe('seek', $offset > strlen($GLOBALS['content']) ? 0 : \fseek($handle, $offset));
}
function stream_get_contents($handle, $length) {
    $GLOBALS['lengths'][] = $length;
    // Record the requested cap while keeping extreme-cap fixtures bounded by their private payload.
    return observe('read', \stream_get_contents($handle, min($length, max(1, strlen($GLOBALS['content'])))));
}
function fclose($handle) { return releaseThenObserve('close', $handle, $GLOBALS['closed']); }
function filemtime($path) { return observe('mtime', array_key_exists('mtime', $GLOBALS) ? $GLOBALS['mtime'] : 123); }
function runTail($metadata, string $content, int $limit, bool $closed = true, $failure = null): array {
    caseStart([], null);
    $GLOBALS['faults'] = $failure === null ? [] : ['close' => $failure];
    $GLOBALS['metadata'] = $metadata; $GLOBALS['content'] = $content; $GLOBALS['closed'] = $closed;
    $GLOBALS['offsets'] = $GLOBALS['lengths'] = [];
    [$result, $caught, $live] = \pmssTestingStreamOperationCapture(
        __NAMESPACE__.'\\pmssAccountIntegrityTailRead', $GLOBALS['handles'], ['/fixture/log', $limit]);
    return [$result, $caught === $failure, $live, $GLOBALS['events'], $GLOBALS['offsets'], $GLOBALS['lengths']];
}
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/accountIntegrity/logs.php', 'AccountIntegrityTailMetadataFixture');
    }
}
