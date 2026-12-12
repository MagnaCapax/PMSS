<?php
/** Verify native availability evidence in scripts/lib/runtime/commandDiagnostics.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeForkDiagnosticsAvailabilitySafetyTest extends TestCase
{
    public function testOnlyNativeTrueAuthorizesKernelReadsAndCgroupSelection(): void
    {
        $results = $this->pmssRunInlinePhpJson(\PMSS\Testing\ProcessFixture\source('ForkAvailabilityFixture', ['observe'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function opendir($path) { return false; }
function pmssCgroupSelfPath() { return $GLOBALS['stage'] === 'kernel' ? '' : '/'; }
function is_dir($path) {
    return observe(['directory', $path], $path === '/sys/fs/cgroup/'
        ? ($GLOBALS['stage'] === 'directory' ? $GLOBALS['evidence'] : true) : false, 'directory');
}
function is_readable($path) {
    $result = false;
    if ($GLOBALS['stage'] === 'kernel') {
        if ($path === '/proc/sys/kernel/pid_max') $result = $GLOBALS['evidence'];
    } elseif ($path === '/sys/fs/cgroup//cgroup.procs') {
        $result = $GLOBALS['stage'] === 'selection' ? $GLOBALS['evidence'] : true;
    } elseif ($path === '/sys/fs/cgroup//pids.max') {
        $result = $GLOBALS['stage'] === 'metric' ? $GLOBALS['evidence'] : true;
    }
    return observe(['readable', $path], $result, 'readable');
}
function file_get_contents($path, $includePath, $context, $offset, $length) {
    $GLOBALS['reads'][] = [$path, $offset, $length];
    return ['/proc/sys/kernel/pid_max' => " 32768\n", '/sys/fs/cgroup//pids.max' => " 16\n",
        '/sys/fs/cgroup//cgroup.procs' => "1\n2\n"][$path];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandDiagnostics.php', 'ForkAvailabilityFixture')
            .<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    $cases = ['true' => true, 'false' => false, 'null' => null, 'zero' => 0, 'one' => 1,
        'negative' => -1, 'float' => 1.0, 'nan' => NAN, 'inf' => INF,
        'empty-text' => '', 'zero-text' => '0', 'text' => 'yes', 'digits' => '1'] + $containers;
    $rows = [];
    foreach (['kernel', 'directory', 'selection', 'metric'] as $stage) foreach ($cases as $case => $evidence) {
        // Reset throttling and intercept every availability probe before collection.
        unset($GLOBALS['PMSS_LAST_FORK_DIAG_AT'], $GLOBALS['PMSS_LAST_FORK_DIAG_CONTEXT']);
        $GLOBALS['stage'] = $stage; $GLOBALS['evidence'] = $evidence;
        $GLOBALS['events'] = $GLOBALS['reads'] = [];
        $logs = [];
        pmssDumpForkDiagnostics('availability-fixture', static function ($line) use (&$logs) { $logs[] = $line; });
        $rows[$stage][$case] = [array_slice($logs, 1), $GLOBALS['reads'], $GLOBALS['events']];
    }
    return [$rows, ftell($stream)];
}));
PHP
        );
        // Refused evidence must not convert objects or consume/close borrowed streams.
        $this->assertSame([true, false, 0, 0, 0], array_slice($results, 1));
        [$rows, $position] = $results[0];
        $this->assertSame(0, $position);
        $kernelProbes = array_map(static function ($path) { return ['readable', $path]; }, [
            '/proc/sys/kernel/pid_max', '/proc/sys/kernel/threads-max', '/proc/loadavg',
            '/proc/self/limits', '/proc/meminfo',
        ]);
        $metricProbes = array_map(static function ($field) { return ['readable', '/sys/fs/cgroup//'.$field]; },
            ['pids.max', 'pids.current', 'pids.events', 'memory.max', 'memory.current', 'memory.events']);
        foreach ($rows as $stage => $cases) foreach ($cases as $case => [$logs, $reads, $probes]) {
            $available = $case === 'true';
            $expectedLogs = ['[FORK] diag: kernel procs=n/a pid_max='.
                ($stage === 'kernel' && $available ? '32768' : 'n/a').' threads_max=n/a loadavg=n/a'];
            $expectedReads = []; $expectedProbes = $kernelProbes;
            if ($stage === 'kernel') {
                if ($available) $expectedReads[] = ['/proc/sys/kernel/pid_max', 0, 4096];
            } else {
                $expectedProbes[] = ['directory', '/sys/fs/cgroup/'];
                if ($stage !== 'directory' || $available) $expectedProbes[] = ['readable', '/sys/fs/cgroup//cgroup.procs'];
                if ($stage === 'metric' || $available) {
                    $expectedProbes = array_merge($expectedProbes, $metricProbes);
                } else {
                    $expectedProbes[] = ['directory', '/sys/fs/cgroup/pids/'];
                    $expectedProbes[] = ['directory', '/sys/fs/cgroup/unified/'];
                }
                if ($available) {
                    $expectedReads = [['/sys/fs/cgroup//pids.max', 0, 4096], ['/sys/fs/cgroup//cgroup.procs', 0, 262144]];
                    $expectedProbes[] = ['readable', '/sys/fs/cgroup//cgroup.procs'];
                    $expectedLogs[] = '[FORK] diag: cgroup path=/ dir=/sys/fs/cgroup/ procs=2 pids=n/a/16';
                }
            }
            $this->assertSame([$expectedLogs, $expectedReads, $expectedProbes], [$logs, $reads, $probes], $stage.' '.$case);
        }
    }
}
