<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

/** Isolated kernel-read boundaries in scripts/lib/runtime/commandDiagnostics.php. */
class RuntimeForkDiagnosticsInputSafetyTest extends TestCase
{
    public function testCorruptKernelReadsRetainUnavailableResults(): void
    {
        $load = 'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandDiagnostics.php', 'ForkInputFixture', ['values.php']);
        $results = $this->pmssRunInlinePhpJson(<<<'PHP'
namespace ForkInputFixture;
// Every observation is synthetic; neither /proc nor cgroups are read.
function opendir($path) { return false; }
function is_dir($path) { return $path === '/sys/fs/cgroup/'; }
function is_readable($path) { return array_key_exists($path, $GLOBALS['reads']); }
function file_get_contents($path, $includePath, $context, $offset, $length) {
    $GLOBALS['limits'][$path] = [$offset, $length];
    $raw = $GLOBALS['reads'][$path];
    return is_string($raw) ? substr($raw, $offset, $length) : $raw;
}
function pmssCgroupSelfPath() { return '/'; }
function pmssTextLines($raw) { return preg_split('/\r?\n/', $raw); }
function pmssLogWhitespaceCollapse($raw) { return preg_replace('/\s+/', ' ', $raw); }
PHP
            .$load.<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1048576', static function ($containers, $stream) {
$valid = [
    '/proc/sys/kernel/pid_max' => " 32768\n",
    '/proc/sys/kernel/threads-max' => " 65536\n",
    '/proc/loadavg' => " 0.01 0.02 0.03 1/2 3\n",
    '/proc/self/limits' => "Max processes    10    20    processes\nMax open files    30    40    files\n",
    '/proc/meminfo' => "MemAvailable: 1024 kB\nMemTotal: 2048 kB\n",
    '/sys/fs/cgroup//cgroup.procs' => "1\n2\n",
    '/sys/fs/cgroup//pids.current' => "2\n",
    '/sys/fs/cgroup//pids.max' => "16\n",
    '/sys/fs/cgroup//pids.events' => "max 3\n",
    '/sys/fs/cgroup//memory.current' => "1048576\n",
    '/sys/fs/cgroup//memory.max' => "2097152\n",
    '/sys/fs/cgroup//memory.events' => "oom 1\noom_kill 2\n",
];
$results = [];
$malformed = ['nontext-null' => null, 'nontext-false' => false, 'nontext-true' => true,
    'nontext-zero' => 0, 'nontext-positive' => 1, 'nontext-negative' => -1,
    'nontext-float' => 1.5, 'nontext-inf' => INF, 'nontext-negative-inf' => -INF, 'nontext-nan' => NAN];
foreach ($containers as $name => $value) $malformed['container-'.$name] = $value;
$bounds = ['/proc/self/limits' => 16384, '/proc/meminfo' => 16384, '/sys/fs/cgroup//cgroup.procs' => 262144];
$boundaryCases = ['below-limit' => -1, 'at-limit' => 0, 'over-limit' => 1, 'over-limit-large' => 4096];
$single = ['memory-only' => '/proc/meminfo', 'processes-only' => '/sys/fs/cgroup//cgroup.procs',
    'events-only' => '/sys/fs/cgroup//memory.events', 'pid-only' => '/proc/sys/kernel/pid_max'];
$cases = array_merge(['valid', 'leading', 'middle', 'trailing', 'only-nul', 'failed', 'empty', 'whitespace',
    'memory-only', 'processes-only', 'events-only', 'pid-only'], array_keys($malformed),
    array_keys($boundaryCases), array_map(static function ($name) { return 'oversized-'.$name; }, array_keys($single)),
    array_map(static function ($name) { return 'procs-'.$name; }, array_keys($malformed)));
foreach ($cases as $case) {
    // Reset the diagnostic throttle so each case exercises the same reads.
    unset($GLOBALS['PMSS_LAST_FORK_DIAG_AT'], $GLOBALS['PMSS_LAST_FORK_DIAG_CONTEXT']);
    $GLOBALS['reads'] = $valid;
    foreach ($GLOBALS['reads'] as $path => &$raw) {
        if ($case === 'leading') $raw = "\0".$raw;
        elseif ($case === 'middle') $raw = substr($raw, 0, 2)."\0".substr($raw, 2);
        elseif ($case === 'trailing') $raw .= "\0";
        elseif ($case === 'only-nul') $raw = "\0";
        elseif ($case === 'failed') $raw = false;
        elseif ($case === 'empty') $raw = '';
        elseif ($case === 'whitespace') $raw = " \t\r\n";
        elseif (array_key_exists($case, $malformed)) $raw = $malformed[$case];
        // Keep a plausible prefix: native truncation must not turn oversized input into valid text.
        elseif (array_key_exists($case, $boundaryCases)) $raw = str_pad($raw, ($bounds[$path] ?? 4096) + $boundaryCases[$case], ' ');
    }
    unset($raw);
    // One corrupt source must not discard independent valid observations.
    $sourceCase = strpos($case, 'oversized-') === 0 ? substr($case, 10) : $case;
    if (isset($single[$sourceCase])) {
        $path = $single[$sourceCase];
        $GLOBALS['reads'][$path] = $case === $sourceCase ? $GLOBALS['reads'][$path]."\0"
            : str_pad($GLOBALS['reads'][$path], ($bounds[$path] ?? 4096) + 1, ' ');
    }
    // Keep valid siblings while refusing a non-text process list at the later cgroup read.
    if (strpos($case, 'procs-') === 0) $GLOBALS['reads']['/sys/fs/cgroup//cgroup.procs'] = $malformed[substr($case, 6)];
    $GLOBALS['limits'] = [];
    $logs = [];
    pmssDumpForkDiagnostics($case, static function ($line) use (&$logs) { $logs[] = $line; });
    // The first line has live PID/UID metadata, unrelated to input interpretation.
    $results[$case] = ['logs' => array_slice($logs, 1), 'limits' => $GLOBALS['limits']];
}
return [$results, ftell($stream)];
}));
PHP
        );
        // No object conversion or consumption/closure of caller-owned streams may certify diagnostic text.
        $this->assertSame([true, false, 0, 0, 0], array_slice($results, 1));
        [$results, $position] = $results[0];
        $this->assertSame(0, $position);

        $validLogs = [
            '[FORK] diag: kernel procs=n/a pid_max=32768 threads_max=65536 loadavg=0.01 0.02 0.03 1/2 3',
            '[FORK] diag: rlimits | Max processes 10 20 processes | Max open files 30 40 files',
            '[FORK] diag: mem avail=1.0MiB total=2.0MiB',
            '[FORK] diag: cgroup path=/ dir=/sys/fs/cgroup/ procs=2 pids=2/16 pids.events.max=3 mem=1.0MiB/2.0MiB mem.events.oom=1 mem.events.oom_kill=2',
        ];
        $partialCases = ['memory-only', 'processes-only', 'events-only', 'pid-only'];
        $this->assertTrue(array_key_exists('valid', $results));
        foreach ($results as $case => $result) {
            $sourceCase = strpos($case, 'oversized-') === 0 ? substr($case, 10) : $case;
            $partial = in_array($sourceCase, $partialCases, true) || strpos($case, 'procs-') === 0;
            $validCase = in_array($case, ['valid', 'below-limit', 'at-limit'], true);
            $expected = $validCase || $partial ? $validLogs : [
                '[FORK] diag: kernel procs=n/a pid_max=n/a threads_max=n/a loadavg=n/a',
            ];
            if ($sourceCase === 'memory-only') unset($expected[2]);
            elseif ($sourceCase === 'processes-only' || strpos($case, 'procs-') === 0) $expected[3] = str_replace(' procs=2', '', $expected[3]);
            elseif ($sourceCase === 'events-only') $expected[3] = str_replace(' mem.events.oom=1 mem.events.oom_kill=2', '', $expected[3]);
            elseif ($sourceCase === 'pid-only') $expected[0] = str_replace('pid_max=32768', 'pid_max=n/a', $expected[0]);
            // Each accepted-byte cap needs one extra byte to detect truncation, in the same read order.
            $this->assertSame(['logs' => array_values($expected), 'limits' => [
                '/proc/sys/kernel/pid_max' => [0, 4097],
                '/proc/sys/kernel/threads-max' => [0, 4097],
                '/proc/loadavg' => [0, 4097],
                '/proc/self/limits' => [0, 16385],
                '/proc/meminfo' => [0, 16385],
                '/sys/fs/cgroup//pids.max' => [0, 4097],
                '/sys/fs/cgroup//pids.current' => [0, 4097],
                '/sys/fs/cgroup//pids.events' => [0, 4097],
                '/sys/fs/cgroup//memory.max' => [0, 4097],
                '/sys/fs/cgroup//memory.current' => [0, 4097],
                '/sys/fs/cgroup//memory.events' => [0, 4097],
            ] + ($validCase || $partial
                ? ['/sys/fs/cgroup//cgroup.procs' => [0, 262145]] : [])], $result, $case);
        }
    }
}
