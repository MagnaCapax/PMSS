<?php
/** Verify acquisition/release lifetimes in scripts/lib/runtime/locks.php using memory streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeLockLifecycleLifetimeSafetyTest extends TestCase
{
    /** Retired handles must neither reach another I/O stage nor transfer to the caller. */
    public function testAcquisitionRefusesStreamsRetiredDuringValidationOrLocking(): void
    {
        $script = <<<'PHP'
$rows = [];
foreach (['match', 'lock'] as $phase) foreach ([true, false] as $status) {
    foreach ([true, false] as $closeOnBusy) $rows[] = check($phase, true, $status, null, $closeOnBusy);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (['match', 'lock'] as $phase) foreach ([true, false] as $status) {
            foreach ([true, false] as $closeOnBusy) {
                $expected[] = [false, $phase === 'lock' && !$status, false, true,
                    $phase === 'match' ? ['open', 'match'] : ['open', 'match', 'lock']];
            }
        }
        $this->assertSame($expected, $this->observe($script));
    }

    /** Closing during a callback must not replace its original exception or error. */
    public function testCallbackFaultsPreserveIdentityAndCloseOnlySurvivingStreams(): void
    {
        $script = <<<'PHP'
$rows = [];
foreach (['match', 'lock', 'unlock'] as $phase) foreach ([true, false] as $retire) {
    foreach ([\RuntimeException::class, \Error::class] as $kind) foreach ([true, false] as $closeOnBusy) {
        $rows[] = check($phase, $retire, true, new $kind('callback failure'), $closeOnBusy);
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (['match', 'lock', 'unlock'] as $phase) foreach ([true, false] as $retire) {
            $events = $phase === 'unlock' ? ['unlock']
                : ($phase === 'match' ? ['open', 'match'] : ['open', 'match', 'lock']);
            if (!$retire) $events[] = 'close';
            $expected = array_merge($expected, array_fill(0, 4,
                [null, $phase === 'unlock' ? null : false, false, true, $events]));
        }
        $this->assertSame($expected, $this->observe($script));
    }

    /** Keep native refusal, busy retention, acquisition and optional-unlock contracts. */
    public function testLiveStreamsAndOrdinaryReleasePreserveOwnershipPolicies(): void
    {
        $script = <<<'PHP'
$rows = [];
foreach (['match', 'lock', 'unlock'] as $phase) foreach ([true, false] as $status) {
    foreach ([true, false] as $closeOnBusy) $rows[] = check($phase, false, $status, null, $closeOnBusy);
}
$rows[] = check('unlock', true, true);
$rows[] = check('unlock', true, false);
$rows[] = check('unlock', false, true, null, true, false);
echo json_encode($rows);
PHP;
        $expected = [];
        foreach (['match', 'lock', 'unlock'] as $phase) foreach ([true, false] as $status) {
            foreach ([true, false] as $closeOnBusy) {
                $release = $phase === 'unlock';
                $live = !$release && ($status || ($phase === 'lock' && !$closeOnBusy));
                $events = $release ? ['unlock'] : ['open', 'match'];
                if (!$release && ($phase === 'lock' || $status)) $events[] = 'lock';
                if (!$live) $events[] = 'close';
                $expected[] = [$release ? null : ($live ? 'stream' : false),
                    $release ? null : ($phase === 'lock' && !$status), $live, true, $events];
            }
        }
        foreach ([true, false] as $status) $expected[] = [null, null, false, true, ['unlock']];
        $expected[] = [null, null, false, true, ['close']];
        $this->assertSame($expected, $this->observe($script));
    }

    /** Intercept only lock boundaries; native memory-stream I/O detects stale-handle use. */
    private function observe(string $script): array
    {
        $fixture = \PMSS\Testing\ProcessFixture\source('LockLifecycleLifetimeFixture', ['observe']).<<<'PHP'
function probe($phase, $handle) {
    \stream_get_meta_data($handle);
    if ($GLOBALS['retire'] && $GLOBALS['phase'] === $phase) \fclose($handle);
    return observe($phase, $GLOBALS['phase'] === $phase ? $GLOBALS['status'] : true);
}
function pmssLockFilePathIsSafe($path) { return true; }
function pmssLockFileHandleMatchesPath($handle, $path) { return probe('match', $handle); }
function fopen($path, $mode) {
    observe('open');
    return $GLOBALS['stream'] = \pmssTestingMemoryStreamCreate('state');
}
function flock($handle, $flags) { return probe($flags === LOCK_UN ? 'unlock' : 'lock', $handle); }
function fclose($handle) { observe('close'); return \fclose($handle); }
function check($phase, $retire, $status, $failure = null, $closeOnBusy = true, $unlock = true) {
    $GLOBALS['phase'] = $phase; $GLOBALS['retire'] = $retire; $GLOBALS['status'] = $status;
    $GLOBALS['faults'] = $failure === null ? [] : [$phase => $failure];
    $GLOBALS['events'] = []; $GLOBALS['stream'] = null;
    $release = $phase === 'unlock'; $busy = $release ? null : true;
    if ($release) $GLOBALS['stream'] = \pmssTestingMemoryStreamCreate('state');
    try {
        [$result, $caught] = pmssTestingOperationCapture($release ? __NAMESPACE__.'\\pmssLockHandleRelease'
            : __NAMESPACE__.'\\pmssLockFileAcquire', $release ? [$GLOBALS['stream'], $unlock]
            : ['/fixture/lock', true, 'c', false, $closeOnBusy, &$busy]);
        return [is_resource($result) ? 'stream' : $result, $busy,
            is_resource($GLOBALS['stream']), $caught === $failure, $GLOBALS['events']];
    } finally {
        if (is_resource($GLOBALS['stream'])) \fclose($GLOBALS['stream']);
    }
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        $fixture .= \pmssTestingFunctionExports(['pmssStreamHandleIsOpen', 'pmssLockFileAcquire', 'pmssLockHandleRelease'],
            'LockLifecycleLifetimeFixture');
        return $this->pmssRunInlinePhpJson($fixture.$script);
    }
}
