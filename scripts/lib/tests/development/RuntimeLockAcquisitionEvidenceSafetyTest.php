<?php
/** Verify native lock acquisition evidence and contention cleanup using intercepted memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeLockAcquisitionEvidenceSafetyTest extends TestCase
{
    /** Unknown lock results must not clear busy, even if they are truthy. */
    public function testMalformedObservationsRetainBusyAndStreamOwnershipPolicy(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
$context = stream_context_create();
$values = [null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1', [], [true],
    new \stdClass(), $context, \pmssTestingStringableValue('1', new \Error('Unexpected conversion'))];
foreach ([false, true] as $nonBlocking) foreach ([false, true] as $closeOnBusy) {
    foreach ($values as $value) $rows[] = acquisitionObserve($value, $nonBlocking, $closeOnBusy);
}
echo json_encode([$rows, is_resource($context)]);
PHP;
        $expected = [];
        foreach ([false, true] as $nonBlocking) foreach ([false, true] as $closeOnBusy) {
            $events = ['safe', ['open', '/fixture/lock', 'c+'], 'match',
                ['lock', LOCK_EX | ($nonBlocking ? LOCK_NB : 0)]];
            if ($closeOnBusy) $events[] = 'close';
            $expected = array_merge($expected, array_fill(0, 17,
                [!$closeOnBusy, true, !$closeOnBusy, true, $events]));
        }
        $this->assertSame([$expected, true], $this->pmssRunInlinePhpJson($script));
    }

    /** Native booleans retain flags, parent creation, busy reset and caller-selected open modes. */
    public function testNativeBooleansPreserveAcquisitionAndContentionContracts(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([true, false] as $status) foreach ([false, true] as $nonBlocking) {
    foreach ([false, true] as $closeOnBusy) foreach (['c', 'c+', 'a', 'a+', 'r+'] as $mode) {
        $rows[] = acquisitionObserve($status, $nonBlocking, $closeOnBusy, true, $mode);
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([true, false] as $status) foreach ([false, true] as $nonBlocking) {
            foreach ([false, true] as $closeOnBusy) foreach (['c', 'c+', 'a', 'a+', 'r+'] as $mode) {
                $retained = $status || !$closeOnBusy;
                $events = ['safe', ['parent', '/fixture', 0755], ['open', '/fixture/lock', $mode],
                    'match', ['lock', LOCK_EX | ($nonBlocking ? LOCK_NB : 0)]];
                if (!$retained) $events[] = 'close';
                $expected[] = [$retained, !$status, $retained, true, $events];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** A lock throwable closes the acquired stream and propagates before marking contention. */
    public function testLockThrowablesPreserveIdentityAndCloseRegardlessOfBusyPolicy(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([false, true] as $nonBlocking) foreach ([false, true] as $closeOnBusy) {
    foreach ([\RuntimeException::class, \Error::class] as $type) {
        $rows[] = acquisitionObserve(true, $nonBlocking, $closeOnBusy, false, 'c+', new $type('lock'));
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([false, true] as $nonBlocking) foreach ([false, true] as $closeOnBusy) {
            $expected = array_merge($expected, array_fill(0, 2,
                [false, false, false, true, ['safe', ['open', '/fixture/lock', 'c+'], 'match',
                    ['lock', LOCK_EX | ($nonBlocking ? LOCK_NB : 0)], 'close']]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Export scripts/lib/runtime/locks.php acquisition; no disk opens or real locks occur. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('RuntimeLockAcquisitionFixture', ['observe', 'operationObserve'])
            .'require '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function pmssLockFilePathIsSafe($path) { return observe('safe', true); }
function pmssDirEnsureExists($path, $mode) { return observe(['parent', $path, $mode], true, 'parent'); }
function pmssLockFileHandleMatchesPath($handle, $path) { return observe('match', true); }
function fopen($path, $mode) {
    observe(['open', $path, $mode], null, 'open');
    return $GLOBALS['acquired'] = \pmssTestingMemoryStreamCreate('state');
}
function flock($handle, $flags) { return observe(['lock', $flags], $GLOBALS['status'], 'lock'); }
function fclose($handle) { return \pmssTestingMemoryStreamClose($handle, $GLOBALS['events'], null, true, 'close'); }
function acquisitionObserve($status, $nonBlocking, $closeOnBusy, $parent = false, $mode = 'c+', $failure = null) {
    $GLOBALS['status'] = $status;
    $GLOBALS['faults'] = $failure === null ? [] : ['lock' => $failure];
    // Alternate stale values so both success and refusal must publish their own busy state.
    $busy = $status === true && $failure === null;
    try {
        [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
            [__NAMESPACE__.'\\pmssLockFileAcquire', ['/fixture/lock', $nonBlocking, $mode, $parent, $closeOnBusy, &$busy]]);
        return [$result === $GLOBALS['acquired'], $busy, is_resource($GLOBALS['acquired']), $caught === $failure, $events];
    } finally {
        // Observe runtime cleanup before releasing caller-owned streams outside the interception.
        if (is_resource($GLOBALS['acquired'])) \fclose($GLOBALS['acquired']);
    }
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.\pmssTestingFunctionExports(['pmssStreamHandleIsOpen', 'pmssLockFileAcquire'], 'RuntimeLockAcquisitionFixture');
    }
}
