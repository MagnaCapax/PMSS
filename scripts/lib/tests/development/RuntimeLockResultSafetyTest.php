<?php
/** Verify lock acquisition results and PID evidence before transfer or payload mutation. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';
require_once __DIR__.'/../../runtime.php';

final class RuntimeLockResultSafetyTest extends FunctionObservationTestCase
{
    use TextContainerEvidenceTestTrait;

    /** Invalid acquisition results must reach the existing skip callback without conversion. */
    public function testMalformedAcquisitionsUseSkipPolicyAndLeaveResourcesUntouched(): void
    {
        $this->pmssAssertTextContainerEvidence($this->fixture(), 'held', <<<'PHP'
    $context = \stream_context_create();
    $skip = new \RuntimeException('skip');
    $onBusy = static function ($message) use ($skip): void { observe(['busy', $message], null, 'busy'); throw $skip; };
    foreach (array_merge([false, null, true, 0, 1, -1, 0.0, 1.0, INF, NAN, '', 'held', $context], $containers) as $index => $GLOBALS['lockResult']) {
        // A live stream is the valid case below; every other container must be refused.
        if ($GLOBALS['lockResult'] === $stream) continue;
        foreach ([null, static function ($path) { return observe(['callback', $path], $GLOBALS['lockResult'], 'callback'); }] as $acquire) {
            [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssCronLockAcquire', ['fixture', $onBusy, $acquire]);
            $expected = [['path', 'pmss-fixture.lock'], $acquire === null
                ? ['acquire', '/fixture/lock', true] : ['callback', '/fixture/lock'],
                ['busy', 'fixture already running; skipping']];
            if ($result !== null || $caught !== $skip || $events !== $expected) $rows[] = $index;
        }
    }
    if (!is_resource($context)) $rows[] = 'closed context';
PHP);
    }

    /** Valid acquired streams transfer unchanged, without invoking skip handling or closing. */
    public function testLiveStreamsRetainIdentityContentsAndOwnership(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
$GLOBALS['lockResult'] = \pmssTestingMemoryStreamCreate('previous pid');
try {
    foreach ([null, static function ($path) { return observe(['callback', $path], $GLOBALS['lockResult'], 'callback'); }] as $acquire) {
        [$handle, $events] = operationObserve(__NAMESPACE__.'\\pmssCronLockAcquire', ['fixture',
            static function (): void { throw new \Error('unexpected skip'); }, $acquire]);
        if ($handle !== $GLOBALS['lockResult'] || !is_resource($handle) || ftell($handle) !== 0
            || stream_get_contents($handle) !== 'previous pid' || $events !== [['path', 'pmss-fixture.lock'],
                $acquire === null ? ['acquire', '/fixture/lock', true] : ['callback', '/fixture/lock']]) $rows[] = 'transfer';
        \rewind($handle);
    }
} finally { \fclose($GLOBALS['lockResult']); }
PHP);
    }

    /** Failed or malformed PID lookup must preserve both bytes and the caller's current offset. */
    public function testInvalidPidEvidenceDoesNotEnterPayloadWriter(): void
    {
        $this->pmssAssertTextContainerEvidence($this->fixture(), '123', <<<'PHP'
    $handle = \pmssTestingMemoryStreamCreate('previous pid');
    try {
        foreach (array_merge([false, null, true, 0, -1, 0.0, 1.0, INF, NAN, '', '123'], $containers) as $index => $GLOBALS['pid']) {
            \fseek($handle, 4);
            if (operationObserve(__NAMESPACE__.'\\pmssLockHandleWritePid', [$handle]) !== [false, ['pid']]
                || !is_resource($handle) || ftell($handle) !== 4) $rows[] = $index;
            \rewind($handle);
            if (stream_get_contents($handle) !== 'previous pid') $rows[] = 'changed bytes';
        }
    } finally { \fclose($handle); }
PHP);
    }

    /** Positive native PIDs keep decimal bytes without a newline and preserve caller ownership. */
    public function testNativePidsRetainPayloadReplacement(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
foreach ([1, 123, 123456, PHP_INT_MAX] as $pid) {
    $handle = \pmssTestingMemoryStreamCreate('previous longer pid');
    try {
        \fseek($handle, 5);
        if (operationObserve(__NAMESPACE__.'\\pmssLockHandleWritePid', [$handle]) !== [true, ['pid']]
            || !is_resource($handle) || ftell($handle) !== strlen((string) $pid)) $rows[] = 'write';
        \rewind($handle);
        if (stream_get_contents($handle) !== (string) $pid) $rows[] = 'bytes';
    } finally { \fclose($handle); }
}
PHP);
    }

    /** Early faults bypass pending boundaries; fresh acquisition retains caller-owned stream state. */
    public function testObservationThrowablesKeepIdentity(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
foreach ([null, static function ($path) { return observe(['callback', $path], $GLOBALS['lockResult'], 'callback'); }] as $acquire) {
    $key = $acquire === null ? 'acquire' : 'callback';
    $acquisition = $acquire === null ? ['acquire', '/fixture/lock', true] : ['callback', '/fixture/lock'];
    foreach (\pmssTestingPhaseFaults(['path', $key, 'busy'], 'lock fault', 'pending lock fault') as [$phase, $failure, $faults]) {
        $GLOBALS['lockResult'] = false; $GLOBALS['faults'] = $faults;
        $onBusy = static function ($message): void { observe(['busy', $message], null, 'busy'); };
        [$result, $caught, $events] = operationCaptureObserve(__NAMESPACE__.'\\pmssCronLockAcquire', ['fixture', $onBusy, $acquire]);
        $expected = [['path', 'pmss-fixture.lock']];
        if ($phase !== 'path') $expected[] = $acquisition;
        if ($phase === 'busy') $expected[] = ['busy', 'fixture already running; skipping'];
        if ([$result, $caught, $events] !== [null, $failure, $expected]) $rows[] = ['fault', $key, $phase];
        // A later call must transfer the same live stream without consuming bytes or invoking the armed skip callback.
        $GLOBALS['lockResult'] = \pmssTestingMemoryStreamCreate("lock\0bytes");
        $GLOBALS['faults'] = ['busy' => $failure];
        try {
            \fseek($GLOBALS['lockResult'], 4);
            [$handle, $events] = operationObserve(__NAMESPACE__.'\\pmssCronLockAcquire', ['fixture', $onBusy, $acquire]);
            if ($handle !== $GLOBALS['lockResult'] || !is_resource($handle) || ftell($handle) !== 4
                || $events !== [['path', 'pmss-fixture.lock'], $acquisition]) $rows[] = ['recovery', $key, $phase];
            \rewind($handle);
            if (stream_get_contents($handle) !== "lock\0bytes") $rows[] = ['bytes', $key, $phase];
        } finally { \fclose($GLOBALS['lockResult']); }
    }
}
PHP);
    }

    /** PID lookup faults must leave the existing payload and seek position intact. */
    public function testPidLookupThrowablesDoNotMutateTheStream(): void
    {
        $this->assertSame([[[null, true, ['pid']], [null, true, ['pid']]], true, 4, 'previous pid'],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['pid'] = 123; $handle = \pmssTestingMemoryStreamCreate('previous pid');
try {
    \fseek($handle, 4);
    $rows = operationFaultRows(['pid' => 'pid lookup fault'], __NAMESPACE__.'\\pmssLockHandleWritePid', [$handle]);
    $open = is_resource($handle); $position = ftell($handle); \rewind($handle);
    echo json_encode([$rows, $open, $position, stream_get_contents($handle)]);
} finally { \fclose($handle); }
PHP));
    }

    /** Execute scripts/lib/runtime/locks.php helpers with memory streams and intercepted acquisition. */
    private function fixture(): string
    {
        return $this->pmssObservationFunctionsFixture('RuntimeLockResultFixture',
            ['pmssCronLockAcquire', 'pmssLockHandleWritePid', 'pmssLockHandleWritePayload'],
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/processFailureFixture.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function pmssRuntimeLockPath($name) { return observe(['path', $name], '/fixture/lock', 'path'); }
function pmssLockFileAcquire($path, $nonBlocking) { return observe(['acquire', $path, $nonBlocking], $GLOBALS['lockResult'], 'acquire'); }
function getmypid() { return observe('pid', $GLOBALS['pid']); }
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            , ['observe', 'operationObserve', 'operationCaptureObserve', 'operationFaultRows']);
    }
}
