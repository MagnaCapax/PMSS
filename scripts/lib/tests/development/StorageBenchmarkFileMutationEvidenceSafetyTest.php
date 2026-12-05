<?php
/** Verify native mutation evidence in scripts/lib/storageBenchmark/file.php without disk or signal operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/runtime.php';
require_once dirname(__DIR__, 2).'/storageBenchmark/file.php';

class StorageBenchmarkFileMutationEvidenceSafetyTest extends TestCase
{
    private const SIGNALS = ['SIGTERM' => 101, 'SIGINT' => 102, 'SIGHUP' => 103];
    private const CLEANUP = ['clear', 'current', 'unlink'];

    /** Intercept every operation; exported guards retain their real implementation. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkFileMutationEvidenceFixture', ['observe', 'operationObserve']).<<<'PHP'
function clearstatcache($clear, $path) { observe('clear'); }
function lstat($path) { return observe('current', $GLOBALS['current']); }
function unlink($path) { return observe('unlink', $GLOBALS['removed']); }
function function_exists($name) { return !in_array($name, $GLOBALS['missing'], true); }
function defined($name) { return isset($GLOBALS['signals'][$name]); }
function constant($name) { return $GLOBALS['signals'][$name]; }
// false is a valid previous async mode, not a failed request.
function pcntl_async_signals($enabled) { return observe(['async', $enabled], false, 'async'); }
function pcntl_signal($signal, $handler) {
    return observe(['signal', $signal, is_callable($handler)],
        $signal === $GLOBALS['selectedSignal'] ? $GLOBALS['registered'] : true, 'signal');
}
function storageBenchmarkRequireCommandField(...$args) { return observe('free', '1000'); }
function random_bytes($length) { return str_repeat('a', $length); }
function storageBenchmarkFileReserve($path) { return observe('reserve', ['dev' => 7, 'ino' => 19]); }
// Capture retries instead of registering any real shutdown side effect.
function register_shutdown_function($callback) { observe('register'); $GLOBALS['shutdown'] = $callback; }
function pmssCommandPath($name) { throw new \RuntimeException('Unexpected preallocation lookup'); }
$GLOBALS['current'] = ['dev' => 7, 'ino' => 19];
$GLOBALS['removed'] = true;
$GLOBALS['selectedSignal'] = null;
$GLOBALS['missing'] = [];
$malformed = [false, null, 0, 1, -1, 0.0, 1.0, '1', 'true', [], [true], new \stdClass()];
PHP;
        return $script.'$GLOBALS["signals"] = '.var_export(self::SIGNALS, true).';'.\pmssTestingFunctionExports([
            'pmssFilesystemPathHasNulByte', 'pmssFilesystemStatSameInode', 'storageBenchmarkFileCleanup',
            'storageBenchmarkSignalExitInstall', 'storageBenchmarkRunFileTests',
        ], 'BenchmarkFileMutationEvidenceFixture');
    }

    public function testOnlyNativeRemovalSuccessCertifiesCleanup(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (array_merge($malformed, [true]) as $removed) {
    $GLOBALS['removed'] = $removed;
    $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkFileCleanup',
        ['/fixture/data', ['dev' => 7, 'ino' => 19]]);
}
echo json_encode($rows);
PHP;
        $expected = array_fill(0, 12, [false, self::CLEANUP]);
        $expected[] = [true, self::CLEANUP];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testMalformedRegistrationStopsBeforeAllocationAndRetainsCleanupRetry(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ($GLOBALS['signals'] as $name => $signal) {
    foreach ($malformed as $registered) {
        $GLOBALS['selectedSignal'] = $signal;
        $GLOBALS['registered'] = $registered;
        $GLOBALS['events'] = [];
        $GLOBALS['shutdown'] = null;
        [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\storageBenchmarkRunFileTests',
            ['/fixture', '/fixture/log', 'stamp', 'label', 'id', '/dev/fixture', 'ext4', 500, 30]);
        $before = $GLOBALS['events'];
        if ($GLOBALS['shutdown'] !== null) ($GLOBALS['shutdown'])();
        $rows[] = [$result, $caught !== null && get_class($caught) === 'RuntimeException'
            && $caught->getMessage() === 'Unable to install benchmark signal handler for '.$name,
            $before, $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (array_keys(self::SIGNALS) as $name) {
            $events = ['free', 'reserve', 'register', ['async', true]];
            foreach (self::SIGNALS as $signalName => $signal) {
                $events[] = ['signal', $signal, true];
                if ($signalName === $name) break;
            }
            $events = array_merge($events, self::CLEANUP);
            $expected = array_merge($expected, array_fill(0, 12,
                [null, true, $events, array_merge($events, self::CLEANUP)]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeRegistrationAndMissingExtensionsKeepTheirHandling(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([[], ['pcntl_signal'], ['pcntl_async_signals']] as $missing) {
    $GLOBALS['missing'] = $missing;
    $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkSignalExitInstall');
}
echo json_encode($rows);
PHP;
        $this->assertSame([
            [null, [['async', true], ['signal', 101, true], ['signal', 102, true], ['signal', 103, true]]],
            [null, []], [null, []],
        ], $this->pmssRunInlinePhpJson($script));
    }

    public function testRemovalThrowablesPropagateUnchanged(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('cleanup'), new \Error('cleanup')] as $fault) {
    $GLOBALS['events'] = [];
    $GLOBALS['faults'] = ['unlink' => $fault];
    [$result, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\storageBenchmarkFileCleanup',
        ['/fixture/data', ['dev' => 7, 'ino' => 19]]);
    $rows[] = [$result, $caught === $fault, $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 2, [null, true, self::CLEANUP]), $this->pmssRunInlinePhpJson($script));
    }
}
