<?php
/** Guard signal-registration failures in scripts/lib/storageBenchmark/file.php without signals or disk probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/storageBenchmark/file.php';
require_once dirname(__DIR__, 2).'/testing/filesystem.php';

class StorageBenchmarkSignalRegistrationSafetyTest extends TestCase
{
    /** Export the real controller while substituting every process and filesystem operation. */
    private function fixture(): string
    {
        $script = 'namespace BenchmarkSignalRegistrationFixture; require_once '
            .var_export(dirname(__DIR__, 2).'/testing/filesystem.php', true).';'.<<<'PHP'
function function_exists($name) { return !in_array($name, $GLOBALS['missing'], true); }
function defined($name) { return isset($GLOBALS['signals'][$name]); }
function constant($name) { return $GLOBALS['signals'][$name]; }
function pcntl_async_signals($enabled) {
    $GLOBALS['events'][] = ['async', $enabled];
    return false; // The previous disabled state is not a failure.
}
function pcntl_signal($signal, $handler) {
    $GLOBALS['events'][] = ['signal', $signal, is_callable($handler)];
    if ($signal === $GLOBALS['failedSignal']) {
        if ($GLOBALS['failure'] !== null) throw $GLOBALS['failure'];
        return false;
    }
    return true;
}
function storageBenchmarkRequireCommandField(...$args) { $GLOBALS['events'][] = ['free']; return '1000'; }
function random_bytes($length) { return str_repeat('a', $length); }
function storageBenchmarkFileReserve($path) { $GLOBALS['events'][] = ['reserve']; return ['dev' => 7, 'ino' => 19]; }
function register_shutdown_function($callback) { $GLOBALS['events'][] = ['register']; $GLOBALS['shutdown'] = $callback; }
function storageBenchmarkFileCleanup($path, $identity) { $GLOBALS['events'][] = ['cleanup', $path, $identity]; return true; }
function pmssCommandPath($name) { throw new \RuntimeException('Unexpected preallocation lookup'); }
$GLOBALS['signals'] = ['SIGTERM' => 101, 'SIGINT' => 102, 'SIGHUP' => 103];
$GLOBALS['missing'] = [];
$GLOBALS['failedSignal'] = null;
$GLOBALS['failure'] = null;
PHP;
        return $script.\pmssTestingFunctionExports([
            'storageBenchmarkSignalExitInstall', 'storageBenchmarkRunFileTests',
        ], 'BenchmarkSignalRegistrationFixture');
    }

    public function testRegistrationFailureCleansBeforePropagationAndKeepsShutdownRetry(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ($GLOBALS['signals'] as $name => $signal) {
    foreach ([null, new \RuntimeException('fixture'), new \Error('fixture')] as $failure) {
        $GLOBALS['failedSignal'] = $signal;
        $GLOBALS['failure'] = $failure;
        $GLOBALS['events'] = [];
        $GLOBALS['shutdown'] = null;
        [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\storageBenchmarkRunFileTests',
            ['/fixture', '/fixture/log', 'stamp', 'label', 'id', '/dev/fixture', 'ext4', 500, 30]);
        $before = $GLOBALS['events'];
        if ($GLOBALS['shutdown'] !== null) ($GLOBALS['shutdown'])();
        $rows[] = [$name, $result, $caught !== null && ($failure === null
            ? get_class($caught) === 'RuntimeException'
                && $caught->getMessage() === 'Unable to install benchmark signal handler for '.$name
            : $caught === $failure), $before, $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        $rows = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(9, count($rows));
        $cleanup = ['cleanup', '/fixture/pmss-fio-61616161.dat', ['dev' => 7, 'ino' => 19]];
        foreach ($rows as [$name, $result, $sameFailure, $before, $after]) {
            $events = [['free'], ['reserve'], ['register'], ['async', true]];
            foreach (['SIGTERM' => 101, 'SIGINT' => 102, 'SIGHUP' => 103] as $signalName => $signal) {
                $events[] = ['signal', $signal, true];
                if ($signalName === $name) break;
            }
            $events[] = $cleanup;
            $this->assertSame(null, $result);
            $this->assertTrue($sameFailure);
            $this->assertSame($events, $before);
            $events[] = $cleanup;
            $this->assertSame($events, $after);
        }
    }

    public function testSuccessMissingExtensionsAndUndefinedSignalsKeepTheirHandling(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([[], ['pcntl_signal'], ['pcntl_async_signals'], ['pcntl_signal', 'pcntl_async_signals']] as $missing) {
    $GLOBALS['missing'] = $missing;
    $GLOBALS['events'] = [];
    $rows[] = [storageBenchmarkSignalExitInstall(), $GLOBALS['events']];
}
$GLOBALS['missing'] = [];
unset($GLOBALS['signals']['SIGINT']);
$GLOBALS['events'] = [];
$rows[] = [storageBenchmarkSignalExitInstall(), $GLOBALS['events']];
echo json_encode($rows);
PHP;
        $this->assertSame([
            [null, [['async', true], ['signal', 101, true], ['signal', 102, true], ['signal', 103, true]]],
            [null, []], [null, []], [null, []],
            [null, [['async', true], ['signal', 101, true], ['signal', 103, true]]],
        ], $this->pmssRunInlinePhpJson($script));
    }
}
