<?php
/** Verify access-log age reads cannot authorize truncation after acquisition failures. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class LighttpdAccessLogReadSafetyTest extends TestCase
{
    private const LINE = "[01/Jan/2030:00:00:00 +0000] fixture entry\n";

    /** A failed seek must neither read from the wrong position nor use an old fallback mtime. */
    public function testFailedSeeksPreserveBytesAndCloseWithoutReading(): void
    {
        $cases = [];
        foreach ([-1, false, null, true, '0', 0.0, []] as $seek) $cases[] = ['seek' => $seek];
        foreach ($this->observe($cases) as $row) {
            $this->assertSame([$this->skipped(), ['open', 'lock', 'identity', 'seek', 'close'], self::LINE, false, false], $row);
        }
    }

    /** Failed reads and unusable non-text captures cannot turn old metadata into age evidence. */
    public function testFailedReadsPreserveBytesAndCloseWithoutTruncating(): void
    {
        $cases = [];
        foreach ([false, null, true, 0, [], ''] as $read) $cases[] = ['read' => $read];
        foreach ($this->observe($cases) as $row) {
            $this->assertSame([$this->skipped(), ['open', 'lock', 'identity', 'seek', 'read', 'close'], self::LINE, false, false], $row);
        }
    }

    /** Both throwable families still propagate unchanged after the acquired stream is closed. */
    public function testSeekAndReadThrowablesRetainCleanupAndIdentity(): void
    {
        foreach (['seek', 'read'] as $phase) {
            foreach ([\RuntimeException::class, \Error::class] as $kind) {
                $events = ['open', 'lock', 'identity', 'seek'];
                if ($phase === 'read') $events[] = 'read';
                $events[] = 'close';
                $this->assertSame([[null, $events, self::LINE, false, true]], $this->observe([['fault' => $phase, 'kind' => $kind]]));
            }
        }
    }

    /** Size precedence, disabled caps, readable custom lines and timestamps keep their policies. */
    public function testUsableReadsAndIndependentSizePolicyRemainUnchanged(): void
    {
        $opened = ['open', 'lock', 'identity'];
        $read = array_merge($opened, ['seek', 'read']);
        $trim = ['status' => 'trimmed', 'sizeBefore' => 128, 'sizeAfter' => 0];
        $aged = ['status' => 'trimmed', 'sizeBefore' => 128, 'reason' => 'age', 'sizeAfter' => 0];
        foreach ([
            [[], $this->skipped(), array_merge($read, ['close']), self::LINE],
            [['read' => 'custom format'], $aged, array_merge($read, ['truncate', 'flush', 'close']), ''],
            [['read' => "\n"], $aged, array_merge($read, ['truncate', 'flush', 'close']), ''],
            [['read' => '[01/Jan/2020:00:00:00 +0000]'], $aged, array_merge($read, ['truncate', 'flush', 'close']), ''],
            [['cap' => null], $this->skipped(), array_merge($opened, ['close']), self::LINE],
            [['cap' => 0], $this->skipped(), array_merge($opened, ['close']), self::LINE],
            // Read faults are irrelevant once the independent size limit has already selected truncation.
            [['threshold' => 64, 'fault' => 'read', 'kind' => \Error::class], $trim,
                array_merge($opened, ['truncate', 'flush', 'close']), ''],
        ] as [$case, $result, $events, $contents]) {
            $this->assertSame([[$result, $events, $contents, false, false]], $this->observe([$case]));
        }
    }

    private function skipped(): array
    {
        return ['status' => 'skip', 'reason' => 'below_threshold', 'sizeBefore' => 128];
    }

    /** Intercept scripts/lib/lighttpd/accessLog.php with private memory streams and fixed eligibility. */
    private function observe(array $cases): array
    {
        $script = 'namespace AccessLogReadFixture; use function pmssTestingOperationCapture;'.
            'require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
function pmssUserFilePathIsSafe($path) { return true; }
function pmssRegularFilePathIsReadable($path) { return true; }
function lstat($path) { return ['mode' => 0100600]; }
function fopen($path, $mode) {
    $GLOBALS['events'][] = 'open';
    return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate($GLOBALS['line']);
}
function flock($handle, $operation) { $GLOBALS['events'][] = 'lock'; return true; }
function pmssLockFileHandleMatchesPath($handle, $path, $stat, &$opened) {
    $GLOBALS['events'][] = 'identity'; $opened = ['size' => 128, 'nlink' => 1, 'mtime' => 1]; return true;
}
function observation($phase) {
    $GLOBALS['events'][] = $phase;
    if (($GLOBALS['case']['fault'] ?? null) === $phase) throw $GLOBALS['failure'];
}
function fseek($handle, $offset) {
    observation('seek');
    return array_key_exists('seek', $GLOBALS['case']) ? $GLOBALS['case']['seek'] : \fseek($handle, $offset);
}
function fgets($handle, $limit) {
    observation('read');
    return array_key_exists('read', $GLOBALS['case']) ? $GLOBALS['case']['read'] : \fgets($handle, $limit);
}
function ftruncate($handle, $size) { $GLOBALS['events'][] = 'truncate'; return \ftruncate($handle, $size); }
function fflush($handle) { $GLOBALS['events'][] = 'flush'; return \fflush($handle); }
function fclose($handle) {
    \rewind($handle); $GLOBALS['contents'] = \stream_get_contents($handle);
    $GLOBALS['events'][] = 'close'; return \fclose($handle);
}
function clearstatcache(...$args) {}
function filesize($path) { return 0; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/accessLog.php', 'AccessLogReadFixture');
        $script .= '$cases = '.var_export($cases, true).';$line = '.var_export(self::LINE, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['case'] = $case; $GLOBALS['events'] = []; $GLOBALS['line'] = $line;
    $kind = $case['kind'] ?? null; $failure = $kind === null ? null : new $kind('read failure');
    [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\pmssLighttpdAccessLogTrimFile',
        ['/fixture/access.log', $case['threshold'] ?? 1024, array_key_exists('cap', $case) ? $case['cap'] : 86400, 1800000000]);
    $rows[] = [$result, $GLOBALS['events'], $GLOBALS['contents'], is_resource($GLOBALS['handle']), $failure !== null && $caught === $failure];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
