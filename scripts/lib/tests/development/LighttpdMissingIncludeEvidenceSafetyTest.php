<?php
/** Guard repair evidence in scripts/lib/lighttpd/watchdogCustomConfig.php without host effects. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/lighttpd/watchdogCustomConfig.php';

class LighttpdMissingIncludeEvidenceSafetyTest extends TestCase
{
    private const FAILED = ['rc' => 1, 'timed_out' => false];
    private const SUCCESS = ['rc' => 0, 'timed_out' => false];
    private const REPAIR = ['custom', 'reset', ['repair', 'fixtur01', true], 'clear'];

    /** Intercept every service, filesystem and logging boundary of the real recovery function. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('MissingIncludeEvidenceFixture', ['operationObserve', 'observe']).<<<'PHP'
function pmssUserWatchdogBackoffPath(...$args) { return '/fixture/runtime/watchdog'; }
function pmssPathTargetIsSafe(...$args) { return true; }
function pmssUserWatchdogProcessRunning(...$args) { return false; }
function pmssUserWatchdogBackoffActive(...$args) { return false; }
function pmssAccountPathIdentity(...$args) { return ['uid' => 1000]; }
function pmssCommandPath($name) { return '/fixture/lighttpd'; }
function fileowner($path) { return 1000; }
function is_dir($path) {
    return $path === '/home/fixtur01' ? true : observe('directory',
        $GLOBALS['repairing'] ? $GLOBALS['ready'][1] : $GLOBALS['initial'][1]);
}
function file_exists($path) { return observe('custom', $GLOBALS['initial'][0]); }
function is_file($path) { return observe('file', $GLOBALS['ready'][0]); }
function pmssBuildCommand($binary, $arguments) { return $binary; }
function pmssBuildUserServiceShellCommand($user, $command) { return $command; }
function pmssUserWatchdogCommandRun(...$args) { return $GLOBALS['probe']; }
function pmssLighttpdWatchdogConfigRefresh($user, $strict) {
    $GLOBALS['repairing'] = true;
    return observe(['repair', $user, $strict], $GLOBALS['repair'], 'repair');
}
function unlink($path) { return observe('reset', true); }
function clearstatcache() { observe('clear'); }
function pmssUserLog($user, $message) { observe(['log', $message], null, 'log'); }
// Fragment attribution is a separate, already-covered boundary; it cannot select a file here.
function pmssLighttpdWatchdogCustomConfigFailure(...$args) { return observe('fragment', null); }
function attempt($probe, $repair, $initial = [false, true], $ready = [true, true]) {
    $GLOBALS['probe'] = $probe; $GLOBALS['repair'] = $repair;
    $GLOBALS['initial'] = $initial; $GLOBALS['ready'] = $ready; $GLOBALS['repairing'] = false;
    return operationObserve(__NAMESPACE__.'\\pmssLighttpdWatchdogCustomConfigRecover',
        ['fixtur01', '/home/fixtur01', '/home/fixtur01/.lighttpd.conf', false]);
}
PHP;
        return $script.\pmssTestingFunctionExports(['pmssLighttpdWatchdogCustomConfigRecover'], 'MissingIncludeEvidenceFixture');
    }

    public function testMalformedOrSuccessfulParseStatusesCannotRequestRepair(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([null, false, true, '0', '1', '1suffix', '', 0, 0.0, 1.0, INF, NAN, [], [1], new \stdClass()] as $rc) {
    $rows[] = attempt(['rc' => $rc, 'timed_out' => false], ['rc' => 0, 'timed_out' => false]);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 15, [false, ['fragment', 'reset']]), $this->pmssRunInlinePhpJson($script));
    }

    public function testUncertainTimeoutsAndPartialParseRecordsCannotRequestRepair(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([null, true, 0, 1, '', '0', 'false', 0.0, [], new \stdClass()] as $timeout) {
    $rows[] = attempt(['rc' => 1, 'timed_out' => $timeout], ['rc' => 0, 'timed_out' => false]);
}
foreach ([[], ['rc' => 1], ['timed_out' => false]] as $probe) $rows[] = attempt($probe, []);
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 13, [false, ['fragment', 'reset']]), $this->pmssRunInlinePhpJson($script));
    }

    public function testRepairCompletionRequiresNativeSuccessAndExplicitNoTimeout(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([null, false, true, '0', '1', 0.0, 1.0, [], new \stdClass(), 1, -1] as $rc) {
    $rows[] = attempt(['rc' => 1, 'timed_out' => false], ['rc' => $rc, 'timed_out' => false]);
}
foreach ([null, true, 0, 1, '', '0', 'false', 0.0, [], new \stdClass()] as $timeout) {
    $rows[] = attempt(['rc' => 1, 'timed_out' => false], ['rc' => 0, 'timed_out' => $timeout]);
}
foreach ([[], ['rc' => 0], ['timed_out' => false]] as $repair) {
    $rows[] = attempt(['rc' => 1, 'timed_out' => false], $repair);
}
echo json_encode($rows);
PHP;
        $events = array_merge(self::REPAIR, [['log', 'lighttpd missing include preparation failed']]);
        $this->assertSame(array_fill(0, 24, [false, $events]), $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeFailuresKeepStrictRepairAndBothIncludePostconditions(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([1, 2, 255, -1] as $rc) {
    foreach ([[false, true], [true, false], [false, false]] as $initial) {
        foreach ([[true, true], [false, true], [true, false], [false, false]] as $ready) {
            $rows[] = attempt(['rc' => $rc, 'timed_out' => false], ['rc' => 0, 'timed_out' => false], $initial, $ready);
        }
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([1, 2, 255, -1] as $rc) {
            foreach ([[false, true], [true, false], [false, false]] as $initial) {
                foreach ([[true, true], [false, true], [true, false], [false, false]] as $ready) {
                    $events = self::REPAIR;
                    if ($initial[0]) array_splice($events, 1, 0, ['directory']);
                    $events[] = 'file';
                    if ($ready[0]) $events[] = 'directory';
                    $ok = $ready[0] && $ready[1];
                    $events[] = ['log', 'lighttpd missing include preparation '.($ok ? 'completed' : 'failed')];
                    $expected[] = [$ok, $events];
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testExistingIncludesKeepFragmentFallbackWithoutRepair(): void
    {
        $script = $this->fixture().'echo json_encode(attempt('.var_export(self::FAILED, true).','
            .var_export(self::SUCCESS, true).',[true, true]));';
        $this->assertSame([false, ['custom', 'directory', 'fragment', 'reset']], $this->pmssRunInlinePhpJson($script));
    }
}
