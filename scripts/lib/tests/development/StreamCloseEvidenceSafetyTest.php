<?php
/** Verify native closure evidence before reservation, tail or access-log completion. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StreamCloseEvidenceSafetyTest extends TestCase
{
    public function testMalformedCloseResultsCannotCertifyAnyCompletion(): void
    {
        $script = $this->fixture().<<<'PHP'
$containers = \pmssTestingTextContainerValues('true', $stream, 'conversion fault');
// Every operation reaches closure with usable input; only the completion observation changes.
$values = array_merge([true, false, null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', 'true'],
    array_values($containers));
$rows = [];
try {
    foreach ($values as $value) {
        $GLOBALS['closeResult'] = $value;
        $GLOBALS['faults'] = [];
        foreach ($operations as $operation) {
            $GLOBALS['events'] = [];
            [$result, $caught] = pmssTestingOperationCapture($operation[0], $operation[1]);
            $rows[] = [$result, $caught === null, $GLOBALS['events'], is_resource($GLOBALS['handle'])];
        }
    }
    $stillOpen = is_resource($stream);
} finally {
    \fclose($stream);
}
echo json_encode([$rows, $stillOpen, is_resource($containers['closed']),
    $containers['stringable']->calls, $containers['exception']->calls, $containers['error']->calls]);
PHP;
        $success = [
            [['dev' => 7, 'ino' => 19], true, ['open', 'stat', 'close'], false],
            ['latest', true, ['open', 'stat', ['seek', 0], ['read', 1024], 'close'], false],
            [['status' => 'trimmed', 'sizeBefore' => 128, 'sizeAfter' => 0], true,
                array_merge($this->trimEvents(), ['cache', 'size']), false],
        ];
        $rows = array_merge($success, ...array_fill(0, 23, $this->failures()));
        // Returned resources stay caller-owned, and plausible text objects must never be converted.
        $this->assertSame([$rows, true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testCloseThrowablesRetainIdentityAfterStreamRelease(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('close fault'), new \Error('close fault')] as $failure) {
    $GLOBALS['closeResult'] = true;
    $GLOBALS['faults'] = ['close' => $failure];
    foreach ($operations as $operation) {
        $GLOBALS['events'] = [];
        [$result, $caught] = pmssTestingOperationCapture($operation[0], $operation[1]);
        $rows[] = [$result, $caught === $failure, $GLOBALS['events'], is_resource($GLOBALS['handle'])];
    }
}
echo json_encode($rows);
PHP;
        $expected = $this->failures();
        // A close throwable supersedes a result without becoming a synthesized close_failed record.
        $expected[2][0] = null;
        $this->assertSame(array_merge($expected, $expected), $this->pmssRunInlinePhpJson($script));
    }

    /** Closure refusal retains each caller's failure shape and prevents final pathname observations. */
    private function failures(): array
    {
        return [
            [null, true, ['open', 'stat', 'close'], false],
            [null, true, ['open', 'stat', ['seek', 0], ['read', 1024], 'close'], false],
            [['status' => 'error', 'reason' => 'close_failed', 'sizeBefore' => 128], true, $this->trimEvents(), false],
        ];
    }

    /** Pin destructive-work order independently of its result decoder. */
    private function trimEvents(): array
    {
        return ['open', 'lock', 'identity', 'truncate', 'flush', 'close'];
    }

    /** Intercept all three modules' filesystem boundaries; only private memory streams open. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('StreamCloseEvidenceFixture', ['observe']).'require_once '
            .var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function is_link($path) { return false; }
function is_file($path) { return true; }
function pmssUserFilePathIsSafe($path) { return true; }
function pmssRegularFilePathIsReadable($path) { return true; }
function lstat($path) { return ['mode' => 0100600]; }
function fopen($path, $mode) { observe('open'); return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate(); }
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
function fclose($handle) { \fclose($handle); return observe('close', $GLOBALS['closeResult']); }
function clearstatcache($clear, $path) { observe('cache'); }
function filesize($path) { return observe('size', 0); }
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
$operations = [
    [__NAMESPACE__.'\\storageBenchmarkFileReserve', ['/fixture/reserved.dat']],
    [__NAMESPACE__.'\\pmssLiveStatsLastLine', ['/fixture/resources.log']],
    [__NAMESPACE__.'\\pmssLighttpdAccessLogTrimFile', ['/fixture/access.log', 64, null]],
];
PHP;
        foreach (['scripts/lib/storageBenchmark/file.php', 'scripts/lib/liveStats.php',
            'scripts/lib/lighttpd/accessLog.php'] as $path) {
            $script .= $this->pmssInlinePhpLibraryInNamespace($path, 'StreamCloseEvidenceFixture');
        }
        return $script;
    }
}
