<?php
/** Verify native closure evidence before reservation, tail or access-log completion. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../testing/streamFixture.php';

class StreamCloseEvidenceSafetyTest extends TextContainerTestCase
{
    use TextContainerEvidenceTestTrait;
    /** Pin destructive-work order independently of its result decoder. */
    private const TRIM_EVENTS = ['open', 'lock', 'identity', 'truncate', 'flush', 'close'];

    /** Closure refusal retains each caller's failure shape and prevents final pathname observations. */
    private const FAILURES = [
        [null, true, ['open', 'stat', 'close'], false],
        [null, true, ['open', 'stat', ['seek', 0], ['read', 1024], 'close'], false],
        [['status' => 'error', 'reason' => 'close_failed', 'sizeBefore' => 128], true, self::TRIM_EVENTS, false],
    ];

    /** Fresh calls retain each module's completion payload and release their acquired streams. */
    private const SUCCESSES = [
        [['dev' => 7, 'ino' => 19], true, ['open', 'stat', 'close'], false],
        ['latest', true, ['open', 'stat', ['seek', 0], ['read', 1024], 'close'], false],
        [['status' => 'trimmed', 'sizeBefore' => 128, 'sizeAfter' => 0], true,
            ['open', 'lock', 'identity', 'truncate', 'flush', 'close', 'cache', 'size'], false],
    ];

    public function testMalformedCloseResultsCannotCertifyAnyCompletion(): void
    {
        // Returned resources stay caller-owned, and plausible text objects must never be converted.
        $expected = array_merge(self::SUCCESSES, ...array_fill(0, 23 * 3, self::FAILURES));
        foreach ($expected as $index => $row) $expected[$index] = [$row, self::SUCCESSES[$index % 3]];
        $this->assertSame([$expected, true, false, 0, 0, 0], $this->pmssRunTextContainerRowsFixture($this->fixture(), 'true', <<<'PHP'
    // Refused closure must not reach pending final probes; the following fresh stream must still complete.
    foreach (array_merge([true, false, null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'true'], $containers) as $value) {
        foreach ([null, 'RuntimeException', 'Error'] as $pending) {
            if ($value === true && $pending !== null) continue;
            $pendingFaults = $pending === null ? [] : ['cache' => new $pending('cache fault'), 'size' => new $pending('size fault')];
            foreach ($operations as $operation) {
                $GLOBALS['closeResult'] = $value; $GLOBALS['faults'] = $pendingFaults;
                [$result, $caught, $events] = operationCaptureObserve(...$operation);
                $before = [$result, $caught === null, $events, is_resource($GLOBALS['handle'])];
                $GLOBALS['closeResult'] = true; $GLOBALS['faults'] = [];
                [$again, $fault, $later] = operationCaptureObserve(...$operation);
                $rows[] = [$before, [$again, $fault === null, $later, is_resource($GLOBALS['handle'])]];
            }
        }
    }
PHP, ['$operations']));
    }

    public function testCloseThrowablesRetainIdentityAfterStreamRelease(): void
    {
        $expected = self::FAILURES;
        // A close throwable supersedes a result without becoming a synthesized close_failed record.
        $expected[2][0] = null;
        foreach ($expected as $index => $row) $expected[$index] = [$row, self::SUCCESSES[$index]];
        $this->assertSame(array_merge(...array_fill(0, 18, $expected)), $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (['RuntimeException', 'Error'] as $kind) {
    foreach ([null, 'RuntimeException', 'Error'] as $cacheKind) foreach ([null, 'RuntimeException', 'Error'] as $sizeKind) {
        $pendingFaults = ['close' => new $kind('close fault'),
            'cache' => $cacheKind === null ? null : new $cacheKind('cache fault'),
            'size' => $sizeKind === null ? null : new $sizeKind('size fault')];
        $GLOBALS['closeResult'] = true;
        foreach ($operations as $operation) {
            $GLOBALS['faults'] = $pendingFaults;
            [$result, $caught, $events] = operationCaptureObserve(...$operation);
            $before = [$result, $caught === $pendingFaults['close'], $events, is_resource($GLOBALS['handle'])];
            $GLOBALS['faults'] = [];
            [$again, $fault, $later] = operationCaptureObserve(...$operation);
            $rows[] = [$before, [$again, $fault === null, $later, is_resource($GLOBALS['handle'])]];
        }
    }
}
PHP));
    }

    /** Final metadata faults propagate after release; a cache fault must leave the size fault pending. */
    public function testPostCloseFaultsPreserveIdentityAndPermitRecovery(): void
    {
        $expected = [];
        foreach (['cache', 'size'] as $phase) foreach (['RuntimeException', 'Error'] as $kind) {
            foreach ($phase === 'cache' ? [null, 'RuntimeException', 'Error'] : [null] as $pending) {
                $expected[] = [[null, true, array_merge(self::TRIM_EVENTS,
                    $phase === 'cache' ? ['cache'] : ['cache', 'size']), false], self::SUCCESSES[2]];
            }
        }
        $this->assertSame($expected, $this->pmssRunObservationRowsFixture($this->fixture(), <<<'PHP'
foreach (['cache', 'size'] as $phase) foreach (['RuntimeException', 'Error'] as $kind) {
    foreach ($phase === 'cache' ? [null, 'RuntimeException', 'Error'] : [null] as $pending) {
        $GLOBALS['closeResult'] = true;
        $GLOBALS['faults'] = ['size' => $pending === null ? null : new $pending('pending size fault')];
        $GLOBALS['faults'][$phase] = $failure = new $kind('final metadata fault');
        [$result, $caught, $events] = operationCaptureObserve(...$operations[2]);
        $before = [$result, $caught === $failure, $events, is_resource($GLOBALS['handle'])];
        $GLOBALS['faults'] = [];
        [$again, $fault, $later] = operationCaptureObserve(...$operations[2]);
        $rows[] = [$before, [$again, $fault === null, $later, is_resource($GLOBALS['handle'])]];
    }
}
PHP));
    }

    /** Intercept all three modules' filesystem boundaries; only private memory streams open. */
    private function fixture(): string
    {
        return $this->pmssInputObservationFixture('StreamCloseEvidenceFixture', 'scripts/lib/storageBenchmark/file.php', <<<'PHP'
function is_link($path) { return false; }
function is_file($path) { return true; }
function pmssUserFilePathIsSafe($path) { return true; }
function pmssRegularFilePathIsReadable($path) { return true; }
function lstat($path) { return ['mode' => 0100600]; }
function pmssRegularFileOpenVerified($path) { return fopen($path, 'r'); }
function fstat($handle) { return observe('stat', ['dev' => 7, 'ino' => 19, 'size' => 128]); }
function fseek($handle, $offset) { return observe(['seek', $offset], 0, 'seek'); }
function stream_get_contents($handle, $length) { return observe(['read', $length], "old\nlatest\npartial", 'read'); }
function flock($handle, $operation) { return observe('lock', true); }
function pmssLockFileHandleMatchesPath($handle, $path, $stat, &$opened) {
    $opened = ['size' => 128, 'nlink' => 1];
    return observe('identity', true);
}
function ftruncate($handle, $size) { return observe('truncate', true); }
function fflush($handle) { return observe('flush', true); }
// Release the real fixture handle before returning malformed evidence or throwing a close fault.
function fclose($handle) { return releaseThenObserve('close', $handle, $GLOBALS['closeResult']); }
function clearstatcache($clear, $path) { observe('cache'); }
function filesize($path) { return observe('size', 0); }
$operations = [
    [__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']],
    [__NAMESPACE__.'\\pmssLiveStatsLastLine', ['/fixture/resources.log']],
    [__NAMESPACE__.'\\pmssLighttpdAccessLogTrimFile', ['/fixture/access.log', 64, null]],
];
PHP
            .\pmssTestingMemoryStreamOpenSource('observe("open");')
            , ['observe', 'operationCaptureObserve', 'releaseThenObserve'], ['../liveStats.php', '../lighttpd/accessLog.php']);
    }
}
