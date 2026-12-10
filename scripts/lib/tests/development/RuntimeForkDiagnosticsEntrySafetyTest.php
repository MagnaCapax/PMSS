<?php
/** Verify process-scan entries in scripts/lib/runtime/commandDiagnostics.php without host reads. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeForkDiagnosticsEntrySafetyTest extends TestCase
{
    public function testMalformedDirectoryHandlesKeepTheUnavailableCountWithoutReadOrClose(): void
    {
        $result = $this->observe(<<<'PHP'
\PMSS\Testing\ProcessFixture\warningsThrow();
$capture = \pmssTestingTextContainerCapture('directory-handle', static function ($containers, $stream) {
    // Live memory streams model valid directory handles in the ordinary scan cases.
    unset($containers['stream']);
    $context = stream_context_create();
    $values = array_merge([null, false, true, 0, 1, -1, 1.0, INF, NAN, '', 'directory-handle', $context],
        array_values($containers));
    $failures = [];
    foreach ($values as $index => $value) {
        $GLOBALS['openResult'] = $value;
        $expected = [['[FORK] diag: kernel procs=n/a pid_max=n/a threads_max=n/a loadavg=n/a'],
            ['open', 'cgroup'], ['17', '99']];
        if (scan(['17', '99']) !== $expected) $failures[] = $index;
    }
    return [$failures, ftell($stream), is_resource($context)];
});
echo json_encode($capture);
PHP
        );
        $this->assertSame([[[], 0, true], true, false, 0, 0, 0], $result);
    }

    public function testMalformedEntriesDiscardPartialCountsWithoutConversionOrRetry(): void
    {
        $result = $this->observe(<<<'PHP'
$capture = \pmssTestingTextContainerCapture('17', static function ($containers, $stream) {
    $values = array_merge([null, true, 0, 1, -1, 48, 57, 1.0, 1.5, INF, -INF, NAN, "\0"],
        iterator_to_array(\pmssTestingNulInsertions('17')), array_values($containers));
    $rows = [];
    foreach ($values as $value) {
        // Refuse the first entry and corruption after an already counted process.
        $rows[] = scan([$value, '99']);
        $rows[] = scan(['17', $value, '99']);
    }
    return [$rows, ftell($stream)];
});
echo json_encode($capture);
PHP
        );
        $pair = [$this->expected('n/a', ['open', 'read', 'close', 'cgroup'], ['99']),
            $this->expected('n/a', ['open', 'read', 'read', 'close', 'cgroup'], ['99'])];
        $this->assertSame([[array_merge(...array_fill(0, 25, $pair)), 0], true, false, 0, 0, 0], $result);
    }

    public function testNativeEntriesAndEofKeepCountsAndCleanupOrder(): void
    {
        $cases = [
            [[], '0'],
            [['.', '..', 'self', 'thread-self', '', '17x', '-1', '+2', ' 3', '4 '], '0'],
            [['1', '17', '999999999999999999999999999999999999'], '3'],
            [['0', '00', '017', '17', '17'], '5'],
            [['.', '1', 'self', '17', '..', '12x'], '2'],
            // A native false is EOF, including when a shim has later queued data.
            [['17', false, '99'], '1', ['99']],
        ];
        $rows = $this->observe('$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$entries]) $rows[] = scan($entries);
echo json_encode($rows);
PHP
        );
        foreach ($cases as $index => [$entries, $count]) {
            $remaining = $cases[$index][2] ?? [];
            $reads = $remaining === [] ? count($entries) + 1 : 2;
            $this->assertSame($this->expected($count,
                array_merge(['open'], array_fill(0, $reads, 'read'), ['close', 'cgroup']), $remaining), $rows[$index]);
        }
    }

    /** Intercept only acquisition; no directory, kernel file or cgroup is read. */
    private function observe(string $script): array
    {
        $load = 'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandDiagnostics.php', 'ForkEntryFixture');
        return $this->pmssRunInlinePhpJson(\PMSS\Testing\ProcessFixture\source('ForkEntryFixture', ['observe']).<<<'PHP'
function opendir($path) {
    return observe('open', array_key_exists('openResult', $GLOBALS)
        ? $GLOBALS['openResult'] : \pmssTestingMemoryStreamCreate());
}
function readdir($handle) { return observe('read', $GLOBALS['entries'] === [] ? false : array_shift($GLOBALS['entries'])); }
function closedir($handle) { observe('close'); \fclose($handle); }
function is_readable($path) { return false; }
function pmssCgroupSelfPath() { return observe('cgroup', ''); }
function scan(array $entries): array {
    unset($GLOBALS['PMSS_LAST_FORK_DIAG_AT'], $GLOBALS['PMSS_LAST_FORK_DIAG_CONTEXT']);
    $GLOBALS['events'] = [];
    $GLOBALS['entries'] = $entries;
    $logs = [];
    pmssDumpForkDiagnostics('entry-fixture', static function ($line) use (&$logs) { $logs[] = $line; });
    // Omit the live PID/UID line; retain all later diagnostics and scan events.
    return [array_slice($logs, 1), $GLOBALS['events'], $GLOBALS['entries']];
}
PHP
            .$load.$script);
    }

    private function expected(string $count, array $events, array $remaining): array
    {
        return [['[FORK] diag: kernel procs='.$count.' pid_max=n/a threads_max=n/a loadavg=n/a'], $events, $remaining];
    }
}
