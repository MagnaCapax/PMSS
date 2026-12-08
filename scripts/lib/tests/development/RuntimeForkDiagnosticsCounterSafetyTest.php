<?php
/** Verify representable memory counters in scripts/lib/runtime/commandDiagnostics.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RuntimeForkDiagnosticsCounterSafetyTest extends TestCase
{
    public function testMemoryCountersRejectOverflowWithoutDiscardingValidSiblings(): void
    {
        $fields = ['MemAvailable' => 'avail', 'MemTotal' => 'total', 'SwapFree' => 'swap_free',
            'SwapTotal' => 'swap_total', 'Committed_AS' => 'committed', 'CommitLimit' => 'commit_limit'];
        $firstOverflow = PHP_INT_SIZE === 8 ? '9223372036854775808' : '2147483648';
        $maximum = sprintf('%0.1fMiB', PHP_INT_MAX / 1024.0);
        // One ordered catalog owns raw inputs and their independently specified memory text.
        $cases = ['valid' => ['2048', '2.0MiB'], 'zero' => ['0', '0.0MiB'], 'padded' => ['00002048', '2.0MiB'],
            'maximum' => [(string) PHP_INT_MAX, $maximum], 'padded-maximum' => ['000'.PHP_INT_MAX, $maximum],
            'first-overflow' => [$firstOverflow, null], 'overflow' => [PHP_INT_MAX.'0', null],
            'long' => [str_repeat('9', 1000), null], 'padded-overflow' => ['000'.$firstOverflow, null],
            'negative' => ['-1', null], 'signed' => ['+1', null], 'fraction' => ['1.5', null],
            'exponent' => ['1e3', null], 'empty' => ['', null], 'all-overflow' => [$firstOverflow, null]];
        $rows = $this->pmssRunInlinePhpJson(<<<'PHP'
namespace ForkCounterFixture;
// Intercept all host observations; the test reads no real proc or cgroup files.
function opendir($path) { return false; }
function is_readable($path) { return $path === '/proc/meminfo'; }
function file_get_contents($path, $includePath, $context, $offset, $length) {
    $GLOBALS['reads'][] = [$path, $offset, $length];
    return $GLOBALS['meminfo'];
}
function pmssCgroupSelfPath() { return ''; }
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandDiagnostics.php', 'ForkCounterFixture', ['values.php'])
            .'$fields = '.var_export(array_keys($fields), true).';$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case => [$raw]) {
    foreach ($fields as $field) {
        $GLOBALS['meminfo'] = '';
        // Reverse input order so the assertions also lock the output catalog order.
        foreach (array_reverse($fields) as $key) {
            $GLOBALS['meminfo'] .= $key.': '.($key === $field || $case === 'all-overflow' ? $raw : '1024')." kB\n";
        }
        unset($GLOBALS['PMSS_LAST_FORK_DIAG_AT'], $GLOBALS['PMSS_LAST_FORK_DIAG_CONTEXT']);
        $GLOBALS['reads'] = [];
        $logs = [];
        pmssDumpForkDiagnostics('counter-fixture', static function ($line) use (&$logs) { $logs[] = $line; });
        // Discard only the identity line, whose process metadata is unrelated to parsing.
        $rows[] = [array_slice($logs, 1), $GLOBALS['reads']];
    }
}
echo json_encode($rows);
PHP
        );

        $expectedRows = [];
        foreach ($cases as $case => [, $formatted]) foreach (array_keys($fields) as $field) {
            $expected = ['[FORK] diag: kernel procs=n/a pid_max=n/a threads_max=n/a loadavg=n/a'];
            $values = [];
            foreach ($fields as $key => $label) {
                if ($case === 'all-overflow' || ($key === $field && $formatted === null)) continue;
                $values[] = $label.'='.($key === $field ? $formatted : '1.0MiB');
            }
            if ($values !== []) $expected[] = '[FORK] diag: mem '.implode(' ', $values);
            $expectedRows[] = [$expected, [['/proc/meminfo', 0, 16384]]];
        }
        $this->assertSame($expectedRows, $rows);
    }
}
