<?php
/** Verify scripts/lib/runtime/locks.php payload lifetime gates using intercepted memory-stream operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime.php';
require_once __DIR__.'/../../testing/processFixture.php';

final class RuntimeLockPayloadLifetimeSafetyTest extends TestCase
{
    /** A successful callback cannot authorize another stage after retiring the borrowed stream. */
    public function testRetiredStreamsStopBeforeLaterIoOrSuccess(): void
    {
        $this->assertLifetimes([null]);
    }

    /** Retirement followed by a throwable preserves the original object without later I/O. */
    public function testRetirementFaultsPropagateUnchanged(): void
    {
        $this->assertLifetimes([\RuntimeException::class, \Error::class]);
    }

    private function assertLifetimes(array $types): void
    {
        $payloads = ['', '0', 'fresh', "binary\0bytes", "line1\r\nline2\n"];
        $script = $this->fixture().'[$payloads, $types] = '.var_export([$payloads, $types], true).';'.<<<'PHP'
$rows = [];
foreach ($payloads as $payload) foreach ($types as $type) {
    foreach (['rewind', 'truncate', 'write', 'flush', 'none'] as $phase) {
        $handle = \pmssTestingMemoryStreamCreate('previous state');
        \fseek($handle, 5);
        $GLOBALS['events'] = []; $GLOBALS['phase'] = $phase; $GLOBALS['bytes'] = null;
        $GLOBALS['failure'] = $type === null || $phase === 'none' ? null : new $type($phase);
        try {
            [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssLockHandleWritePayload', [$handle, $payload]);
            $open = is_resource($handle);
            if ($open) { \rewind($handle); $GLOBALS['bytes'] = \stream_get_contents($handle); }
            $rows[] = [$result, $caught === $GLOBALS['failure'], $open, $GLOBALS['events'], $GLOBALS['bytes']];
        } finally {
            // Only the fixture retires borrowed handles; native success leaves cleanup to the caller.
            if (is_resource($handle)) \fclose($handle);
        }
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($payloads as $payload) foreach ($types as $type) {
            foreach (['rewind', 'truncate', 'write', 'flush', 'none'] as $index => $phase) {
                $events = array_slice(['rewind', 'truncate', 'write', 'flush'], 0, $index + 1);
                if ($phase !== 'none') $events[] = 'close';
                $expected[] = [$phase === 'none' ? true : ($type === null ? false : null),
                    true, $phase === 'none', $events, $index === 0 ? 'previous state' : ($index === 1 ? '' : $payload)];
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Export only the payload writer and its handle predicate; no filesystem paths or real locks are used. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('LockPayloadLifetimeFixture', ['warningsThrow']).<<<'PHP'
function retire($phase, $handle, $result) {
    $GLOBALS['events'][] = $phase;
    if ($GLOBALS['phase'] === $phase) {
        \rewind($handle);
        $GLOBALS['bytes'] = \stream_get_contents($handle);
        \pmssTestingMemoryStreamClose($handle, $GLOBALS['events'], $GLOBALS['failure'], true, 'close');
    }
    return $result;
}
// Native operations expose any closed stream that escapes the runtime's stage guard.
function rewind($handle) { return retire('rewind', $handle, \rewind($handle)); }
function ftruncate($handle, $length) { return retire('truncate', $handle, \ftruncate($handle, $length)); }
function fwrite($handle, $payload) { return retire('write', $handle, \fwrite($handle, $payload)); }
function fflush($handle) { return retire('flush', $handle, \fflush($handle)); }
warningsThrow();
PHP;
        return $script.\pmssTestingFunctionExports(['pmssStreamHandleIsOpen', 'pmssLockHandleWritePayload'],
            'LockPayloadLifetimeFixture');
    }
}
