<?php
/** Verify native mutation evidence in scripts/lib/lighttpd/accessLog.php with isolated memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class LighttpdAccessLogMutationSafetyTest extends TestCase
{
    /** Malformed file types must not reach open, locking or truncation. */
    public function testUnusableModesRefuseBeforeOpening(): void
    {
        $cases = [];
        foreach ([null, false, true, '33152', '0100600', 33152.0, INF, NAN, [], [0100600],
            0040700, 0120600, 0010600, 0] as $mode) $cases[] = ['mode' => $mode];
        $this->assertSame(array_fill(0, count($cases), [
            ['status' => 'skip', 'reason' => 'not_regular_file'], ['stat'], null, false, false,
        ]), $this->observe($cases));
    }

    /** Truthy substitutes cannot authorize the next operation or publish completion. */
    public function testNonTrueMutationResultsStopAtTheirBoundaryAndClose(): void
    {
        $cases = $expected = [];
        foreach (['lock', 'truncate', 'flush'] as $phase) {
            $events = ['stat', 'open', 'lock'];
            if ($phase !== 'lock') $events = array_merge($events, ['identity', 'truncate']);
            if ($phase === 'flush') $events[] = 'flush';
            $events[] = 'close';
            $result = ['status' => $phase === 'lock' ? 'skip' : 'error',
                'reason' => $phase === 'lock' ? 'lock_busy' : $phase.'_failed'];
            if ($phase !== 'lock') $result['sizeBefore'] = 128;
            foreach ([false, null, 0, 1, '1', 'true', [], [true], 1.0, INF, NAN] as $value) {
                $cases[] = ['phase' => $phase, 'value' => $value];
                $expected[] = [$result, $events, $phase === 'flush' ? '' : str_repeat('x', 128), false, false];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Both selection policies retain their result keys, bytes and operation order. */
    public function testNativeSuccessPreservesSizeAndAgeSelection(): void
    {
        $expected = [];
        foreach ([false, true] as $age) {
            $result = ['status' => 'trimmed', 'sizeBefore' => 128];
            $events = ['stat', 'open', 'lock', 'identity'];
            if ($age) { $result['reason'] = 'age'; $events = array_merge($events, ['seek', 'read']); }
            $result['sizeAfter'] = 0;
            $expected[] = [$result, array_merge($events, ['truncate', 'flush', 'close', 'cache', 'size']), '', false, false];
        }
        $this->assertSame($expected, $this->observe([[], ['age' => true]]));
    }

    /** Errors and exceptions keep their identity after closing the acquired stream. */
    public function testMutationThrowablesStillReleaseTheStream(): void
    {
        $cases = $expected = [];
        foreach (['lock', 'truncate', 'flush'] as $phase) {
            $events = ['stat', 'open', 'lock'];
            if ($phase !== 'lock') $events = array_merge($events, ['identity', 'truncate']);
            if ($phase === 'flush') $events[] = 'flush';
            $events[] = 'close';
            foreach ([\RuntimeException::class, \Error::class] as $kind) {
                $cases[] = ['fault' => $phase, 'kind' => $kind];
                $expected[] = [null, $events, $phase === 'flush' ? '' : str_repeat('x', 128), false, true];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Substitute every path probe and use only memory streams for native mutations. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('AccessLogMutationFixture', ['observe', 'operationObserve']).<<<'PHP'
function pmssUserFilePathIsSafe($path) { return true; }
function pmssRegularFilePathIsReadable($path) { return true; }
function lstat($path) {
    observe('stat'); return ['mode' => array_key_exists('mode', $GLOBALS['case']) ? $GLOBALS['case']['mode'] : 0100600];
}
function fopen($path, $mode) {
    observe('open'); return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate(str_repeat('x', 128));
}
function mutationResult($phase) {
    observe($phase, null, $phase);
    return ($GLOBALS['case']['phase'] ?? '') === $phase ? $GLOBALS['case']['value'] : true;
}
function flock($handle, $operation) { return mutationResult('lock'); }
function pmssLockFileHandleMatchesPath($handle, $path, $stat, &$opened) {
    observe('identity'); $opened = ['size' => 128, 'nlink' => 1, 'mtime' => 1]; return true;
}
function fseek($handle, $offset) { observe('seek'); return \fseek($handle, $offset); }
function fgets($handle, $limit) { observe('read'); return \fgets($handle, $limit); }
function ftruncate($handle, $size) { $result = mutationResult('truncate'); return $result === true ? \ftruncate($handle, $size) : $result; }
function fflush($handle) { $result = mutationResult('flush'); return $result === true ? \fflush($handle) : $result; }
function fclose($handle) {
    \rewind($handle); $GLOBALS['contents'] = \stream_get_contents($handle);
    observe('close'); return \fclose($handle);
}
function clearstatcache(...$args) { observe('cache'); }
function filesize($path) { return observe('size', 0); }
\set_error_handler(static function ($level, $message) { throw new \ErrorException($message, 0, $level); });
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/accessLog.php', 'AccessLogMutationFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['case'] = $case; $GLOBALS['handle'] = null; $GLOBALS['contents'] = null;
    $kind = $case['kind'] ?? null; $failure = $kind === null ? null : new $kind('mutation failure');
    $GLOBALS['faults'] = [($case['fault'] ?? '') => $failure];
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [__NAMESPACE__.'\pmssLighttpdAccessLogTrimFile', ['/fixture/access.log', empty($case['age']) ? 64 : 1024, 86400, 1800000000]]);
    $rows[] = [$result, $events, $GLOBALS['contents'], is_resource($GLOBALS['handle']), $failure !== null && $caught === $failure];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
