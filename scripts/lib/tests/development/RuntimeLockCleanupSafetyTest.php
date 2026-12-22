<?php
/** Verify cleanup results, ownership and fault precedence in scripts/lib/runtime/locks.php with memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class RuntimeLockCleanupSafetyTest extends InputObservationTestCase
{
    /** Cleanup return evidence cannot rescue a refusal, alter busy, or consume a transferred stream. */
    public function testCloseResultsPreserveAcquisitionContentionAndReleaseContracts(): void
    {
        $cases = $expected = [];
        foreach ([
            ['acquired', 'stream', false, ['open', 'match', 'lock'], true],
            ['mismatch', false, false, ['open', 'match', 'close'], false],
            ['busy', false, true, ['open', 'match', 'lock', 'close'], false],
            ['retained', 'stream', true, ['open', 'match', 'lock'], true],
            ['unlock', null, null, ['unlock', 'close'], false],
            ['skip-unlock', null, null, ['close'], false],
        ] as [$scenario, $result, $busy, $events, $live]) {
            foreach ([true, false, null, 0, 1, '1', []] as $closeResult) {
                foreach ([false, true] as $before) {
                    $cases[] = [$scenario, $closeResult, null, null, null, $before];
                    $expected[] = [$result, $busy, true, $events, $live || $before];
                }
            }
        }
        $this->assertSame($expected, $this->observeCases($cases));
    }

    /** Refused or malformed cleanup results must not replace the exact pending exception or error. */
    public function testOperationFaultsSurviveEveryNonThrowingCleanupResult(): void
    {
        $cases = $expected = [];
        foreach (['match', 'lock', 'unlock'] as $phase) {
            foreach (['RuntimeException', 'Error'] as $kind) {
                foreach ([true, false, null, 0, 1, '1', []] as $closeResult) {
                    $cases[] = [$phase === 'unlock' ? 'unlock' : 'acquired', $closeResult, $phase, $kind];
                    $events = $phase === 'unlock' ? ['unlock', 'close'] : ['open', 'match'];
                    if ($phase === 'lock') $events[] = 'lock';
                    if ($phase !== 'unlock') $events[] = 'close';
                    $expected[] = [null, $phase === 'unlock' ? null : false, true, $events, false];
                }
            }
        }
        $this->assertSame($expected, $this->observeCases($cases));
    }

    /** Finally faults retain PHP precedence, whether closure retires its stream before throwing or not. */
    public function testCloseFaultsOverridePendingFaultsAndExposeLifetimeBeforeFixtureCleanup(): void
    {
        $cases = $expected = [];
        foreach ([
            ['mismatch', null, false, ['open', 'match', 'close']],
            ['busy', null, true, ['open', 'match', 'lock', 'close']],
            ['acquired', 'match', false, ['open', 'match', 'close']],
            ['acquired', 'lock', false, ['open', 'match', 'lock', 'close']],
            ['unlock', 'unlock', null, ['unlock', 'close']],
            ['skip-unlock', null, null, ['close']],
        ] as [$scenario, $phase, $busy, $events]) {
            foreach ($phase === null ? [null] : ['RuntimeException', 'Error'] as $kind) {
                foreach (['RuntimeException', 'Error'] as $closeKind) foreach ([false, true] as $before) {
                    $cases[] = [$scenario, true, $phase, $kind, $closeKind, $before];
                    $expected[] = [null, $busy, true, $events, $before];
                }
            }
        }
        $this->assertSame($expected, $this->observeCases($cases));
    }

    /** A successful transfer and the legacy retained-busy result must both bypass even failing cleanup. */
    public function testTransferredStreamsNeverReachThrowingCleanup(): void
    {
        $cases = $expected = [];
        foreach (['acquired', 'retained'] as $scenario) foreach (['RuntimeException', 'Error'] as $kind) {
            foreach ([false, true] as $before) {
                $cases[] = [$scenario, true, null, null, $kind, $before];
                $expected[] = ['stream', $scenario === 'retained', true, ['open', 'match', 'lock'], true];
            }
        }
        $this->assertSame($expected, $this->observeCases($cases));
    }

    /** Keep real lifecycle helpers; all path, open, lock and close boundaries are intercepted. */
    private function observeCases(array $cases): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationFixture('RuntimeLockCleanupFixture',
            'scripts/lib/runtime/filesystemStream.php', <<<'PHP'
function pmssLockFilePathIsSafe($path) { return true; }
function pmssLockFileHandleMatchesPath($handle, $path) {
    return observe('match', $GLOBALS['scenario'] !== 'mismatch');
}
function fopen($path, $mode) {
    observe('open');
    return $GLOBALS['handle'] = \pmssTestingMemoryStreamCreate('state');
}
function flock($handle, $flags) {
    \stream_get_meta_data($handle);
    return observe($flags === LOCK_UN ? 'unlock' : 'lock',
        !in_array($GLOBALS['scenario'], ['busy', 'retained'], true));
}
function fclose($handle) {
    // Detect a second close even if its injected fault would hide native stale-handle diagnostics.
    \stream_get_meta_data($handle);
    if ($GLOBALS['before']) return observe('close', $GLOBALS['closeResult']);
    return releaseThenObserve('close', $handle, $GLOBALS['closeResult']);
}
PHP
            , ['observe', 'releaseThenObserve'], ['locks.php']).\pmssTestingCaseRowsSource($cases, <<<'PHP'
    $case += [2 => null, 3 => null, 4 => null, 5 => false];
    [$scenario, $closeResult, $phase, $kind, $closeKind, $before] = $case;
    $GLOBALS['events'] = $GLOBALS['faults'] = [];
    $operationFault = $closeFault = null;
    if ($phase !== null) $GLOBALS['faults'][$phase] = $operationFault = new $kind('operation fault');
    if ($closeKind !== null) $GLOBALS['faults']['close'] = $closeFault = new $closeKind('cleanup fault');
    $release = $scenario === 'unlock' || $scenario === 'skip-unlock';
    $handle = $release ? \pmssTestingMemoryStreamCreate('state') : null;
    $busy = $release ? null : true;
    try {
        [$result, $caught] = pmssTestingOperationCapture($release ? __NAMESPACE__.'\\pmssLockHandleRelease'
            : __NAMESPACE__.'\\pmssLockFileAcquire', $release ? [$handle, $scenario !== 'skip-unlock']
            : ['/fixture/lock', true, 'c+', false, $scenario !== 'retained', &$busy]);
        // Expected precedence follows the scenario's contract, independently of observed events.
        $mustClose = !in_array($scenario, ['acquired', 'retained'], true) || $phase !== null;
        $expectedFault = $mustClose && $closeFault !== null ? $closeFault : $operationFault;
        $rows[] = [is_resource($result) ? 'stream' : $result, $busy, $caught === $expectedFault,
            $GLOBALS['events'], is_resource($handle)];
    } finally {
        // Observe unsuccessful closes and transferred handles before native fixture-owned release.
        \pmssTestingStreamLeaksClose([$handle]);
    }
PHP));
    }
}
