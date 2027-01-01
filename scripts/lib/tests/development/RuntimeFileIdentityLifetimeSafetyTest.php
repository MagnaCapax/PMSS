<?php
/** Verify borrowed-stream lifetimes in scripts/lib/runtime/filesystem.php and pmssSupport/localFilesystem.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../runtime.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssSupport/localFilesystem.php';

class RuntimeFileIdentityLifetimeSafetyTest extends FunctionObservationTestCase
{
    public function testRetiredStreamsStopBeforeLaterProbesAndMetadataPublication(): void
    {
        $this->assertSame([
            [false, null, true, ['safe'], false],
            [false, null, true, ['safe', 'fstat'], false],
            [false, null, true, ['safe', 'fstat', 'stat'], false],
            [false, null, true, ['fstat'], false],
        ], $this->observe($this->pmssObservationRowsSource(<<<'PHP'
foreach ([[false, 'safe'], [false, 'fstat'], [false, 'stat'], [true, 'fstat']] as [$supplied, $phase]) {
    $GLOBALS['retireAt'] = $phase;
    $rows[] = check($supplied);
}
PHP)));
    }

    public function testProbeFaultsRetainIdentityAndCallerOwnedSurvivors(): void
    {
        $expected = [];
        foreach ([0, 1] as $kind) {
            foreach ([['safe'], ['safe', 'fstat'], ['safe', 'fstat', 'stat'], ['fstat']] as $events) {
                foreach ([true, false] as $live) $expected[] = [null, null, true, $events, $live];
            }
        }
        $this->assertSame($expected, $this->observe($this->pmssObservationRowsSource(<<<'PHP'
foreach (\pmssTestingFaults('probe failure') as $primaryFault) {
    foreach ([[false, 'safe'], [false, 'fstat'], [false, 'stat'], [true, 'fstat']] as [$supplied, $phase]) {
        foreach ([null, $phase] as $retireAt) {
            $GLOBALS['failure'] = $primaryFault;
            $GLOBALS['faults'] = [$phase => $GLOBALS['failure']];
            $rows[] = check($supplied);
        }
    }
}
PHP)));
    }

    /** Later armed probes cannot replace the first fault or publish metadata; a fresh call still works. */
    public function testPendingProbeFaultsStopAtTheFirstFailureAndPermitRecovery(): void
    {
        $expected = [];
        foreach ([0, 1] as $kind) {
            foreach ([['safe'], ['safe', 'fstat'], ['safe', 'fstat', 'stat'], ['fstat']] as $events) {
                foreach ([0, 1, 2] as $pending) foreach ([true, false] as $live) {
                    $expected[] = [[null, null, true, $events, $live],
                        [true, ['dev' => 7, 'ino' => 19], true, count($events) === 1 && $events[0] === 'fstat'
                            ? ['fstat'] : ['safe', 'fstat', 'stat'], true]];
                }
            }
        }
        $this->assertSame($expected, $this->observe($this->pmssObservationRowsSource(<<<'PHP'
foreach (\pmssTestingFaults('first probe') as $primaryFault) {
    foreach ([[false, 'safe'], [false, 'fstat'], [false, 'stat'], [true, 'fstat']] as [$supplied, $phase]) {
        foreach (\pmssTestingFaults('pending probe', true) as $pending) {
            foreach ([null, $phase] as $retireAt) {
                $GLOBALS['failure'] = $primaryFault;
                $GLOBALS['faults'] = [$phase => $GLOBALS['failure']] + array_fill_keys(
                    array_slice(['safe', 'fstat', 'stat'], array_search($phase, ['safe', 'fstat', 'stat'], true) + 1), $pending);
                $failed = check($supplied);
                // Clear only the injected state; recovery must reacquire and publish native metadata.
                $GLOBALS['faults'] = []; $GLOBALS['failure'] = $GLOBALS['retireAt'] = null;
                $rows[] = [$failed, check($supplied)];
            }
        }
    }
}
PHP)));
    }

    public function testLiveStreamsKeepMatchingMetadataAndSuppliedSnapshotPolicy(): void
    {
        $expected = [];
        foreach ([false, true] as $supplied) {
            foreach ([[true, ['dev' => 7, 'ino' => 19]], [false, ['dev' => 7, 'ino' => 19]],
                [false, null], [$supplied, []], [true, ['dev' => PHP_INT_MIN, 'ino' => PHP_INT_MAX]]]
                as [$match, $metadata]) {
                $expected[] = [$match, $metadata, true, $supplied ? ['fstat'] : ['safe', 'fstat', 'stat'], true];
            }
        }
        $this->assertSame($expected, $this->observe($this->pmssObservationRowsSource(<<<'PHP'
foreach ([false, true] as $supplied) {
    foreach ([[['dev' => 7, 'ino' => 19], ['dev' => 7, 'ino' => 19]],
        [['dev' => 7, 'ino' => 19], ['dev' => 7, 'ino' => 20]],
        [false, ['dev' => 7, 'ino' => 19]], [[], []],
        [['dev' => PHP_INT_MIN, 'ino' => PHP_INT_MAX], ['dev' => PHP_INT_MIN, 'ino' => PHP_INT_MAX]]]
        as [$opened, $named]) {
        $rows[] = check($supplied);
    }
}
PHP)));
    }

    /** Both independently delivered copies must satisfy the same lifetime assertions. */
    private function observe(string $script): array
    {
        $runtime = $this->observeCopy($script, 'pmss');
        $this->assertSame($runtime, $this->observeCopy($script, 'pmssSupportLocal'), 'Customer-local inode lifetime');
        return $runtime;
    }

    /** Intercept path probes; native memory-stream operations expose stale-handle use. */
    private function observeCopy(string $script, string $prefix): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('FileIdentityLifetimeFixture', [$prefix.'StreamHandleIsOpen', $prefix.'FilesystemStatSameInode',
                'pmssFilesystemStatHasIdentity', $prefix.'LockFileHandleMatchesPath'],
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
$GLOBALS['opened'] = $GLOBALS['named'] = ['dev' => 7, 'ino' => 19];
function probe($phase, $result) {
    if (($GLOBALS['retireAt'] ?? null) === $phase) \fclose($GLOBALS['stream']);
    return observe($phase, $result);
}
function pmssLockFilePathIsSafe($path) { return probe('safe', true); }
function pmssSupportLocalLockFilePathIsSafe($path) { return probe('safe', true); }
function fstat($handle) { \fstat($handle); return probe('fstat', $GLOBALS['opened']); }
function stat($path) { return probe('stat', $GLOBALS['named']); }
function check($supplied) {
    $GLOBALS['events'] = [];
    $stream = $GLOBALS['stream'] = \pmssTestingMemoryStreamCreate('state');
    $metadata = ['stale' => true];
    try {
        [$result, $caught] = pmssTestingOperationCapture($GLOBALS['matcher'],
            [$stream, '/fixture/state', $supplied ? $GLOBALS['named'] : null, &$metadata]);
        return [$result, $metadata, $caught === ($GLOBALS['failure'] ?? null),
            $GLOBALS['events'], is_resource($stream)];
    } finally {
        // The helper borrows its stream; only this fixture closes surviving handles.
        \pmssTestingStreamLeaksClose([$stream]);
    }
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP, ['observe'])
            .'$GLOBALS["matcher"] = '.var_export('FileIdentityLifetimeFixture\\'.$prefix.'LockFileHandleMatchesPath', true).';'.$script);
    }
}
