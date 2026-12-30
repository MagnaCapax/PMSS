<?php
/** Verify native mutation evidence in scripts/lib/storageBenchmark/file.php without disk or signal operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/runtime.php';
require_once dirname(__DIR__, 2).'/storageBenchmark/file.php';

class StorageBenchmarkFileMutationEvidenceSafetyTest extends FunctionObservationTestCase
{
    private const SIGNALS = ['SIGTERM' => 101, 'SIGINT' => 102, 'SIGHUP' => 103];
    private const CLEANUP = ['clear', 'current', 'unlink'];

    /** Intercept every operation; exported guards retain their real implementation. */
    private function fixture(): string
    {
        return $this->pmssObservationFunctionsFixture('BenchmarkFileMutationEvidenceFixture', [
            'pmssFilesystemPathHasNulByte', 'pmssFilesystemStatSameInode', 'pmssFilesystemStatHasIdentity', 'storageBenchmarkFileCleanup',
            'storageBenchmarkSignalExitInstall', 'storageBenchmarkRunFileTests',
        ],
            'require_once '.var_export(__DIR__.'/../../testing/inputFixture.php', true).';'.<<<'PHP'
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
PHP
            .'$GLOBALS["signals"] = '.var_export(self::SIGNALS, true).';', ['observe', 'operationObserve', 'operationCaptureObserve', 'operationFaultRows']);
    }

    public function testOnlyNativeRemovalSuccessCertifiesCleanup(): void
    {
        $this->assertSame(array_merge(array_fill(0, 12, [false, self::CLEANUP]), [[true, self::CLEANUP]]),
            $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
foreach (array_merge($malformed, [true]) as $removed) {
    $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkFileCleanup',
        ['/fixture/data', ['dev' => 7, 'ino' => 19]]);
}
PHP)));
    }

    public function testMalformedRegistrationStopsBeforeAllocationAndRetainsCleanupRetry(): void
    {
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
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
foreach ($GLOBALS['signals'] as $name => $signal) {
    foreach ($malformed as $registered) {
        $GLOBALS['selectedSignal'] = $signal;
        $GLOBALS['shutdown'] = null;
        [$result, $caught, $before] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkRunFileTests',
                ['/fixture', '/fixture/log', 'stamp', 'label', 'id', '/dev/fixture', 'ext4', 500, 30]);
        if ($GLOBALS['shutdown'] !== null) ($GLOBALS['shutdown'])();
        $rows[] = [$result, $caught !== null && get_class($caught) === 'RuntimeException'
            && $caught->getMessage() === 'Unable to install benchmark signal handler for '.$name,
            $before, $GLOBALS['events']];
    }
}
PHP)));
    }

    public function testNativeRegistrationAndMissingExtensionsKeepTheirHandling(): void
    {
        $this->assertSame([
            [null, [['async', true], ['signal', 101, true], ['signal', 102, true], ['signal', 103, true]]],
            [null, []], [null, []],
        ], $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
foreach ([[], ['pcntl_signal'], ['pcntl_async_signals']] as $missing) {
    $rows[] = operationObserve(__NAMESPACE__.'\\storageBenchmarkSignalExitInstall');
}
PHP)));
    }

    public function testRemovalThrowablesPropagateUnchanged(): void
    {
        $this->assertSame(array_fill(0, 2, [null, true, self::CLEANUP]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(operationFaultRows(['unlink' => 'cleanup'], __NAMESPACE__.'\\storageBenchmarkFileCleanup',
    ['/fixture/data', ['dev' => 7, 'ino' => 19]]));
PHP));
    }

    /** Faulted probes must stop removal; a later attempt must inspect the current inode again. */
    public function testCleanupProbeFaultsStopAndRetriesReacquireMetadata(): void
    {
        $this->assertSame(array_fill(0, 468, [true, true, true, true]),
            $this->pmssRunInlinePhpJson($this->fixture().$this->pmssObservationRowsSource(<<<'PHP'
$identity = ['dev' => 7, 'ino' => 19];
$metadata = [$identity, ['dev' => 8, 'ino' => 19], ['dev' => 7, 'ino' => 20], false];
$conversion = new class { public function __toString() { throw new \Error('Unexpected metadata conversion'); } };
foreach (\pmssTestingFieldMutations($identity, ['dev', 'ino'],
    [null, false, true, '7', '19', 7.0, 19.0, [], [7], new \stdClass(), $conversion]) as [, $snapshot]) $metadata[] = $snapshot;
foreach (['clear' => ['clear'], 'current' => ['clear', 'current'], 'unlink' => ['clear', 'current', 'unlink']] as $phase => $prefix) {
    foreach ([new \RuntimeException('cleanup fault'), new \Error('cleanup fault')] as $failure) {
        foreach ([null, new \RuntimeException('pending cleanup'), new \Error('pending cleanup')] as $pending)
        foreach ($metadata as $nextMetadata) {
            // Every later I/O boundary is armed; only the earliest fault may propagate.
            $later = array_slice(['clear', 'current', 'unlink'], count($prefix));
            $GLOBALS['current'] = $identity;
            $GLOBALS['faults'] = [$phase => $failure] + array_fill_keys($later, $pending);
            [$result, $caught, $firstEvents] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkFileCleanup',
                ['/fixture/data', $identity]);
            // Refreshed metadata, rather than a prior match, authorizes a second unlink.
            $owned = $nextMetadata === $identity;
            $GLOBALS['faults'] = $owned ? [] : ['unlink' => $pending]; $GLOBALS['current'] = $nextMetadata;
            [$retry, $retryFault, $retryEvents] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkFileCleanup',
                ['/fixture/data', $identity]);
            // Refusal must not poison later cleanup when fresh native metadata confirms ownership.
            $GLOBALS['faults'] = []; $GLOBALS['current'] = $identity;
            [$recovered, $recoveryFault, $recoveryEvents] = operationCaptureObserve(__NAMESPACE__.'\\storageBenchmarkFileCleanup',
                ['/fixture/data', $identity]);
            $rows[] = [$result === null && $caught === $failure && $firstEvents === $prefix,
                $retry === $owned && $retryFault === null,
                $retryEvents === ($owned ? ['clear', 'current', 'unlink'] : ['clear', 'current']),
                $recovered === true && $recoveryFault === null && $recoveryEvents === ['clear', 'current', 'unlink']];
        }
    }
}
PHP)));
    }
}
