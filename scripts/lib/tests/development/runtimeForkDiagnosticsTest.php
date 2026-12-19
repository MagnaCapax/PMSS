<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';

class RuntimeForkDiagnosticsTest extends LibraryFixtureTestCase
{
    public function testProcessScanClosesDirectoryAndPreservesResults(): void
    {
        $results = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('ForkScanFixture', 'scripts/lib/runtime/commandDiagnostics.php',
            'require_once '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
use function pmssTestingOperationCapture;
function opendir($path) { return $GLOBALS['scanOpen'] ? \pmssTestingMemoryStreamCreate() : false; }
function readdir($handle) {
    if ($GLOBALS['scanEntries'] !== []) return array_shift($GLOBALS['scanEntries']);
    if ($GLOBALS['scanFailure'] !== null) throw $GLOBALS['scanFailure'];
    return false;
}
function closedir($handle) { $GLOBALS['scanClosed'][] = 'directory-handle'; \fclose($handle); }
// Keep diagnostics hermetic: no host reads or cgroup traversal.
function is_readable($path) { return false; }
function pmssCgroupSelfPath() { return ''; }
PHP).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['success', 'empty', 'open-failure', 'exception', 'error'] as $case) {
    $GLOBALS['scanOpen'] = $case !== 'open-failure';
    $GLOBALS['scanEntries'] = $case === 'empty' ? [] : ['.', '..', 'self', '1', '12', '12x'];
    $GLOBALS['scanFailure'] = $case === 'exception' ? new \RuntimeException('scan failed')
        : ($case === 'error' ? new \Error('scan failed') : null);
    $GLOBALS['scanClosed'] = [];
    $logs = [];
    [, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssDumpForkDiagnostics',
        [$case, static function ($line) use (&$logs) { $logs[] = $line; }]);
    $rows[$case] = [
        'closed' => $GLOBALS['scanClosed'],
        'sameThrowable' => $caught === $GLOBALS['scanFailure'],
        'logs' => $logs,
    ];
}
PHP)
        );

        foreach ($results as $case => $result) {
            $this->pmssAssertArraySubsetSame(['closed' => $case === 'open-failure' ? [] : ['directory-handle'],
                'sameThrowable' => true], $result, $case.' ');
            $failed = $case === 'exception' || $case === 'error';
            $this->assertSame($failed ? 1 : 2, count($result['logs']), $case.': failed scans must not report a partial count');
            if (!$failed) {
                $count = $case === 'open-failure' ? 'n/a' : ($case === 'empty' ? '0' : '2');
                $this->assertSame('[FORK] diag: kernel procs='.$count.' pid_max=n/a threads_max=n/a loadavg=n/a', $result['logs'][1]);
            }
        }
    }
}
