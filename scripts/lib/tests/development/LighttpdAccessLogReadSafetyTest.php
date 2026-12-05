<?php
/** Verify access-log age reads cannot authorize truncation after acquisition failures. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class LighttpdAccessLogReadSafetyTest extends TestCase
{
    private const LINE = "[01/Jan/2030:00:00:00 +0000] fixture entry\n";

    /** A failed seek must neither read from the wrong position nor use an old fallback mtime. */
    public function testFailedSeeksPreserveBytesAndCloseWithoutReading(): void
    {
        $cases = [];
        foreach ([-1, false, null, true, '0', 0.0, []] as $seek) $cases[] = ['seek' => $seek];
        $this->assertSame(array_fill(0, count($cases),
            [$this->skipped(), ['open', 'lock', 'identity', 'seek', 'close'], self::LINE, false, false]), $this->observe($cases));
    }

    /** Failed reads and unusable non-text captures cannot turn old metadata into age evidence. */
    public function testFailedReadsPreserveBytesAndCloseWithoutTruncating(): void
    {
        $cases = [];
        foreach ([false, null, true, 0, [], ''] as $read) $cases[] = ['read' => $read];
        $this->assertSame(array_fill(0, count($cases),
            [$this->skipped(), ['open', 'lock', 'identity', 'seek', 'read', 'close'], self::LINE, false, false]), $this->observe($cases));
    }

    /** Both throwable families still propagate unchanged after the acquired stream is closed. */
    public function testSeekAndReadThrowablesRetainCleanupAndIdentity(): void
    {
        $cases = $expected = [];
        foreach (['seek', 'read'] as $phase) {
            $events = ['open', 'lock', 'identity', 'seek'];
            if ($phase === 'read') $events[] = 'read';
            $events[] = 'close';
            foreach ([\RuntimeException::class, \Error::class] as $kind) $cases[] = ['fault' => $phase, 'kind' => $kind];
            array_push($expected, ...array_fill(0, 2, [null, $events, self::LINE, false, true]));
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** Size precedence, disabled caps, readable custom lines and timestamps keep their policies. */
    public function testUsableReadsAndIndependentSizePolicyRemainUnchanged(): void
    {
        $opened = ['open', 'lock', 'identity'];
        $read = array_merge($opened, ['seek', 'read']);
        $trim = ['status' => 'trimmed', 'sizeBefore' => 128, 'sizeAfter' => 0];
        $aged = ['status' => 'trimmed', 'sizeBefore' => 128, 'reason' => 'age', 'sizeAfter' => 0];
        $cases = [
            [[], [$this->skipped(), array_merge($read, ['close']), self::LINE, false, false]],
            [['read' => 'custom format'], [$aged, array_merge($read, ['truncate', 'flush', 'close']), '', false, false]],
            [['read' => "\n"], [$aged, array_merge($read, ['truncate', 'flush', 'close']), '', false, false]],
            [['read' => '[01/Jan/2020:00:00:00 +0000]'], [$aged, array_merge($read, ['truncate', 'flush', 'close']), '', false, false]],
            [['cap' => null], [$this->skipped(), array_merge($opened, ['close']), self::LINE, false, false]],
            [['cap' => 0], [$this->skipped(), array_merge($opened, ['close']), self::LINE, false, false]],
            // Read faults are irrelevant once the independent size limit has already selected truncation.
            [['threshold' => 64, 'fault' => 'read', 'kind' => \Error::class],
                [$trim, array_merge($opened, ['truncate', 'flush', 'close']), '', false, false]],
        ];
        $this->assertSame(array_column($cases, 1), $this->observe(array_column($cases, 0)));
    }

    private function skipped(): array
    {
        return ['status' => 'skip', 'reason' => 'below_threshold', 'sizeBefore' => 128];
    }

    /** Intercept scripts/lib/lighttpd/accessLog.php with private memory streams and fixed eligibility. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('AccessLogReadFixture', ['observe', 'operationObserve']).<<<'PHP'
function pmssUserFilePathIsSafe($path) { return true; }
function pmssRegularFilePathIsReadable($path) { return true; }
function lstat($path) { return ['mode' => 0100600]; }
function fopen($path, $mode) {
    observe('open');
    return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate($GLOBALS['line']);
}
function flock($handle, $operation) { return observe('lock', true); }
function pmssLockFileHandleMatchesPath($handle, $path, $stat, &$opened) {
    observe('identity'); $opened = ['size' => 128, 'nlink' => 1, 'mtime' => 1]; return true;
}
function fseek($handle, $offset) {
    observe('seek');
    return array_key_exists('seek', $GLOBALS['case']) ? $GLOBALS['case']['seek'] : \fseek($handle, $offset);
}
function fgets($handle, $limit) {
    observe('read');
    return array_key_exists('read', $GLOBALS['case']) ? $GLOBALS['case']['read'] : \fgets($handle, $limit);
}
function ftruncate($handle, $size) { observe('truncate'); return \ftruncate($handle, $size); }
function fflush($handle) { observe('flush'); return \fflush($handle); }
function fclose($handle) {
    \rewind($handle); $GLOBALS['contents'] = \stream_get_contents($handle);
    observe('close'); return \fclose($handle);
}
function clearstatcache(...$args) {}
function filesize($path) { return 0; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/accessLog.php', 'AccessLogReadFixture');
        $script .= '$cases = '.var_export($cases, true).';$line = '.var_export(self::LINE, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['case'] = $case; $GLOBALS['line'] = $line;
    $kind = $case['kind'] ?? null; $failure = $kind === null ? null : new $kind('read failure');
    $GLOBALS['faults'] = [($case['fault'] ?? '') => $failure];
    [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
        [__NAMESPACE__.'\pmssLighttpdAccessLogTrimFile',
            ['/fixture/access.log', $case['threshold'] ?? 1024, array_key_exists('cap', $case) ? $case['cap'] : 86400, 1800000000]]);
    $rows[] = [$result, $events, $GLOBALS['contents'], is_resource($GLOBALS['handle']), $failure !== null && $caught === $failure];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
