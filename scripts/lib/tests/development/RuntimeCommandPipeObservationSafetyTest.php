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
        $script = \PMSS\Testing\ProcessFixture\source('CommandPipeObservationFixture', ['observe', 'operationObserve'])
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
    $values = [
        'ready' => array_merge([null, false, true, -1, 2, PHP_INT_MAX, 0.0, 1.0, INF, NAN, '', '0', '1'], array_values($containers)),
        'chunk' => array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN], array_values($containers)),
    ];
    foreach ($values as $field => $inputs) foreach ($inputs as $value) {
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
                    [$actual, $mirrored] = \pmssTestingStdoutCapture(static function () use ($pipes, $limit, $mirror, $diagnostic) {
                        return operationObserve(__NAMESPACE__.'\\pmssCommandOutputPipesDrain', [$pipes, 10, 100.0, $limit, $mirror, $diagnostic]);
                    });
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
        $this->assertSame([[656, []], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }
}
