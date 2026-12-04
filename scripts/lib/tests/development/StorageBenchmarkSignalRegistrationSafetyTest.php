<?php
/** Guard signal-registration failures in scripts/lib/storageBenchmark/file.php without signals or disk probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/storageBenchmark/file.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkSignalRegistrationSafetyTest extends TestCase
{
    private const SIGNALS = ['SIGTERM' => 101, 'SIGINT' => 102, 'SIGHUP' => 103];

    /** Export the real controller while substituting every process and filesystem operation. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkSignalRegistrationFixture', ['observe']).<<<'PHP'
function function_exists($name) { return !in_array($name, $GLOBALS['missing'], true); }
function defined($name) { return isset($GLOBALS['signals'][$name]); }
function constant($name) { return $GLOBALS['signals'][$name]; }
// The previous disabled state is not a failure.
function pcntl_async_signals($enabled) { return observe(['async', $enabled], false, 'async'); }
function pcntl_signal($signal, $handler) {
    observe(['signal', $signal, is_callable($handler)], null, 'signal');
    if ($signal === $GLOBALS['failedSignal']) {
        if ($GLOBALS['failure'] !== null) throw $GLOBALS['failure'];
        return false;
    }
    return true;
}
function storageBenchmarkRequireCommandField(...$args) { return observe(['free'], '1000', 'free'); }
function random_bytes($length) { return str_repeat('a', $length); }
function storageBenchmarkFileReserve($path) { return observe(['reserve'], ['dev' => 7, 'ino' => 19], 'reserve'); }
function register_shutdown_function($callback) { observe(['register'], null, 'register'); $GLOBALS['shutdown'] = $callback; }
function storageBenchmarkFileCleanup($path, $identity) { return observe(['cleanup', $path, $identity], true, 'cleanup'); }
function pmssCommandPath($name) { throw new \RuntimeException('Unexpected preallocation lookup'); }
$GLOBALS['missing'] = [];
$GLOBALS['failedSignal'] = null;
$GLOBALS['failure'] = null;
PHP;
        return $script.'$GLOBALS["signals"] = '.var_export(self::SIGNALS, true).';'.\pmssTestingFunctionExports([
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
        $expected = [];
        $cleanup = ['cleanup', '/fixture/pmss-fio-61616161.dat', ['dev' => 7, 'ino' => 19]];
        foreach (array_keys(self::SIGNALS) as $name) {
            $events = [['free'], ['reserve'], ['register'], ['async', true]];
            foreach (self::SIGNALS as $signalName => $signal) {
                $events[] = ['signal', $signal, true];
                if ($signalName === $name) break;
            }
            $events[] = $cleanup;
            $expected = array_merge($expected, array_fill(0, 3,
                [$name, null, true, $events, array_merge($events, [$cleanup])]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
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
