<?php
/** Verify quota selector and header-path guards with intercepted I/O and memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class QuotaBoundaryInputSafetyTest extends TestCase
{
    public function testFilesystemSelectorsAreCheckedBeforeCaptureAndKeepReportCaching(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('QuotaSelectorInputFixture', ['observe']).<<<'PHP'
function pmssQuotaReportCapture($command) { return observe($command, $GLOBALS['report']); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/quota/snapshotUsage.php',
            'QuotaSelectorInputFixture');
        $script .= <<<'PHP'
$GLOBALS['events'] = [];
$GLOBALS['report'] = ['rc' => 0, 'lines' => ['fixture report'], 'timed_out' => false];
$invalid = [];
foreach (['', '-', '--help', '-a', "\0", "\0/dev/fixture0", "/dev/fi\0xture0",
    "/dev/fixture0\0", "/dev/fixture0\0suffix"] as $path) {
    $invalid[] = pmssQuotaSnapshotFilesystemReport($path);
}
$refusals = [$invalid, $GLOBALS['events']];
$valid = [];
foreach (['/dev/fixture0', '/fixture/mount space', "/fixture/mount'quote",
    'relative/mount', '0', '/fixture/-mount'] as $index => $filesystem) {
    foreach ([0, 2, 124] as $rc) {
        $path = $filesystem.'/case-'.$rc;
        $GLOBALS['events'] = [];
        $GLOBALS['report'] = ['rc' => $rc, 'lines' => ['fixture '.$index], 'timed_out' => $rc === 124];
        $first = pmssQuotaSnapshotFilesystemReport($path);
        // A cached failure or timeout must not launch a second probe either.
        $GLOBALS['report'] = ['rc' => 99, 'lines' => [], 'timed_out' => false];
        $valid[] = [$first, pmssQuotaSnapshotFilesystemReport($path), $GLOBALS['events']];
    }
}
echo json_encode([$refusals, $valid]);
PHP;
        $expected = [];
        foreach (['/dev/fixture0', '/fixture/mount space', "/fixture/mount'quote",
            'relative/mount', '0', '/fixture/-mount'] as $index => $filesystem) {
            foreach ([0, 2, 124] as $rc) {
                $report = ['rc' => $rc, 'lines' => ['fixture '.$index], 'timed_out' => $rc === 124];
                $expected[] = [$report, $report,
                    ['LC_ALL=C repquota -u -n '.escapeshellarg($filesystem.'/case-'.$rc).' 2>&1']];
            }
        }
        $failure = ['rc' => 2, 'lines' => [], 'timed_out' => false];
        $this->assertSame([[array_fill(0, 9, $failure), []], $expected], $this->pmssRunInlinePhpJson($script));
    }

    public function testHeaderPathsAreCheckedBeforeFileOperationsAndKeepStreamOwnership(): void
    {
        // Exercise scripts/lib/quota/recovery.php without opening host paths.
        $script = \PMSS\Testing\ProcessFixture\source('QuotaHeaderPathInputFixture', ['observe', 'operationObserve']).<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingStreamLeaksClose;
function is_file($path) { return observe(['is_file', $path], true, 'is_file'); }
function fopen($path, $mode) {
    observe(['open', $path, $mode], null, 'open');
    return $GLOBALS['handle'] = pmssTestingMemoryStreamCreate();
}
function fread($handle, $length) {
    return observe(['read', $length],
        hex2bin($GLOBALS['type'] === 'user' ? '111fc0d900000000' : '2719c0d900000000'), 'read');
}
function fclose($handle) { observe(['close'], null, 'close'); return \fclose($handle); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/quota/recovery.php',
            'QuotaHeaderPathInputFixture');
        $script .= <<<'PHP'
$invalid = $valid = [];
foreach (['user', 'group'] as $type) {
    $GLOBALS['type'] = $type;
    foreach (['', "\0", "\0/fixture/aquota", "/fixture/aquota\0",
        "/fixture/aq\0uota", "/fixture/aquota\0suffix"] as $path) {
        $invalid[] = operationObserve(__NAMESPACE__.'\\pmssQuotaFileHeaderInvalid', [$path, $type]);
    }
    foreach (['/fixture/aquota', 'relative/aquota', '/fixture/quota space', "/fixture/quota'quote", '0'] as $path) {
        [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssQuotaFileHeaderInvalid', [$path, $type]);
        $valid[] = [$result, $events, (bool) pmssTestingStreamLeaksClose([$GLOBALS['handle']])];
    }
}
echo json_encode([$invalid, $valid]);
PHP;
        $expected = [];
        foreach (['user', 'group'] as $type) {
            foreach (['/fixture/aquota', 'relative/aquota', '/fixture/quota space', "/fixture/quota'quote", '0'] as $path) {
                $expected[] = [false, [['is_file', $path], ['open', $path, 'rb'], ['read', 8], ['close']], false];
            }
        }
        $this->assertSame([array_fill(0, 12, [false, []]), $expected], $this->pmssRunInlinePhpJson($script));
    }
}
