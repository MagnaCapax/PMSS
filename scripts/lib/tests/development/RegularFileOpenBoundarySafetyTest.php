<?php
/** Verify regular-file acquisition boundary results and early faults in both filesystem copies. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class RegularFileOpenBoundarySafetyTest extends CaseRowsTestCase
{
    public function testUnusableResultsCannotTransferOwnershipOrConsumeInputs(): void
    {
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame([[], true, 'stream-context', 0, true, 0],
                $this->pmssRunInlinePhpJson($this->fixture($prefix).<<<'PHP'
$values = \pmssTestingInvalidStreamValues($context, [null, false, true, 0, 1, -1,
    PHP_INT_MIN, PHP_INT_MAX, 0.0, 1.0, INF, -INF, NAN, '', '0', 'stream', [1]]);
$values[] = $text = \pmssTestingStringableValue('stream', new \Error('unexpected conversion'));
$values[] = $stream = \pmssTestingMemoryStreamCreate('unread');
$failures = [];
try {
    // Stat lookup accepts no stream; only the opener can transfer the final live-stream control.
    foreach ([['lstat', false], ['open', false], ['open', true]] as [$boundary, $supplied]) {
        foreach ($values as $index => $candidate) foreach (\pmssTestingFaults('pending acquisition fault', true) as $pending) {
            $accepted = $boundary === 'open' && $candidate === $stream;
            if ($accepted && $pending !== null) continue;
            $snapshot = ['mode' => 0100600, 'dev' => 7, 'ino' => 19];
            $GLOBALS['snapshot'] = $boundary === 'lstat' ? $candidate : $snapshot;
            $GLOBALS['openResult'] = $boundary === 'open' ? $candidate : $stream;
            // Refusal must stop before any later probe or cleanup can replace it with a fault.
            $later = $boundary === 'lstat' ? ['open', 'fstat', 'close'] : ['fstat', 'close'];
            $GLOBALS['faults'] = array_fill_keys($later, $pending);
            $metadata = ['stale' => true];
            [$result, $caught, $events] = operationCaptureObserve($opener, ['/fixture/state', $supplied ? $snapshot : null, &$metadata]);
            $expectedEvents = $supplied ? [] : [['cache', true, '/fixture/state'], ['lstat', '/fixture/state']];
            if ($boundary === 'open') $expectedEvents[] = ['open', '/fixture/state', 'rbn'];
            if ($accepted) $expectedEvents[] = 'fstat';
            if ($result !== ($accepted ? $stream : false) || $metadata !== ($accepted ? $snapshot : null)
                || $caught !== null || $events !== $expectedEvents) $failures[] = [$boundary, $supplied, $index, $pending];
            // Reuse the untouched caller stream to prove recovery after each unusable observation.
            $GLOBALS['faults'] = []; $GLOBALS['openResult'] = $stream;
            $snapshot = ['mode' => 0100600, 'dev' => 7, 'ino' => 19];
            $metadata = ['stale' => true];
            [$result, $caught, $events] = operationCaptureObserve($opener,
                ['/fixture/state', $supplied ? $snapshot : null, &$metadata]);
            $recoveryEvents = $supplied ? [] : [['cache', true, '/fixture/state'], ['lstat', '/fixture/state']];
            $recoveryEvents[] = ['open', '/fixture/state', 'rbn']; $recoveryEvents[] = 'fstat';
            if ($result !== $stream || $metadata !== $snapshot || $caught !== null || $events !== $recoveryEvents
                || !is_resource($stream) || \ftell($stream) !== 0) $failures[] = ['recovery', $boundary, $supplied, $index, $pending];
        }
    }
    // Neither malformed observations nor successful transfers consume or close caller-owned inputs.
    $live = is_resource($stream);
    $position = $live ? \ftell($stream) : null;
} finally {
    \pmssTestingStreamLeaksClose([$stream]);
}
echo json_encode([$failures, is_resource($context), get_resource_type($context), $text->calls, $live, $position]);
PHP), $prefix.' acquisition results');
        }
    }

    public function testEarlyProbeFaultsClearMetadataAndPreserveThrowableIdentity(): void
    {
        $cases = $expected = [];
        $steps = [['cache', true, '/fixture/state'], ['lstat', '/fixture/state'], ['open', '/fixture/state', 'rbn']];
        foreach (['cache', 'lstat', 'open'] as $index => $phase) {
            foreach ([false, true] as $supplied) {
                // Supplied snapshots bypass cache/stat lookup but still require a nonblocking open.
                if ($supplied && $phase !== 'open') continue;
                foreach (['RuntimeException', 'Error'] as $kind) foreach ([null, 'RuntimeException', 'Error'] as $pending) {
                    $cases[] = [$phase, $supplied, $kind, $pending];
                    $expected[] = [null, null, true, $supplied ? [$steps[2]] : array_slice($steps, 0, $index + 1), true, 0];
                    $expected[] = [true, ['mode' => 0100600, 'dev' => 7, 'ino' => 19], true,
                        array_merge($supplied ? [$steps[2]] : $steps, ['fstat']), true, 0];
                }
            }
        }
        foreach (['pmss', 'pmssSupportLocal'] as $prefix) {
            $this->assertSame($expected, $this->pmssRunCaseRowsFixture($this->fixture($prefix), $cases, <<<'PHP'
    [$phase, $supplied, $kind, $pending] = $case;
    $GLOBALS['snapshot'] = ['mode' => 0100600, 'dev' => 7, 'ino' => 19];
    $stream = $GLOBALS['openResult'] = \pmssTestingMemoryStreamCreate("raw\0bytes\n");
    $fault = new $kind('acquisition fault');
    $phases = ['cache', 'lstat', 'open', 'fstat', 'close'];
    $GLOBALS['faults'] = [$phase => $fault] + array_fill_keys(array_slice($phases, array_search($phase, $phases, true) + 1),
        $pending === null ? null : new $pending('pending acquisition fault'));
    $metadata = ['stale' => true];
    [$result, $caught, $events] = operationCaptureObserve($opener, ['/fixture/state', $supplied ? $GLOBALS['snapshot'] : null, &$metadata]);
    // No failed acquisition may publish old metadata, verify an inode, close input resources or retry.
    $rows[] = [$result, $metadata, $caught === $fault, $events, is_resource($stream), is_resource($stream) ? \ftell($stream) : null];
    $GLOBALS['faults'] = []; $metadata = ['stale' => true];
    [$result, $caught, $events] = operationCaptureObserve($opener,
        ['/fixture/state', $supplied ? $GLOBALS['snapshot'] : null, &$metadata]);
    $rows[] = [$result === $stream, $metadata, $caught === null, $events, is_resource($stream), is_resource($stream) ? \ftell($stream) : null];
    \pmssTestingStreamLeaksClose([$stream]);
PHP), $prefix.' acquisition faults');
        }
    }

    /** Intercept all filesystem boundaries; the real inode matcher runs on private memory streams. */
    private function fixture(string $prefix): string
    {
        return $this->pmssInputObservationFixture('RegularFileOpenBoundaryFixture', $prefix === 'pmss'
            ? 'scripts/lib/runtime/filesystem.php' : 'etc/skel/bin/pmssSupport/localFilesystem.php',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
$GLOBALS['openResult'] = false;
function clearstatcache($clear, $path) { observe(['cache', $clear, $path], null, 'cache'); }
function lstat($path) { return observe(['lstat', $path], $GLOBALS['snapshot'], 'lstat'); }
function fopen($path, $mode) { return observe(['open', $path, $mode], $GLOBALS['openResult'], 'open'); }
function fstat($handle) { return observe('fstat', $GLOBALS['snapshot']); }
function fclose($handle) { return releaseThenObserve('close', $handle, true); }
PHP, ['observe', 'operationCaptureObserve', 'releaseThenObserve'], $prefix === 'pmss' ? ['filesystemStream.php'] : [])
            .'$opener = '.var_export('RegularFileOpenBoundaryFixture\\'.$prefix.'RegularFileOpenVerified', true).';';
    }
}
