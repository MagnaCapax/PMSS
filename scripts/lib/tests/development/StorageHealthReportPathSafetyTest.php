<?php
/** Verify storage-health report path refusal and valid/default path contracts without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/inputFixture.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageHealthReportPathSafetyTest extends TestCase
{
    public function testCorruptPathsCannotReachFileProbesOrHistoryReads(): void
    {
        $paths = ["\0", "\0\0"];
        foreach (\pmssTestingNulInsertions('/fixture/report.jsonl') as $path) $paths[] = $path;
        $arguments = $expected = [];
        foreach ($paths as $path) {
            // Both CLI value forms must refuse before raw output or notice publication.
            foreach ([['--json='.$path], ['--json', $path]] as $options) {
                $arguments[] = array_merge($options, ['--raw', '--user-notice=/fixture/notice.json']);
                $expected[] = [1, '', [['error', "No snapshot file found at {$path}\n", 1]]];
            }
        }
        // A falsely positive probe must not allow corrupt paths through either.
        $this->assertSame($expected, $this->observe($arguments, true));
        $this->assertSame($expected, $this->observe($arguments, false));
    }

    public function testValidPathsKeepExactProbesDiagnosticsAndEmptyReportOutput(): void
    {
        $arguments = $missing = $existing = [];
        foreach (['/fixture/report.jsonl', 'relative.jsonl', '-h', '0', ' report.jsonl ',
            "tab\tfile", "line\nfile", "quote'file"] as $path) {
            foreach ([false, true] as $raw) {
                $arguments[] = array_merge(['--json='.$path], $raw ? ['--raw'] : []);
                $missing[] = [1, '', [['file', $path], ['error', "No snapshot file found at {$path}\n", 1]]];
                $existing[] = [$raw ? 0 : 1, $raw ? '' : "No storage health entries found in {$path}\n",
                    [['file', $path], ['read', $path]]];
            }
        }
        $this->assertSame($missing, $this->observe($arguments, false));
        $this->assertSame($existing, $this->observe($arguments, true));
    }

    public function testAbsentEmptyAndBareJsonOptionsStillUseTheDefaultLog(): void
    {
        $path = '/var/log/pmss/storage-health.jsonl';
        $arguments = [[], ['--json='], ['--json'], ['--json', '']];
        $this->assertSame(array_fill(0, count($arguments), [1, '',
            [['file', $path], ['error', "No snapshot file found at {$path}\n", 1]]]),
            $this->observe($arguments, false));
        $this->assertSame(array_fill(0, count($arguments), [1,
            "No storage health entries found in {$path}\n", [['file', $path], ['read', $path]]]),
            $this->observe($arguments, true));
    }

    /** Intercept scripts/lib/storageHealth/report.php reads and diagnostics through existing fixtures. */
    private function observe(array $arguments, bool $exists): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('StorageHealthReportPathFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function is_file($path) { return observe(['file', $path], $GLOBALS['exists'], 'file'); }
function pmssStorageHealthReadLastEntries($path) { return observe(['read', $path], [], 'read'); }
function pmssCliReturnWithStderr($message, $exitCode = 1) { return observe(['error', $message, $exitCode], $exitCode, 'error'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageHealth/report.php',
            'StorageHealthReportPathFixture');
        $script .= '$arguments = '.var_export($arguments, true).'; $GLOBALS["exists"] = '.var_export($exists, true).';';
        $script .= <<<'PHP'
$rows = [];
set_error_handler(static function ($severity, $message) { throw new \ErrorException($message, 0, $severity); });
try {
    foreach ($arguments as $options) {
        [$captured, $events] = operationObserve('pmssTestingStdoutCapture',
            [__NAMESPACE__.'\\pmssStorageHealthReportMain', [array_merge(['storageHealth.php'], $options)]]);
        $rows[] = array_merge($captured, [$events]);
    }
} finally {
    restore_error_handler();
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
