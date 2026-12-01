<?php
/** Verify complete writes and child cleanup in scripts/lib/cgroup/userSliceMemsw.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class UserSliceMemswWriteSafetyTest extends TestCase
{
    public function testMalformedWriteInputsNeverLaunchAChild(): void
    {
        $cases = [];
        foreach (['', '-', '-a', '--append', '--help', "\0/fixture/limit", "/fixture/limit\0", "/fixture/li\0mit"] as $file) {
            $cases[] = [$file, '4096', false];
        }
        foreach (['', ' ', '+1', '-2', '1.0', '1e3', 'infinity', '4096junk', " 4096", "4096\t",
            "4096\n", "4096\r", "4096\n8192", "\0-1", "-1\0", "40\00096"] as $value) {
            $cases[] = ['/fixture/limit', $value, false];
        }
        foreach (['/fixture/memory limit', 'memory.limit_in_bytes', './-limit', "/fixture/limit'quoted"] as $file) {
            foreach (['-1', '0', '1', '0004096', (string) PHP_INT_MAX] as $value) {
                $cases[] = [$file, $value, true];
            }
        }
        $script = 'namespace MemswWriteInputFixture; require '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
use function pmssTestingMemoryStreamCreate;
// Intercept every process operation; accepted inputs use memory streams only.
function proc_open($command, $descriptor, &$pipes) {
    $GLOBALS['events'][] = ['open', $command];
    $pipes = [pmssTestingMemoryStreamCreate()];
    return pmssTestingMemoryStreamCreate();
}
function fwrite($handle, $input) { $GLOBALS['events'][] = ['write', $input]; return strlen($input); }
function fclose($handle) { $GLOBALS['events'][] = 'close'; return \fclose($handle); }
function proc_close($handle) { $GLOBALS['events'][] = 'reap'; \fclose($handle); return 0; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/cgroup/userSliceMemsw.php', 'MemswWriteInputFixture');
        $script .= '$cases = '.var_export($cases, true).';';
        $script .= <<<'PHP'
$rows = [];
foreach ($cases as [$file, $value, $accepted]) {
    $GLOBALS['events'] = [];
    $rows[] = [pmssUserSliceMemswWrite($file, $value), $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $rows = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(count($cases), count($rows));
        foreach ($cases as $index => [$file, $value, $accepted]) {
            $label = json_encode([$file, $value]);
            $events = $accepted ? [['open', 'timeout --kill-after=5s 30s tee '.escapeshellarg($file)],
                ['write', $value."\n"], 'close', 'reap'] : [];
            $this->assertSame([$accepted, $events], $rows[$index], $label);
        }
    }

    public function testWriteFailuresStillCloseStdinAndReapTheChild(): void
    {
        $script = 'namespace MemswWriteFixture; require '.var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
use function pmssTestingMemoryStreamCreate, pmssTestingOperationCapture, pmssTestingStreamLeaksClose;
// Memory streams stand in for both handles; no command or sysfs write runs.
function proc_open($command, $descriptor, &$pipes) {
    $GLOBALS['events'][] = 'open';
    $GLOBALS['launch'] = [$command, $descriptor];
    if ($GLOBALS['case'] === 'launch-false') return false;
    if ($GLOBALS['case'] === 'launch-throw') throw $GLOBALS['faults']['launch'];
    $pipes = [$GLOBALS['pipe'] = pmssTestingMemoryStreamCreate()];
    return $GLOBALS['process'] = pmssTestingMemoryStreamCreate();
}
function fwrite($handle, $input) {
    $GLOBALS['events'][] = 'write';
    $GLOBALS['input'] = $input;
    if (isset($GLOBALS['faults']['write'])) throw $GLOBALS['faults']['write'];
    $limits = ['short' => strlen($input) - 1, 'zero' => 0, 'write-false' => false];
    return array_key_exists($GLOBALS['case'], $limits) ? $limits[$GLOBALS['case']] : strlen($input);
}
function fclose($handle) {
    $GLOBALS['events'][] = 'close';
    \fclose($handle);
    if (isset($GLOBALS['faults']['close'])) throw $GLOBALS['faults']['close'];
    return $GLOBALS['case'] !== 'close-false';
}
function proc_close($handle) {
    $GLOBALS['events'][] = 'reap';
    \fclose($handle);
    if (isset($GLOBALS['faults']['reap'])) throw $GLOBALS['faults']['reap'];
    return $GLOBALS['case'] === 'exit-failure' ? 1 : ($GLOBALS['case'] === 'exit-unknown' ? -1 : 0);
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/cgroup/userSliceMemsw.php', 'MemswWriteFixture');
        $script .= <<<'PHP'
$cases = ['success' => [], 'short' => [], 'zero' => [], 'write-false' => [],
    'close-false' => [], 'exit-failure' => [], 'exit-unknown' => [],
    'launch-false' => [], 'launch-throw' => ['launch'],
    'write-throw' => ['write'], 'close-throw' => ['close'], 'reap-throw' => ['reap'],
    'write-close-throw' => ['write', 'close'], 'write-reap-throw' => ['write', 'reap'],
    'close-reap-throw' => ['close', 'reap'], 'all-throw' => ['write', 'close', 'reap']];
$rows = [];
foreach (['RuntimeException', 'Error'] as $faultType) {
    foreach ($cases as $case => $stages) {
        $GLOBALS['case'] = $case; $GLOBALS['faults'] = []; $GLOBALS['events'] = [];
        $GLOBALS['pipe'] = null; $GLOBALS['process'] = null; $GLOBALS['input'] = null;
        foreach ($stages as $stage) $GLOBALS['faults'][$stage] = new $faultType($stage);
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\pmssUserSliceMemswWrite', ['/fixture/memory limit', '-1']);
        // The last failing cleanup stage owns throwable precedence.
        $expectedFault = $stages === [] ? null : $GLOBALS['faults'][end($stages)];
        $rows[] = [$case, $faultType, $result, $caught === $expectedFault,
            $GLOBALS['events'], $GLOBALS['launch'], $GLOBALS['input'],
            is_resource($GLOBALS['pipe']), is_resource($GLOBALS['process'])];
        pmssTestingStreamLeaksClose([$GLOBALS['pipe'], $GLOBALS['process']]);
    }
}
echo json_encode($rows);
PHP;
        $rows = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(32, count($rows));
        foreach ($rows as [$case, $faultType, $result, $sameFault, $events, $launch, $input, $pipeLive, $childLive]) {
            $label = $case.':'.$faultType;
            $launched = strpos($case, 'launch-') !== 0;
            $thrown = strpos($case, 'throw') !== false;
            $this->assertSame($thrown ? null : $case === 'success', $result, $label);
            $this->assertTrue($sameFault, $label);
            $this->assertSame($launched ? ['open', 'write', 'close', 'reap'] : ['open'], $events, $label);
            $this->assertSame(['timeout --kill-after=5s 30s tee '.escapeshellarg('/fixture/memory limit'),
                [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']]], $launch, $label);
            $this->assertSame($launched ? "-1\n" : null, $input, $label);
            $this->assertSame([false, false], [$pipeLive, $childLive], $label);
        }
    }
}
