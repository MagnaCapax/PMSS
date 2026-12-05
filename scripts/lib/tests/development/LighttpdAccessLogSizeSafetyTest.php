<?php
/** Verify access-log completion requires acquired size evidence after stream cleanup. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class LighttpdAccessLogSizeSafetyTest extends TestCase
{
    /** False or malformed metadata must not become a successful zero-byte observation. */
    public function testUnusableFinalSizesReportFailureAfterCleanup(): void
    {
        $cases = [];
        foreach ([false, null, true, '0', '128', 0.0, 128.5, INF, -INF, NAN, -1, [], [1]] as $size) {
            $cases[] = ['size' => $size];
        }
        $error = ['status' => 'error', 'reason' => 'stat_failed', 'sizeBefore' => 128];
        $this->assertSame(array_fill(0, count($cases), [$error, $this->events(), false, false]), $this->observe($cases));
    }

    /** Concurrent appends may leave a positive size; the observation is preserved without retries. */
    public function testNativeNonnegativeSizesRetainTheirValuesAndResultOrder(): void
    {
        $cases = []; $expected = [];
        foreach ([0, 1, 128, PHP_INT_MAX] as $size) {
            $cases[] = ['size' => $size];
            $expected[] = [['status' => 'trimmed', 'sizeBefore' => 128, 'sizeAfter' => $size], $this->events(), false, false];
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Age-selected truncation retains its reason only when final size acquisition succeeds. */
    public function testAgeSelectionUsesTheSameFinalSizeGuard(): void
    {
        $this->assertSame([
            [['status' => 'trimmed', 'sizeBefore' => 128, 'reason' => 'age', 'sizeAfter' => 0], $this->events(), false, false],
            [['status' => 'error', 'reason' => 'stat_failed', 'sizeBefore' => 128], $this->events(), false, false],
        ], $this->observe([['age' => true, 'size' => 0], ['age' => true, 'size' => false]]));
    }

    /** Existing skip, truncate, flush and close failures never attempt final size acquisition. */
    public function testEarlierResultsRetainPrecedenceWithoutFinalReads(): void
    {
        $expected = []; $cases = [];
        foreach (['lock', 'identity', 'truncate', 'flush', 'close', 'skip'] as $phase) {
            $cases[] = ['phase' => $phase];
            $events = ['open', 'lock'];
            if ($phase !== 'lock') $events[] = 'identity';
            if (in_array($phase, ['truncate', 'flush', 'close'], true)) $events[] = 'truncate';
            if (in_array($phase, ['flush', 'close'], true)) $events[] = 'flush';
            $events[] = 'close';
            $reason = ['lock' => 'lock_busy', 'identity' => 'path_changed', 'skip' => 'below_threshold'][$phase] ?? $phase.'_failed';
            $result = ['status' => in_array($phase, ['lock', 'identity', 'skip'], true) ? 'skip' : 'error', 'reason' => $reason];
            if (!in_array($phase, ['lock', 'identity'], true)) $result['sizeBefore'] = 128;
            $expected[] = [$result, $events, false, false];
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Both throwable families still propagate unchanged after the acquired stream is closed. */
    public function testFinalSizeThrowablesKeepIdentityAndClosedHandles(): void
    {
        $cases = [['kind' => \RuntimeException::class], ['kind' => \Error::class]];
        $this->assertSame(array_fill(0, 2, [null, $this->events(), false, true]), $this->observe($cases));
    }

    /** Successful work retains cache invalidation and original path bytes before the final read. */
    private function events(): array
    {
        return ['open', 'lock', 'identity', 'truncate', 'flush', 'close',
            ['cache', true, '/fixture/access.log'], ['size', '/fixture/access.log']];
    }

    /** Intercept scripts/lib/lighttpd/accessLog.php using private memory streams and no host paths. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('AccessLogSizeFixture', ['observe', 'operationObserve']).<<<'PHP'
function pmssUserFilePathIsSafe($path) { return true; }
function pmssRegularFilePathIsReadable($path) { return true; }
function lstat($path) { return ['mode' => 0100600]; }
function fopen($path, $mode) {
    observe('open');
    return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate(str_repeat('x', 128));
}
function flock($handle, $operation) { return observe('lock', $GLOBALS['phase'] !== 'lock'); }
function pmssLockFileHandleMatchesPath($handle, $path, $stat, &$opened) {
    $opened = ['size' => 128, 'nlink' => 1, 'mtime' => 1];
    return observe('identity', $GLOBALS['phase'] !== 'identity');
}
function ftruncate($handle, $size) { observe('truncate'); return $GLOBALS['phase'] !== 'truncate' && \ftruncate($handle, $size); }
function fflush($handle) { observe('flush'); return $GLOBALS['phase'] !== 'flush' && \fflush($handle); }
function fclose($handle) { \fclose($handle); return observe('close', $GLOBALS['phase'] !== 'close'); }
function clearstatcache(...$args) { observe(array_merge(['cache'], $args), null, 'cache'); }
function filesize($path) { return observe(['size', $path], $GLOBALS['size'], 'size'); }
\set_error_handler(static function ($level, $message) { throw new \ErrorException($message, 0, $level); });
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/accessLog.php', 'AccessLogSizeFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['phase'] = $case['phase'] ?? '';
    $GLOBALS['size'] = array_key_exists('size', $case) ? $case['size'] : 0;
    $kind = $case['kind'] ?? null;
    $failure = $kind === null ? null : new $kind('size failure');
    $GLOBALS['faults'] = ['size' => $failure];
    $age = !empty($case['age']);
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture', [__NAMESPACE__.'\pmssLighttpdAccessLogTrimFile',
        ['/fixture/access.log', $age || $GLOBALS['phase'] === 'skip' ? 1024 : 64, $age ? 86400 : null, 1800000000]]);
    $rows[] = [$result, $events, is_resource($GLOBALS['handle']), $failure !== null && $caught === $failure];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
