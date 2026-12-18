<?php
/** Verify lock acquisition results and PID evidence before transfer or payload mutation. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../runtime.php';

final class RuntimeLockResultSafetyTest extends FunctionObservationTestCase
{
    /** Invalid acquisition results must reach the existing skip callback without conversion. */
    public function testMalformedAcquisitionsUseSkipPolicyAndLeaveResourcesUntouched(): void
    {
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('held', static function ($containers, $stream) {
    $failures = []; $context = \stream_context_create();
    $values = array_merge([false, null, true, 0, 1, -1, 0.0, 1.0, INF, NAN, '', 'held', $context], $containers);
    $skip = new \RuntimeException('skip');
    $onBusy = static function ($message) use ($skip): void { observe(['busy', $message], null, 'busy'); throw $skip; };
    foreach ($values as $index => $value) {
        // A live stream is the valid case below; every other container must be refused.
        if ($value === $stream) continue;
        $GLOBALS['lockResult'] = $value;
        foreach ([null, static function ($path) { return observe(['callback', $path], $GLOBALS['lockResult'], 'callback'); }] as $acquire) {
            [[$result, $caught], $events] = operationObserve('pmssTestingOperationCapture',
                [__NAMESPACE__.'\\pmssCronLockAcquire', ['fixture', $onBusy, $acquire]]);
            $expected = [['path', 'pmss-fixture.lock'], $acquire === null
                ? ['acquire', '/fixture/lock', true] : ['callback', '/fixture/lock'],
                ['busy', 'fixture already running; skipping']];
            if ($result !== null || $caught !== $skip || $events !== $expected) $failures[] = $index;
        }
    }
    if (!is_resource($context)) $failures[] = 'closed context';
    return [$failures, ftell($stream)];
}));
PHP));
    }

    /** Valid acquired streams transfer unchanged, without invoking skip handling or closing. */
    public function testLiveStreamsRetainIdentityContentsAndOwnership(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = []; $GLOBALS['lockResult'] = \pmssTestingMemoryStreamCreate('previous pid');
try {
    foreach ([null, static function ($path) { return observe(['callback', $path], $GLOBALS['lockResult'], 'callback'); }] as $acquire) {
        [$handle, $events] = operationObserve(__NAMESPACE__.'\\pmssCronLockAcquire', ['fixture',
            static function (): void { throw new \Error('unexpected skip'); }, $acquire]);
        if ($handle !== $GLOBALS['lockResult'] || !is_resource($handle) || ftell($handle) !== 0
            || stream_get_contents($handle) !== 'previous pid' || $events !== [['path', 'pmss-fixture.lock'],
                $acquire === null ? ['acquire', '/fixture/lock', true] : ['callback', '/fixture/lock']]) $failures[] = 'transfer';
        \rewind($handle);
    }
} finally { \fclose($GLOBALS['lockResult']); }
echo json_encode($failures);
PHP));
    }

    /** Failed or malformed PID lookup must preserve both bytes and the caller's current offset. */
    public function testInvalidPidEvidenceDoesNotEnterPayloadWriter(): void
    {
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('123', static function ($containers, $stream) {
    $handle = \pmssTestingMemoryStreamCreate('previous pid'); $failures = [];
    try {
        foreach (array_merge([false, null, true, 0, -1, 0.0, 1.0, INF, NAN, '', '123'], $containers) as $index => $pid) {
            $GLOBALS['pid'] = $pid; \fseek($handle, 4);
            if (operationObserve(__NAMESPACE__.'\\pmssLockHandleWritePid', [$handle]) !== [false, ['pid']]
                || !is_resource($handle) || ftell($handle) !== 4) $failures[] = $index;
            \rewind($handle);
            if (stream_get_contents($handle) !== 'previous pid') $failures[] = 'changed bytes';
        }
    } finally { \fclose($handle); }
    return [$failures, ftell($stream)];
}));
PHP));
    }

    /** Positive native PIDs keep decimal bytes without a newline and preserve caller ownership. */
    public function testNativePidsRetainPayloadReplacement(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$failures = [];
foreach ([1, 123, 123456, PHP_INT_MAX] as $pid) {
    $GLOBALS['pid'] = $pid; $handle = \pmssTestingMemoryStreamCreate('previous longer pid');
    try {
        \fseek($handle, 5);
        if (operationObserve(__NAMESPACE__.'\\pmssLockHandleWritePid', [$handle]) !== [true, ['pid']]
            || !is_resource($handle) || ftell($handle) !== strlen((string) $pid)) $failures[] = 'write';
        \rewind($handle);
        if (stream_get_contents($handle) !== (string) $pid) $failures[] = 'bytes';
    } finally { \fclose($handle); }
}
echo json_encode($failures);
PHP));
    }

    /** Observation failures propagate unchanged before skip callbacks or payload mutation. */
    public function testObservationThrowablesKeepIdentity(): void
    {
        $this->assertSame([[null, true, [['path', 'pmss-fixture.lock'], ['acquire', '/fixture/lock', true]]],
            [null, true, [['path', 'pmss-fixture.lock'], ['acquire', '/fixture/lock', true]]]],
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$GLOBALS['lockResult'] = false;
echo json_encode(operationFaultRows(['acquire' => 'acquisition fault'],
    __NAMESPACE__.'\\pmssCronLockAcquire', ['fixture']));
PHP));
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
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function pmssRuntimeLockPath($name) { return observe(['path', $name], '/fixture/lock', 'path'); }
function pmssLockFileAcquire($path, $nonBlocking) { return observe(['acquire', $path, $nonBlocking], $GLOBALS['lockResult'], 'acquire'); }
function getmypid() { return observe('pid', $GLOBALS['pid']); }
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            , ['observe', 'operationObserve', 'operationFaultRows']);
    }
}
