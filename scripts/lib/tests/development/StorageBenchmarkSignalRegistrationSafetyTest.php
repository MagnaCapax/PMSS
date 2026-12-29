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

    /** Setup and repeated cleanup faults retain precedence without consuming the shutdown retry. */
    public function testSignalSetupAndCleanupFaultsKeepPrecedenceAndRetry(): void
    {
        $cleanup = ['cleanup', '/fixture/pmss-fio-61616161.dat', ['dev' => 7, 'ino' => 19]];
        $expected = [];
        foreach ([null, 101, 102, 103] as $failedSignal) {
            $events = [['free'], ['reserve'], ['register'], ['async', true]];
            if ($failedSignal !== null) foreach (self::SIGNALS as $signal) {
                $events[] = ['signal', $signal, true];
                if ($signal === $failedSignal) break;
            }
            $events[] = $cleanup;
            array_push($expected, ...array_fill(0, $failedSignal === null ? 2 : 3,
                [null, true, $events, [null, true, [$cleanup]], [null, null, [$cleanup]]]));
        }
        $this->assertSame(array_merge(...array_fill(0, 9, $expected)),
            $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
foreach ([null, \RuntimeException::class, \Error::class] as $cleanupKind) foreach ([null, \RuntimeException::class, \Error::class] as $retryKind) {
    foreach ([null, 101, 102, 103] as $failedSignal) {
        // A false registration synthesizes its own RuntimeException; async failures are throwables.
        foreach (array_merge($failedSignal === null ? [] : [null], [new \RuntimeException('setup fault'), new \Error('setup fault')]) as $failure) {
            $cleanupFailure = $cleanupKind === null ? null : new $cleanupKind('cleanup fault');
            $GLOBALS['faults'] = $failedSignal === null ? ['async' => $failure] : [];
            if ($cleanupFailure !== null) $GLOBALS['faults']['cleanup'] = $cleanupFailure;
            $GLOBALS['shutdown'] = null;
            [$result, $caught, $before] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkRunFileTests',
                ['/fixture', '/fixture/log', 'stamp', 'label', 'id', '/dev/fixture', 'ext4', 500, 30]);
            $primary = $cleanupFailure ?? $failure;
            $matches = $primary !== null ? $caught === $primary : $caught instanceof \RuntimeException
                && $caught->getMessage() === 'Unable to install benchmark signal handler for '.array_search($failedSignal, $GLOBALS['signals'], true);
            // A shutdown cleanup may itself throw; the same callback must remain callable afterward.
            $retryFailure = $retryKind === null ? null : new $retryKind('retry fault');
            $GLOBALS['faults'] = ['cleanup' => $retryFailure];
            [$retryResult, $retryCaught, $retryEvents] = operationCaptureObserve($GLOBALS['shutdown']);
            $GLOBALS['faults'] = [];
            $after = operationCaptureObserve($GLOBALS['shutdown']);
            $rows[] = [$result, $matches, $before, [$retryResult, $retryCaught === $retryFailure, $retryEvents], $after];
        }
    }
}
PHP)));
    }
}
