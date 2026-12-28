<?php
/** Guard signal-registration failures in scripts/lib/storageBenchmark/file.php without signals or disk probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/storageBenchmark/file.php';

class StorageBenchmarkSignalRegistrationSafetyTest extends FunctionObservationTestCase
{
    private const SIGNALS = ['SIGTERM' => 101, 'SIGINT' => 102, 'SIGHUP' => 103];

    /** Export the real controller while substituting every process and filesystem operation. */
    private function fixture(): string
    {
        return $this->pmssObservationFunctionsFixture('BenchmarkSignalRegistrationFixture', [
            'storageBenchmarkSignalExitInstall', 'storageBenchmarkRunFileTests',
        ],
            <<<'PHP'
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
PHP
            .'$GLOBALS["signals"] = '.var_export(self::SIGNALS, true).';', ['observe', 'operationObserve', 'operationCaptureObserve']);
    }

    public function testRegistrationFailureCleansBeforePropagationAndKeepsShutdownRetry(): void
    {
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
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
foreach ($GLOBALS['signals'] as $name => $signal) {
    foreach ([null, new \RuntimeException('fixture'), new \Error('fixture')] as $failure) {
        $GLOBALS['failedSignal'] = $signal;
        $GLOBALS['shutdown'] = null;
        [$result, $caught, $before] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkRunFileTests',
                ['/fixture', '/fixture/log', 'stamp', 'label', 'id', '/dev/fixture', 'ext4', 500, 30]);
        if ($GLOBALS['shutdown'] !== null) ($GLOBALS['shutdown'])();
        $rows[] = [$name, $result, $caught !== null && ($failure === null
            ? get_class($caught) === 'RuntimeException'
                && $caught->getMessage() === 'Unable to install benchmark signal handler for '.$name
            : $caught === $failure), $before, $GLOBALS['events']];
    }
}
PHP)));
    }

    public function testSuccessMissingExtensionsAndUndefinedSignalsKeepTheirHandling(): void
    {
        $this->assertSame([
            [null, [['async', true], ['signal', 101, true], ['signal', 102, true], ['signal', 103, true]]],
            [null, []], [null, []], [null, []],
            [null, [['async', true], ['signal', 101, true], ['signal', 103, true]]],
        ], $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
foreach ([[], ['pcntl_signal'], ['pcntl_async_signals'], ['pcntl_signal', 'pcntl_async_signals']] as $missing) {
    $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkSignalExitInstall');
}
$GLOBALS['missing'] = [];
unset($GLOBALS['signals']['SIGINT']);
$rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkSignalExitInstall');
PHP)));
    }
}
