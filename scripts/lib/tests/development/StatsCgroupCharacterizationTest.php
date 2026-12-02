<?php
/** Lock customer cgroup source precedence and fallback probe order without host reads. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

final class StatsCgroupCharacterizationTest extends TestCase
{
    public function testBaseReportKeepsCounterOrderAndProcessFallbacks(): void
    {
        $load = '';
        foreach (['statsCgroup', 'statsState'] as $module) {
            $load .= $this->pmssInlinePhpLibraryInNamespace('etc/skel/www/'.$module.'.php', 'StatsBaseFixture');
        }
        $results = $this->pmssRunInlinePhpJson(<<<'PHP'
namespace StatsBaseFixture;
function function_exists($name) { return \function_exists(__NAMESPACE__.'\\'.$name); }
function pmssCustomerCgroupMemoryRead($uid, $dir) {
    return ['memory_current' => 42, 'memory_high' => null, 'memory_max' => 0];
}
function pmssCustomerCgroupCounterPaths(...$arguments) { return []; }
function pmssCustomerCgroupCounterRead($paths) { return 7; }
PHP
            .$load.<<<'PHP'
$results = [];
foreach (['filled', 'empty', 'zero', 'process-error', 'uid-error', 'uid-invalid'] as $case) {
    $trace = [];
    $runner = static function ($command, $label) use ($case, &$trace) {
        $trace[] = [$command, $label];
        if ($label === 'User ID') return ['output' => $case === 'uid-invalid' ? 'invalid' : "1001\n",
            'error' => $case === 'uid-error' ? 'uid unavailable' : null];
        return ['output' => ['filled' => " tree\n", 'empty' => " \n", 'zero' => '0'][$case] ?? '',
            'error' => $case === 'process-error' ? 'process unavailable' : null];
    };
    $results[$case] = [pmssStatsBaseResourcesBuild($runner, ['cgroup_dir' => '/fixture/cgroup/']), $trace];
}
echo json_encode($results);
PHP
        );
        foreach ($results as $case => [$report, $trace]) {
            $expectedTrace = [['/usr/bin/id -u', 'User ID']];
            if (strpos($case, 'uid-') === 0) {
                $expected = ['uid' => null, 'text' => $case === 'uid-error' ? "uid unavailable\n" : "Error: Could not determine user ID.\n"];
            } else {
                $process = ['filled' => 'tree', 'empty' => 'No user processes found.', 'zero' => '0', 'process-error' => 'process unavailable'][$case];
                $expected = ['uid' => '1001', 'text' => "User slice: user-1001.slice\nCgroup path: /fixture/cgroup\n"
                    ."Memory current: 42\nMemory high: n/a\nMemory max: 0\nTasks current: 7\n\nProcesses:\n".$process];
                $expectedTrace[] = ["ps -u '1001' --forest -o pid=,ppid=,stat=,comm=,args= 2>&1", 'User process list'];
            }
            $this->assertSame([$expected, $expectedTrace], [$report, $trace], $case);
        }
    }

    public function testDiscoveryKeepsExplicitCandidateAndSelfEntryPrecedence(): void
    {
        $load = $this->pmssInlinePhpLibraryInNamespace('etc/skel/www/statsCgroup.php', 'StatsCgroupFixture');
        $results = $this->pmssRunInlinePhpJson(<<<'PHP'
namespace StatsCgroupFixture;
function function_exists($name) { return \function_exists(__NAMESPACE__.'\\'.$name); }
function pmssCustomerCgroupDirOwnsMemoryController($path) {
    $GLOBALS['trace'][] = ['probe', $path];
    return $path === $GLOBALS['accepted'];
}
function pmssCustomerCgroupSelfEntries($path) {
    $GLOBALS['trace'][] = ['self', $path];
    return [['controllers' => ['memory'], 'path' => '/fixture-slice']];
}
PHP
            .$load.<<<'PHP'
$results = [];
foreach (['explicit', 'candidate', 'memory', 'unified', 'unavailable'] as $case) {
    $GLOBALS['trace'] = [];
    $GLOBALS['accepted'] = ['candidate' => '/fixture/second', 'memory' => '/sys/fs/cgroup/memory/fixture-slice',
        'unified' => '/sys/fs/cgroup/unified/fixture-slice'][$case] ?? '';
    $overrides = ['cgroup_dir_candidates' => ['/fixture/first', '/fixture/second'], 'self_cgroup_file' => '/fixture/self'];
    if ($case === 'explicit') $overrides['cgroup_dir'] = '/fixture/explicit///';
    $results[$case] = [pmssStatsCgroupDirDetect('1001', $overrides), $GLOBALS['trace']];
}
echo json_encode($results);
PHP
        );
        $candidates = [['probe', '/fixture/first'], ['probe', '/fixture/second']];
        $memory = array_merge($candidates, [['self', '/fixture/self'], ['probe', '/sys/fs/cgroup/memory/fixture-slice']]);
        $unified = array_merge($memory, [['probe', '/sys/fs/cgroup/fixture-slice'], ['probe', '/sys/fs/cgroup/unified/fixture-slice']]);
        $this->assertSame([
            'explicit' => ['/fixture/explicit', []],
            'candidate' => ['/fixture/second', $candidates],
            'memory' => ['/sys/fs/cgroup/memory/fixture-slice', $memory],
            'unified' => ['/sys/fs/cgroup/unified/fixture-slice', $unified],
            'unavailable' => ['', $unified],
        ], $results);
    }
}
