<?php
/** Verify command-pipe observation types before reads, concatenation or mirroring. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime/commandPipes.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeCommandPipeObservationSafetyTest extends TestCase
{
    public function testMalformedObservationsRetainCapturedBytesAndCallerOwnership(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('CommandPipeObservationFixture', ['observe'])
            .'require '.var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';'
            .'require '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'
            .'require '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'.<<<'PHP'
function microtime($asFloat = false) { return 100.0; }
function feof($stream) { return false; }
function stream_select(&$read, &$write, &$except, $seconds, $microseconds) {
    $phase = ++$GLOBALS['phase'];
    if ($phase > 3) throw new \RuntimeException('unexpected extra poll');
    $slot = $phase < 3 ? $phase : $GLOBALS['slot'];
    $read = [$GLOBALS['pipes'][$slot]];
    return observe('select', $phase === 3 && $GLOBALS['field'] === 'ready' ? $GLOBALS['value'] : 1);
}
function fread($stream, $length) {
    $slot = array_search($stream, $GLOBALS['pipes'], true);
    return observe(['read', $slot, $length], $GLOBALS['phase'] < 3
        ? $GLOBALS['text'][$slot] : $GLOBALS['value'], 'read');
}
function fwrite($stream, $chunk) { $GLOBALS['mirroredError'] .= $chunk; return strlen($chunk); }
function fflush($stream) { return true; }
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        $script .= \pmssTestingFunctionExport('pmssCommandOutputPipesDrain', 'CommandPipeObservationFixture');
        $script .= <<<'PHP'
$GLOBALS['text'] = [1 => "out\0bytes\n", 2 => "err\0bytes\n"];
$observed = \pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    $failures = []; $count = 0;
    foreach ([
        'ready' => array_merge([null, false, true, -1, 2, PHP_INT_MAX, 0.0, 1.0, INF, NAN, '', '0', '1'], $containers),
        'chunk' => array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN,
            str_repeat('x', 8193), str_repeat("\0", 16384)], $containers),
    ] as $field => $inputs) foreach ($inputs as $value) {
        foreach ([1, 2] as $slot) foreach ([0, 3] as $limit) foreach (['', 'stream failed'] as $diagnostic) {
            foreach ([false, true] as $mirror) {
                $GLOBALS['field'] = $field; $GLOBALS['value'] = $value; $GLOBALS['slot'] = $slot;
                $GLOBALS['phase'] = 0; $GLOBALS['mirroredError'] = '';
                $pipes = $GLOBALS['pipes'] = [1 => \pmssTestingMemoryStreamCreate(), 2 => \pmssTestingMemoryStreamCreate()];
                try {
                    // Expect complete prefix bytes independently of the polling implementation.
                    $stdout = $limit > 0 ? substr($GLOBALS['text'][1], -$limit) : $GLOBALS['text'][1];
                    $stderr = $limit > 0 ? substr($GLOBALS['text'][2], -$limit) : $GLOBALS['text'][2];
                    if ($diagnostic !== '') $stderr .= "\n".$diagnostic;
                    $events = ['select', ['read', 1, 8192], 'select', ['read', 2, 8192], 'select'];
                    if ($field === 'chunk') $events[] = ['read', $slot, 8192];
                    [$actual, $mirrored] = \pmssTestingStdoutCapture('PMSS\\Testing\\ProcessFixture\\operationObserve',
                        [__NAMESPACE__.'\\pmssCommandOutputPipesDrain', [$pipes, 10, 100.0, $limit, $mirror, $diagnostic]]);
                    $expected = [['stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => false], $events];
                    if ($actual !== $expected || $mirrored !== ($mirror ? $GLOBALS['text'][1] : '')
                        || $GLOBALS['mirroredError'] !== ($mirror ? $GLOBALS['text'][2] : '')
                        || !is_resource($pipes[1]) || !is_resource($pipes[2]) || ftell($stream) !== 0) {
                        $failures[] = [$field, gettype($value), $slot, $limit, $diagnostic, $mirror];
                    }
                    ++$count;
                } finally {
                    \pmssTestingStreamLeaksClose($pipes);
                }
            }
        }
    }
    return [$count, $failures];
});
echo json_encode($observed);
PHP;
        // The shared capture also proves no conversion hooks or input-stream consumption ran.
        $this->assertSame([[688, []], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    /** Native reads through the requested byte limit retain binary bytes, tails and mirror sinks. */
    public function testReadSizeBoundaryPreservesValidCapture(): void
    {
        $script = 'namespace CommandPipeReadSizeFixture; require '
            .var_export($this->pmssRepoPath('scripts/lib/runtime/commandPipes.php'), true).';require '
            .var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'.<<<'PHP'
function feof($stream) { return $GLOBALS['reads'] !== []; }
function stream_select(&$read, &$write, &$except, $seconds, $microseconds) {
    ++$GLOBALS['polls'];
    $read = [$GLOBALS['pipes'][$GLOBALS['slot']]];
    return 1;
}
function fread($stream, $length) {
    $GLOBALS['reads'][] = [array_search($stream, $GLOBALS['pipes'], true), $length];
    return $GLOBALS['chunk'];
}
function fwrite($stream, $chunk) { $GLOBALS['mirroredError'] .= $chunk; return strlen($chunk); }
function fflush($stream) { return true; }
PHP;
        $script .= \pmssTestingFunctionExport('pmssCommandOutputPipesDrain', 'CommandPipeReadSizeFixture');
        $script .= <<<'PHP'
$failures = []; $count = 0;
foreach ([0, 1, 8191, 8192] as $size) foreach ([1, 2] as $slot)
foreach ([0, 3] as $limit) foreach ([false, true] as $mirror) {
    $GLOBALS['chunk'] = $chunk = substr(str_repeat("x\0", 4096), 0, $size);
    $GLOBALS['slot'] = $slot; $GLOBALS['reads'] = []; $GLOBALS['polls'] = 0; $GLOBALS['mirroredError'] = '';
    $pipes = $GLOBALS['pipes'] = [1 => \pmssTestingMemoryStreamCreate(), 2 => \pmssTestingMemoryStreamCreate()];
    try {
        [$actual, $mirrored] = \pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssCommandOutputPipesDrain',
            [$pipes, 0, 100.0, $limit, $mirror, 'stream failed']);
        $tail = $limit > 0 ? substr($chunk, -$limit) : $chunk;
        $expected = ['stdout' => $slot === 1 ? $tail : '', 'stderr' => $slot === 2 ? $tail : '', 'timed_out' => false];
        if ($actual !== $expected || $GLOBALS['reads'] !== [[$slot, 8192]] || $GLOBALS['polls'] !== 1
            || $mirrored !== ($mirror && $slot === 1 ? $chunk : '')
            || $GLOBALS['mirroredError'] !== ($mirror && $slot === 2 ? $chunk : '')
            || !is_resource($pipes[1]) || !is_resource($pipes[2])) $failures[] = [$size, $slot, $limit, $mirror];
        ++$count;
    } finally { \pmssTestingStreamLeaksClose($pipes); }
}
echo json_encode([$count, $failures]);
PHP;
        $this->assertSame([32, []], $this->pmssRunInlinePhpJson($script));
    }
}
