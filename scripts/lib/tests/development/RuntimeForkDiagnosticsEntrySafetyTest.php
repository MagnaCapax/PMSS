<?php
/** Verify process-scan entries in scripts/lib/runtime/commandDiagnostics.php without host reads. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RuntimeForkDiagnosticsEntrySafetyTest extends TestCase
{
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
        $this->assertSame([true, false, 0, 0, 0], array_slice($result, 1));
        [$rows, $position] = $result[0];
        $this->assertSame(0, $position);
        $this->assertSame(50, count($rows));
        foreach (array_chunk($rows, 2) as [$first, $partial]) {
            $this->assertSame($this->expected('n/a', ['open', 'read', 'close', 'cgroup'], ['99']), $first);
            $this->assertSame($this->expected('n/a', ['open', 'read', 'read', 'close', 'cgroup'], ['99']), $partial);
        }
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
        return $this->pmssRunInlinePhpJson(<<<'PHP'
namespace ForkEntryFixture;
function opendir($path) { $GLOBALS['events'][] = 'open'; return 'directory-handle'; }
function readdir($handle) {
    $GLOBALS['events'][] = 'read';
    return $GLOBALS['entries'] === [] ? false : array_shift($GLOBALS['entries']);
}
function closedir($handle) { $GLOBALS['events'][] = 'close'; }
function is_readable($path) { return false; }
function pmssCgroupSelfPath() { $GLOBALS['events'][] = 'cgroup'; return ''; }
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
