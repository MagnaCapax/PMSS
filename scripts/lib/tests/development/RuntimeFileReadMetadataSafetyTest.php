<?php
/** Verify size and closure evidence in scripts/lib/runtime/filesystemRead.php without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class RuntimeFileReadMetadataSafetyTest extends CaseRowsTestCase
{
    public function testMalformedSizesCloseWithoutReadingOrPublishingMetadata(): void
    {
        // Even plausible numeric strings and conversion objects must not reach comparison or reading.
        // Rejected sizes bypass pending reads; cleanup retains its fault and the next call starts fresh.
        $failed = [null, null, false, ['open', 'close'], 0, true];
        $recovered = ['data', 4, true, ['open', ['read', 17], 'close'], 0, true];
        $this->assertSame([array_fill(0, 336, [$failed, $recovered]),
            true, false, 0, 0, 0], $this->pmssRunTextContainerRowsFixture($this->fixture(), '4', <<<'PHP'
    foreach (array_merge(['missing', null, false, true, -1, PHP_INT_MIN, 0.0, 4.0, 1.5,
        INF, -INF, NAN, '', '0', '4', '-1', 'size', 17, PHP_INT_MAX], $containers) as $size) {
        foreach (\pmssTestingFaults('pending read', true) as $pending) {
            foreach ([true, false, 'RuntimeException', 'Error'] as $close) {
                $failure = is_string($close) ? new $close('cleanup fault') : null;
                $GLOBALS['faults'] = ['read' => $pending, 'close' => $failure];
                $failed = readObserve($size, 16, is_bool($close) ? $close : true, 'data', null, $failure);
                $GLOBALS['faults'] = [];
                $rows[] = [$failed, readObserve(4)];
            }
        }
    }
PHP));
    }

    public function testNativeSizesRetainEmptyExactLimitAndBinaryReads(): void
    {
        $cases = $expected = [];
        foreach ([['', 0, true], ['data', 4, true], [str_repeat('x', 16), 16, true], ["raw\0bytes\n", 10, true],
            ['data', 0, false], ['data', 3, false], ['data', 5, false]] as [$bytes, $size, $accepted]) {
            $cases[] = [$size, 16, true, $bytes];
            $expected[] = [$accepted ? $bytes : null, $accepted ? $size : null, $accepted, ['open', ['read', 17], 'close'], 0, true];
        }
        // Unbounded pseudo-files may have zero or unavailable sizes despite containing bytes.
        foreach ([0, 'missing'] as $size) {
            $cases[] = [$size, null];
            $expected[] = ['data', $size === 'missing' ? null : $size, true, ['open', ['read', 33554433], 'close'], 0, true];
        }
        $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture(), $cases, <<<'PHP'
    $rows[] = readObserve(...$case);
PHP));
    }

    public function testMalformedClosureResultsCannotPublishEitherReadPolicy(): void
    {
        $pair = [];
        foreach ([17, 33554433] as $length) $pair[] = [null, null, false, ['open', ['read', $length], 'close'], 0, true];
        $this->assertSame([array_merge(...array_fill(0, 23, $pair)), true, false, 0, 0, 0], $this->pmssRunTextContainerRowsFixture(
            $this->fixture(), 'true', <<<'PHP'
    foreach (array_merge([false, null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'true'], $containers) as $close) {
        foreach ([16, null] as $limit) $rows[] = readObserve(4, $limit, $close);
    }
PHP));
    }

    public function testNonStringReadResultsCloseWithoutPublishingMetadata(): void
    {
        $pair = [];
        foreach ([17, 33554433] as $length) $pair[] = [null, null, false, ['open', ['read', $length], 'close'], 0, true];
        // The envelope also checks that unrelated streams stay open and no text conversion runs.
        $this->assertSame([array_merge(array_merge(...array_fill(0, 20, $pair)), [0]),
            true, false, 0, 0, 0], $this->pmssRunTextContainerRowsFixture($this->fixture(), 'data', <<<'PHP'
    foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN], $containers) as $read) {
        foreach ([16, null] as $limit) $rows[] = readObserve(4, $limit, true, 'data', [$read]);
    }
    // A resource returned as corrupt read evidence must not be consumed either.
    $rows[] = ftell($stream);
PHP));
    }

    public function testMalformedReadResultsReleaseStreamsAndPreserveCleanupFaults(): void
    {
        $pair = [];
        foreach ([17, 33554433] as $length) foreach ([true, false, 'RuntimeException', 'Error'] as $close) {
            $pair[] = [null, null, ['open', ['read', $length], 'close'], 0, true];
        }
        // Corrupt read evidence must not hide a cleanup fault or consume a borrowed resource.
        $this->assertSame([array_merge(array_merge(...array_fill(0, 20, $pair)), [0]),
            true, false, 0, 0, 0], $this->pmssRunTextContainerRowsFixture($this->fixture(), 'data', <<<'PHP'
    foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN], $containers) as $read) {
        foreach ([16, null] as $limit) foreach ([true, false, 'RuntimeException', 'Error'] as $close) {
            $GLOBALS['stat'] = ['mode' => 0100600, 'nlink' => 1, 'size' => 4];
            $GLOBALS['bytes'] = 'data';
            $GLOBALS['readResult'] = [$read];
            $GLOBALS['close'] = $close;
            $failure = is_string($close) ? new $close('cleanup fault') : null;
            $GLOBALS['faults'] = ['close' => $failure];
            $GLOBALS['events'] = $GLOBALS['handles'] = [];
            $metadata = ['stale' => true];
            [$value, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRegularFileRead',
                $GLOBALS['handles'], ['/fixture/record', null, $limit, &$metadata]);
            // Observe the actual fault and leak count before fixture cleanup can hide either.
            $rows[] = [$value, $metadata, $GLOBALS['events'], $live, $caught === $failure];
        }
    }
    $rows[] = ftell($stream);
PHP));
    }

    /** Intercept acquisition, reads and closure; the shared helper detects leaks before cleanup. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeReadMetadataFixture', 'scripts/lib/runtime/filesystemRead.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime/filesystem.php'), true).';'
            .'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function clearstatcache($clear, $path) {}
function lstat($path) { return ['mode' => 0100600, 'nlink' => 1]; }
function pmssRegularFileOpenVerified($path, $entry, &$opened) {
    $opened = $GLOBALS['stat'];
    observe('open');
    return $GLOBALS['handles'][] = \pmssTestingMemoryStreamCreate($GLOBALS['bytes']);
}
function stream_get_contents($handle, $length = -1) {
    observe(['read', $length], null, 'read');
    return $GLOBALS['readResult'] === null ? \stream_get_contents($handle, $length) : $GLOBALS['readResult'][0];
}
function fclose($handle) { return releaseThenObserve('close', $handle, $GLOBALS['close']); }
function readObserve($size, $limit = 16, $close = true, $bytes = 'data', ?array $readResult = null, ?\Throwable $failure = null) {
    $GLOBALS['stat'] = ['mode' => 0100600, 'nlink' => 1, 'dev' => 7, 'ino' => 19, 'uid' => 17];
    if ($size !== 'missing') $GLOBALS['stat']['size'] = $size;
    $GLOBALS['bytes'] = $bytes;
    $GLOBALS['close'] = $close;
    // Wrap injected results so null remains testable beside the native-read default.
    $GLOBALS['readResult'] = $readResult;
    $GLOBALS['events'] = $GLOBALS['handles'] = [];
    $metadata = ['stale' => true];
    [$value, $caught, $live] = \pmssTestingStreamOperationCapture(__NAMESPACE__.'\\pmssRegularFileRead',
        $GLOBALS['handles'], ['/fixture/record', null, $limit, &$metadata]);
    // Expose all failure metadata so stale fields cannot hide behind an absent size.
    return [$value, $value === null ? $metadata : ($metadata['size'] ?? null), $metadata === $GLOBALS['stat'],
        $GLOBALS['events'], $live, $caught === $failure];
}
PHP
            , ['observe', 'releaseThenObserve']);
    }
}
