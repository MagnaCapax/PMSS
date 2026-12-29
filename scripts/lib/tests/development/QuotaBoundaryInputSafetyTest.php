<?php
/** Verify quota selector and header-path guards with intercepted I/O and memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';

class QuotaBoundaryInputSafetyTest extends InputObservationTestCase
{
    public function testFilesystemSelectorsAreCheckedBeforeCaptureAndKeepReportCaching(): void
    {
        $filesystems = ['/dev/fixture0', '/fixture/mount space', "/fixture/mount'quote",
            'relative/mount', '0', '/fixture/-mount'];
        $expected = [];
        foreach ($filesystems as $index => $filesystem) {
            foreach ([0, 2, 124] as $rc) {
                $report = ['rc' => $rc, 'lines' => ['fixture '.$index], 'timed_out' => $rc === 124];
                $expected[] = [$report, $report,
                    ['LC_ALL=C repquota -u -n '.escapeshellarg($filesystem.'/case-'.$rc).' 2>&1']];
            }
        }
        $failure = ['rc' => 2, 'lines' => [], 'timed_out' => false];
        $this->assertSame([[array_fill(0, 9, $failure), []], $expected], $this->pmssRunInlinePhpJson(
            $this->pmssObservationLibraryFixture('QuotaSelectorInputFixture', 'scripts/lib/quota/snapshotUsage.php', <<<'PHP'
function pmssQuotaReportCapture($command) { return observe($command, $GLOBALS['report']); }
PHP
            , ['observe'])
            .'$filesystems = '.var_export($filesystems, true).';'.\pmssTestingJsonReportSource(<<<'PHP'
$GLOBALS['events'] = [];
$GLOBALS['report'] = ['rc' => 0, 'lines' => ['fixture report'], 'timed_out' => false];
foreach (['', '-', '--help', '-a', "\0", "\0/dev/fixture0", "/dev/fi\0xture0",
    "/dev/fixture0\0", "/dev/fixture0\0suffix"] as $path) {
    $invalid[] = pmssQuotaSnapshotFilesystemReport($path);
}
$refusals = [$invalid, $GLOBALS['events']];
$valid = [];
foreach ($filesystems as $index => $filesystem) {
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
PHP, '[$refusals, $valid]', '$invalid = [];')));
    }

    public function testHeaderPathsAreCheckedBeforeFileOperationsAndKeepStreamOwnership(): void
    {
        $paths = ['/fixture/aquota', 'relative/aquota', '/fixture/quota space', "/fixture/quota'quote", '0'];
        $expected = [];
        foreach (['user', 'group'] as $type) {
            foreach ($paths as $path) {
                $expected[] = [false, [['is_file', $path], ['open', $path, 'rb'], ['read', 8], ['close']], false];
            }
        }
        // Exercise scripts/lib/quota/recovery.php without opening host paths.
        $this->assertSame([array_fill(0, 12, [false, []]), $expected], $this->pmssRunInlinePhpJson(
            $this->pmssObservationLibraryFixture('QuotaHeaderPathInputFixture', 'scripts/lib/quota/recovery.php', <<<'PHP'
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
PHP
            , ['observe', 'operationObserve'])
            .'$paths = '.var_export($paths, true).';'.\pmssTestingJsonReportSource(<<<'PHP'
foreach (['user', 'group'] as $type) {
    foreach (['', "\0", "\0/fixture/aquota", "/fixture/aquota\0",
        "/fixture/aq\0uota", "/fixture/aquota\0suffix"] as $path) {
        $invalid[] = operationObserve(__NAMESPACE__.'\\pmssQuotaFileHeaderInvalid', [$path, $type]);
    }
    foreach ($paths as $path) {
        [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssQuotaFileHeaderInvalid', [$path, $type]);
        $valid[] = [$result, $events, (bool) pmssTestingStreamLeaksClose([$GLOBALS['handle']])];
    }
}
PHP, '[$invalid, $valid]', '$invalid = $valid = [];')));
    }
}
