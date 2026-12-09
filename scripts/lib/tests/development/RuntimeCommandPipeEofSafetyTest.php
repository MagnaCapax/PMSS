<?php
/** Verify command-pipe EOF evidence before polling or accepting capture completion. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime/commandPipes.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class RuntimeCommandPipeEofSafetyTest extends TestCase
{
    /** Native EOF combinations retain capture behavior; every other type uses the existing failure path. */
    public function testEofEvidencePreservesBytesMirroringAndCallerOwnership(): void
    {
        $script = 'namespace CommandPipeEofFixture; require '
            .var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';require '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';require '
            .var_export($this->pmssRepoPath('scripts/lib/runtime/commandPipes.php'), true).';'.<<<'PHP'
function microtime($asFloat = false) { return 100.0; }
function feof($stream) {
    if ($GLOBALS['polls'] === 0) return false;
    if ($GLOBALS['polls'] === 2) return true;
    return $GLOBALS['eof'][array_search($stream, $GLOBALS['pipes'], true)];
}
function stream_select(&$read, &$write, &$except, $seconds, $microseconds) {
    if (++$GLOBALS['polls'] > 2) throw new \RuntimeException('unexpected extra poll');
    return count($read);
}
function fread($stream, $length) {
    $slot = array_search($stream, $GLOBALS['pipes'], true);
    $GLOBALS['reads'][] = [$slot, $length];
    return $GLOBALS['text'][$slot];
}
function fwrite($stream, $chunk) { $GLOBALS['mirroredError'] .= $chunk; return strlen($chunk); }
function fflush($stream) { return true; }
set_error_handler(static function ($severity, $message) { throw new \RuntimeException($message); });
PHP;
        $script .= \pmssTestingFunctionExport('pmssCommandOutputPipesDrain', 'CommandPipeEofFixture');
        $script .= <<<'PHP'
$observed = \pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    $failures = [];
    $values = array_merge([true, false, null, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN, '', '0', '1'],
        array_values($containers));
    foreach ($values as $value) foreach ([1, 2] as $slot) foreach ([false, true] as $other) {
        foreach ([0, 3] as $limit) foreach (['', 'stream failed'] as $diagnostic) foreach ([false, true] as $mirror) {
            foreach ([['', ''], ["out\0bytes\n", "err\0bytes\n"]] as $text) {
                $GLOBALS['text'] = [1 => $text[0], 2 => $text[1]];
                $GLOBALS['eof'] = [1 => $other, 2 => $other]; $GLOBALS['eof'][$slot] = $value;
                $GLOBALS['polls'] = 0; $GLOBALS['reads'] = []; $GLOBALS['mirroredError'] = '';
                $pipes = $GLOBALS['pipes'] = [1 => \pmssTestingMemoryStreamCreate(), 2 => \pmssTestingMemoryStreamCreate()];
                try {
                    // The first poll captures both streams. Only native false may request a second read.
                    $malformed = !is_bool($value);
                    $full = $GLOBALS['text']; $reads = [[1, 8192], [2, 8192]]; $polls = 1;
                    if (!$malformed) foreach ([1, 2] as $index) {
                        if ($GLOBALS['eof'][$index] === false) {
                            $full[$index] .= $GLOBALS['text'][$index]; $reads[] = [$index, 8192]; $polls = 2;
                        }
                    }
                    $stdout = $limit > 0 ? substr($full[1], -$limit) : $full[1];
                    $stderr = $limit > 0 ? substr($full[2], -$limit) : $full[2];
                    if ($malformed && $diagnostic !== '') $stderr .= ($stderr !== '' ? "\n" : '').$diagnostic;
                    [$result, $mirrored] = \pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssCommandOutputPipesDrain',
                        [$pipes, 10, 100.0, $limit, $mirror, $diagnostic]);
                    if ($result !== ['stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => false]
                        || $GLOBALS['polls'] !== $polls || $GLOBALS['reads'] !== $reads
                        || $mirrored !== ($mirror ? $full[1] : '')
                        || $GLOBALS['mirroredError'] !== ($mirror ? $full[2] : '')
                        || !is_resource($pipes[1]) || !is_resource($pipes[2]) || ftell($stream) !== 0) {
                        $failures[] = [gettype($value), $slot, $other, $limit, $diagnostic, $mirror, $text];
                    }
                } finally {
                    \pmssTestingStreamLeaksClose($pipes);
                }
            }
        }
    }
    return $failures;
});
echo json_encode($observed);
PHP;
        // The shared capture also proves no text conversion hooks or input-stream consumption ran.
        $this->assertSame([[], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }
}
