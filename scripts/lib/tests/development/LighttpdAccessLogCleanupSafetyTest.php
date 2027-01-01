<?php
/** Verify access-log closure evidence and competing faults using isolated memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';
require_once __DIR__.'/../../testing/lighttpdAccessLogFixture.php';

class LighttpdAccessLogCleanupSafetyTest extends LibraryFixtureTestCase
{
    /** A fresh oversized log converges after any refusal or fault in the preceding call. */
    private const RECOVERY = [['status' => 'trimmed', 'sizeBefore' => 128, 'sizeAfter' => 0],
        true, ['open', 'lock', 'identity', 'truncate', 'flush', 'close', 'cache', 'size'], '', false];

    /** Every pending result requires native true closure; no failed close reaches final metadata. */
    public function testClosureEvidenceAcrossEveryPendingResult(): void
    {
        $opened = ['open', 'lock', 'identity'];
        $cases = $expected = [];
        foreach ([
            ['lock', ['status' => 'skip', 'reason' => 'lock_busy'], ['open', 'lock'], false, false],
            ['identity', ['status' => 'skip', 'reason' => 'path_changed'], $opened, false, false],
            ['links', ['status' => 'skip', 'reason' => 'multiple_links'], $opened, false, false],
            ['below', ['status' => 'skip', 'reason' => 'below_threshold'], $opened, true, false],
            ['truncate', ['status' => 'error', 'reason' => 'truncate_failed'], array_merge($opened, ['truncate']), true, false],
            ['flush', ['status' => 'error', 'reason' => 'flush_failed'], array_merge($opened, ['truncate', 'flush']), true, true],
            ['size', ['status' => 'trimmed'], array_merge($opened, ['truncate', 'flush']), true, true],
            ['age', ['status' => 'trimmed'], array_merge($opened, ['seek', 'read', 'truncate', 'flush']), true, true],
        ] as [$scenario, $result, $events, $hasSize, $truncated]) {
            foreach ([true, false, null, 0, 1, '1', 'true', 0.0, 1.0, INF, -INF, NAN, [], [true]] as $close) {
                $cases[] = ['scenario' => $scenario, 'close' => $close];
                $outcome = $close === true ? $result : ['status' => 'error', 'reason' => 'close_failed'];
                if ($hasSize) $outcome['sizeBefore'] = 128;
                $trace = array_merge($events, ['close']);
                if ($close === true && $result['status'] === 'trimmed') {
                    if ($scenario === 'age') $outcome['reason'] = 'age';
                    $outcome['sizeAfter'] = 0;
                    $trace = array_merge($trace, ['cache', 'size']);
                }
                $expected[] = [$outcome, $trace, $truncated ? '' : str_repeat('x', 128), false, true, self::RECOVERY];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Cleanup faults supersede pending returns and I/O faults; false closure preserves thrown I/O objects. */
    public function testCompetingFaultsRetainPhpFinallyPrecedence(): void
    {
        $cases = $expected = [];
        foreach ([
            ['lock', ['open', 'lock']], ['identity', ['open', 'lock', 'identity']],
            ['seek', ['open', 'lock', 'identity', 'seek']],
            ['read', ['open', 'lock', 'identity', 'seek', 'read']],
            ['truncate', ['open', 'lock', 'identity', 'truncate']],
            ['flush', ['open', 'lock', 'identity', 'truncate', 'flush']],
        ] as [$phase, $events]) {
            foreach ([null, 'RuntimeException', 'Error'] as $kind) {
                foreach ([[true, null], [false, null], [true, 'RuntimeException'], [true, 'Error']] as [$close, $closeKind]) {
                    if ($kind === null && $closeKind === null) continue;
                    $cases[] = ['scenario' => in_array($phase, ['seek', 'read'], true) ? 'age' : $phase,
                        'phase' => $phase, 'kind' => $kind, 'close' => $close, 'closeKind' => $closeKind];
                    // A non-throwing phase still takes its ordinary refusal or success path before cleanup.
                    $trace = $kind === null && in_array($phase, ['seek', 'read'], true)
                        ? ['open', 'lock', 'identity', 'seek', 'read', 'truncate', 'flush'] : $events;
                    $truncated = $phase === 'flush' || ($kind === null && in_array($phase, ['seek', 'read'], true));
                    $expected[] = [null, array_merge($trace, ['close']), $truncated ? '' : str_repeat('x', 128), false, true, self::RECOVERY];
                }
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Unacquired resources never enter cleanup, even with a configured cleanup fault. */
    public function testFailedOpenNeverAttemptsClosure(): void
    {
        $cases = $expected = [];
        foreach ([false, null, true, 0, 1, 'stream', [], [true]] as $value) {
            $cases[] = ['open' => $value, 'closeKind' => 'Error'];
            $expected[] = [['status' => 'error', 'reason' => 'open_failed'], ['open'], null, false, true, self::RECOVERY];
        }
        foreach (['RuntimeException', 'Error'] as $kind) {
            $cases[] = ['phase' => 'open', 'kind' => $kind, 'closeKind' => 'Error'];
            $expected[] = [null, ['open'], null, false, true, self::RECOVERY];
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Intercept scripts/lib/lighttpd/accessLog.php; native I/O touches private memory streams only. */
    private function observe(array $cases): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('AccessLogCleanupFixture', 'scripts/lib/lighttpd/accessLog.php',
            \PMSS\Testing\LighttpdAccessLogFixture\source('AccessLogCleanupFixture',
            ['fopen', 'flock', 'pmssLockFileHandleMatchesPath', 'ftruncate', 'fflush', 'fclose', 'clearstatcache', 'filesize']).<<<'PHP'
function fopen($path, $mode) {
    observe('open');
    return $GLOBALS['handle'] = array_key_exists('open', $GLOBALS['case']) ? $GLOBALS['case']['open'] : \pmssTestingMemoryStreamCreate(str_repeat('x', 128));
}
function flock($handle, $operation) { return observe('lock', $GLOBALS['scenario'] !== 'lock'); }
function pmssLockFileHandleMatchesPath($handle, $path, $stat, &$opened) {
    $opened = ['size' => 128, 'nlink' => $GLOBALS['scenario'] === 'links' ? 2 : 1, 'mtime' => 1];
    return observe('identity', $GLOBALS['scenario'] !== 'identity');
}
function ftruncate($handle, $size) {
    observe('truncate'); return $GLOBALS['scenario'] !== 'truncate' && \ftruncate($handle, $size);
}
function fflush($handle) { return observe('flush', $GLOBALS['scenario'] !== 'flush'); }
function fclose($handle) {
    \rewind($handle); $GLOBALS['contents'] = \stream_get_contents($handle); \fclose($handle);
    return observe('close', array_key_exists('close', $GLOBALS['case']) ? $GLOBALS['case']['close'] : true);
}
function clearstatcache(...$args) { observe('cache'); }
function filesize($path) { return observe('size', 0); }
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
        ).\pmssTestingCaseRowsSource($cases, <<<'PHP'
    $GLOBALS['handle'] = $GLOBALS['contents'] = null;
    $GLOBALS['scenario'] = $scenario = $case['scenario'] ?? 'size';
    $kind = $case['kind'] ?? null; $closeKind = $case['closeKind'] ?? null;
    $failure = $kind === null ? null : new $kind('I/O fault');
    $closeFailure = $closeKind === null ? null : new $closeKind('cleanup fault');
    $GLOBALS['faults'] = [($case['phase'] ?? '') => $failure, 'close' => $closeFailure];
    [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\pmssLighttpdAccessLogTrimFile', ['/fixture/access.log',
            in_array($scenario, ['age', 'below'], true) ? 1024 : 64, $scenario === 'age' ? 86400 : null, 1800000000]);
    $expectedFault = in_array('close', $events, true) && $closeFailure !== null ? $closeFailure : $failure;
    $before = [$result, $events, $GLOBALS['contents'], is_resource($GLOBALS['handle']), $caught === $expectedFault];
    // Reset injected observations only after recording the failed call's bytes, ownership and identity.
    $GLOBALS['case'] = $GLOBALS['faults'] = [];
    $GLOBALS['scenario'] = 'size';
    [$again, $fault, $later] = operationCaptureObserve(__NAMESPACE__.'\pmssLighttpdAccessLogTrimFile', ['/fixture/access.log', 64, null]);
    $rows[] = array_merge($before, [[$again, $fault === null, $later, $GLOBALS['contents'], is_resource($GLOBALS['handle'])]]);
PHP));
    }
}
