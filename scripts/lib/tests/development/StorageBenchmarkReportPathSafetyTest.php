<?php
/** Verify saved benchmark report path refusals and unchanged valid-path observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/inputFixture.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkReportPathSafetyTest extends TestCase
{
    /** Both probe outcomes exercise identical path bytes except for the absolute filename. */
    private const PATHS = ['/fixture/report.jsonl', 'relative.jsonl', '-h', '0', ' report.jsonl ', "tab\tfile"];

    public function testMalformedPathsCannotReachFileProbesOrJsonReads(): void
    {
        $paths = ['', "\0", "\0\0"];
        foreach (\pmssTestingNulInsertions('/fixture/report.jsonl') as $path) $paths[] = $path;
        $expected = [];
        foreach ($paths as $path) $expected[] = [1, '', [['error', "No log at {$path}\n", 1]]];
        // Even a positive file probe must not allow malformed paths to reach the reader.
        $this->assertSame($expected, $this->observe($paths, true));
        $this->assertSame($expected, $this->observe($paths, false));
    }

    public function testValidMissingPathsKeepProbeBytesAndErrorResult(): void
    {
        $paths = array_replace(self::PATHS, ['/fixture/missing.jsonl']);
        $expected = [];
        foreach ($paths as $path) {
            $expected[] = [1, '', [['file', $path], ['error', "No log at {$path}\n", 1]]];
        }
        $this->assertSame($expected, $this->observe($paths, false));
    }

    public function testValidExistingPathsKeepReaderOrderAndEmptyReportOutput(): void
    {
        $paths = self::PATHS;
        $expected = [];
        foreach ($paths as $path) {
            $expected[] = [0, "No runs found.\n", [['file', $path], ['read', $path]]];
        }
        $this->assertSame($expected, $this->observe($paths, true));
    }

    /** Intercept scripts/lib/storageBenchmark/report.php probes and diagnostics without host I/O. */
    private function observe(array $paths, bool $exists): array
    {
        return $this->pmssRunInlinePhpJson(\PMSS\Testing\ProcessFixture\source('BenchmarkReportPathFixture', ['observe', 'operationObserve']).'require_once '
            .var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function is_file($path) { return observe(['file', $path], $GLOBALS['exists'], 'file'); }
function pmssJsonLineFileRead($path) { return observe(['read', $path], [], 'read'); }
function pmssCliReturnWithStderr($message, $exitCode = 1) { return observe(['error', $message, $exitCode], $exitCode, 'error'); }
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark/report.php', 'BenchmarkReportPathFixture')
            .'$paths = '.var_export($paths, true).'; $GLOBALS["exists"] = '.var_export($exists, true).';'.<<<'PHP'
$rows = [];
\PMSS\Testing\ProcessFixture\warningsThrow();
try {
    foreach ($paths as $path) {
        [$captured, $events] = operationObserve('pmssTestingStdoutCapture', [__NAMESPACE__.'\\storageBenchmarkShowLast', [$path]]);
        $rows[] = array_merge($captured, [$events]);
    }
} finally {
    restore_error_handler();
}
echo json_encode($rows);
PHP);
    }
}
