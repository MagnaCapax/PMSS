<?php
/** Verify access-log metadata cannot authorize truncation through missing fields or scalar casts. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class LighttpdAccessLogMetadataSafetyTest extends TestCase
{
    /** A direct age probe must refuse unusable size evidence before touching its stream. */
    public function testAgeProbeRejectsMalformedSizesBeforeReading(): void
    {
        $script = <<<'PHP'
namespace AccessLogAgeMetadataFixture;
function fseek(...$args) { throw new \RuntimeException('unexpected read'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/accessLog.php', 'AccessLogAgeMetadataFixture');
        $script .= <<<'PHP'
$rows = [];
foreach ([null, false, true, '128', 128.5, 1.0, -1, 0, [], [1]] as $size) {
    $rows[] = pmssLighttpdAccessLogIsStale(null, ['size' => $size, 'mtime' => 1], 86400, 1800000000);
}
$rows[] = pmssLighttpdAccessLogIsStale(null, ['mtime' => 1], 86400, 1800000000);
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 11, false), $this->pmssRunInlinePhpJson($script));
    }

    /** Use an oversize log so unsafe casts or link defaults would otherwise reach truncation. */
    public function testMalformedSizeAndLinkEvidenceSkipsWithoutReadingOrTruncating(): void
    {
        $cases = []; $expected = [];
        foreach (['size', 'nlink'] as $key) {
            foreach ([null, false, true, '128', '1', 128.5, 1.0, INF, -INF, NAN, -1, [], [1]] as $value) {
                $stat = ['size' => 128, 'nlink' => 1, 'mtime' => 1];
                $stat[$key] = $value;
                $cases[] = [$stat, 64, 86400];
                $expected[] = [['status' => 'skip', 'reason' => $key === 'size' ? 'path_changed' : 'multiple_links'],
                    ['open', 'lock', 'identity', 'close'], 'custom log entry', false];
            }
            // An absent key must fail just as explicitly malformed metadata does.
            $stat = ['size' => 128, 'nlink' => 1, 'mtime' => 1];
            unset($stat[$key]);
            $cases[] = [$stat, 64, 86400];
            $expected[] = [['status' => 'skip', 'reason' => $key === 'size' ? 'path_changed' : 'multiple_links'],
                ['open', 'lock', 'identity', 'close'], 'custom log entry', false];
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    /** A custom first line leaves mtime as the sole age evidence. */
    public function testUnknownFallbackMtimePreservesLogAndClosesItsStream(): void
    {
        $cases = [];
        foreach ([null, false, true, '1', '1suffix', 1.0, [], [1]] as $mtime) {
            $cases[] = [['size' => 128, 'nlink' => 1, 'mtime' => $mtime], 1024, 86400];
        }
        $cases[] = [['size' => 128, 'nlink' => 1], 1024, 86400];
        $expected = [['status' => 'skip', 'reason' => 'below_threshold', 'sizeBefore' => 128],
            ['open', 'lock', 'identity', 'seek', 'read', 'close'], 'custom log entry', false];
        $this->assertSame(array_fill(0, count($cases), $expected), $this->observe($cases));
    }

    /** Size precedence, signed mtimes, usable timestamps and disabled caps retain their policies. */
    public function testValidMetadataRetainsSizePrecedenceAgeAndDisabledCaps(): void
    {
        $base = ['size' => 128, 'nlink' => 1, 'mtime' => 1];
        $skipped = ['status' => 'skip', 'reason' => 'below_threshold', 'sizeBefore' => 128];
        $trimmed = ['status' => 'trimmed', 'sizeBefore' => 128, 'sizeAfter' => 0];
        $aged = ['status' => 'trimmed', 'sizeBefore' => 128, 'reason' => 'age', 'sizeAfter' => 0];
        $opened = ['open', 'lock', 'identity'];
        $read = array_merge($opened, ['seek', 'read']);
        $this->assertSame([
            [$trimmed, array_merge($opened, ['truncate', 'flush', 'close']), '', false],
            [$trimmed, array_merge($opened, ['truncate', 'flush', 'close']), '', false],
            // Native fallback times can expire a log, including a pre-epoch mtime.
            [$aged, array_merge($read, ['truncate', 'flush', 'close']), '', false],
            [$aged, array_merge($read, ['truncate', 'flush', 'close']), '', false],
            [$skipped, array_merge($read, ['close']), 'custom log entry', false],
            [$skipped, array_merge($opened, ['close']), 'custom log entry', false],
            [$skipped, array_merge($opened, ['close']), 'custom log entry', false],
            [$skipped, array_merge($opened, ['close']), 'custom log entry', false],
            [$aged, array_merge($read, ['truncate', 'flush', 'close']), '', false],
            [$skipped, array_merge($read, ['close']), '[01/Jan/2030:00:00:00 +0000]', false],
            [['status' => 'skip', 'reason' => 'below_threshold', 'sizeBefore' => 0],
                array_merge($opened, ['close']), 'custom log entry', false],
        ], $this->observe([
            [$base, 64, 86400], [array_replace($base, ['mtime' => null]), 64, 86400],
            [$base, 1024, 86400], [array_replace($base, ['mtime' => -1]), 1024, 86400],
            [array_replace($base, ['mtime' => 1800000000]), 1024, 86400],
            [$base, 1024, null], [$base, 1024, 0], [$base, 1024, -1],
            // A valid first-line timestamp remains authoritative without fallback evidence.
            [array_replace($base, ['mtime' => null]), 1024, 86400, '[01/Jan/2020:00:00:00 +0000]'],
            [$base, 1024, 86400, '[01/Jan/2030:00:00:00 +0000]'],
            [array_replace($base, ['size' => 0]), 1024, 86400],
        ]));
    }

    /** Intercept scripts/lib/lighttpd/accessLog.php; every acquired stream is private memory. */
    private function observe(array $cases): array
    {
        $script = <<<'PHP'
namespace AccessLogMetadataFixture;
// Eligibility checks stay fixed so only opened-inode metadata controls the decision.
function pmssUserFilePathIsSafe($path) { return true; }
function pmssRegularFilePathIsReadable($path) { return true; }
function lstat($path) { return ['mode' => 0100600]; }
function fopen($path, $mode) {
    $GLOBALS['events'][] = 'open';
    return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate($GLOBALS['line']);
}
function flock($handle, $operation) { $GLOBALS['events'][] = 'lock'; return true; }
function pmssLockFileHandleMatchesPath($handle, $path, $stat, &$opened) {
    $GLOBALS['events'][] = 'identity'; $opened = $GLOBALS['stat']; return true;
}
function fseek($handle, $offset) { $GLOBALS['events'][] = 'seek'; return \fseek($handle, $offset); }
function fgets($handle, $limit) { $GLOBALS['events'][] = 'read'; return \fgets($handle, $limit); }
function ftruncate($handle, $size) { $GLOBALS['events'][] = 'truncate'; return \ftruncate($handle, $size); }
function fflush($handle) { $GLOBALS['events'][] = 'flush'; return \fflush($handle); }
function fclose($handle) {
    // Capture surviving bytes before closure to detect accidental destructive work on skips.
    \rewind($handle); $GLOBALS['contents'] = \stream_get_contents($handle);
    $GLOBALS['events'][] = 'close'; return \fclose($handle);
}
function clearstatcache(...$args) {}
function filesize($path) { return 0; }
PHP;
        $script .= 'require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/lighttpd/accessLog.php', 'AccessLogMetadataFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case) {
    [$stat, $threshold, $cap] = $case;
    $GLOBALS['line'] = $case[3] ?? 'custom log entry';
    $GLOBALS['stat'] = $stat; $GLOBALS['events'] = [];
    $result = pmssLighttpdAccessLogTrimFile('/fixture/access.log', $threshold, $cap, 1800000000);
    $rows[] = [$result, $GLOBALS['events'], $GLOBALS['contents'], is_resource($GLOBALS['handle'])];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
