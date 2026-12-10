<?php
/** Verify selection integrity in scripts/lib/runtime/commandPipes.php using memory-only observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime/commandPipes.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class RuntimeCommandPipeSelectionSafetyTest extends TestCase
{
    /** Refuse inconsistent counts and foreign, duplicated or retired streams before consuming any selection. */
    public function testSelectionEvidencePreservesCaptureAndCallerOwnership(): void
    {
        $script = 'namespace CommandPipeSelectionFixture; require '
            .var_export($this->pmssRepoPath('scripts/lib/runtime/commandPipes.php'), true).';require '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';require '
            .var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';require '
            .var_export($this->pmssRepoPath('scripts/lib/testing/processFixture.php'), true).';'.<<<'PHP'
function microtime($asFloat = false) { return 100.0; }
function feof($stream) {
    $slot = array_search($stream, $GLOBALS['pipes'], true);
    return $GLOBALS['phase'] >= 3 || ($GLOBALS['phase'] === 2 && $slot === $GLOBALS['retired']);
}
function stream_select(&$read, &$write, &$except, $seconds, $microseconds) {
    if (++$GLOBALS['phase'] > 3) throw new \RuntimeException('unexpected extra poll');
    if ($GLOBALS['phase'] < 3) {
        $read = [$GLOBALS['pipes'][$GLOBALS['phase']]];
        return 1;
    }
    $read = $GLOBALS['selection'];
    return $GLOBALS['ready'];
}
function fread($stream, $length) {
    $slot = array_search($stream, $GLOBALS['pipes'], true);
    if ($slot === false) throw new \RuntimeException('unexpected stream read');
    $GLOBALS['reads'][] = $slot;
    return $GLOBALS['phase'] < 3 ? $GLOBALS['prefix'][$slot] : $GLOBALS['suffix'][$slot];
}
function fwrite($stream, $chunk) { $GLOBALS['mirroredError'] .= $chunk; return strlen($chunk); }
function fflush($stream) { return true; }
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        $script .= \pmssTestingFunctionExport('pmssCommandOutputPipesDrain', 'CommandPipeSelectionFixture');
        $script .= <<<'PHP'
$observed = \pmssTestingTextContainerCapture('1', static function ($containers, $unread) {
    $pipes = $GLOBALS['pipes'] = [1 => \pmssTestingMemoryStreamCreate(), 2 => \pmssTestingMemoryStreamCreate()];
    $foreign = \pmssTestingMemoryStreamCreate('foreign bytes');
    $GLOBALS['prefix'] = [1 => "out\0bytes\n", 2 => "err\0bytes\n"];
    $GLOBALS['suffix'] = [1 => '+out', 2 => '+err'];
    // The third entry is the independent expected read order, or null for refusal.
    $cases = [[0, [], [], 0], [1, [$pipes[1]], [1], 0], [1, [$pipes[2]], [2], 0],
        [2, [9 => $pipes[2], 4 => $pipes[1]], [2, 1], 0],
        [1, [$pipes[2]], [2], 1], [1, [$pipes[1]], [1], 2],
        [0, [$pipes[1]], null, 0], [1, [], null, 0], [1, array_values($pipes), [1, 2], 0],
        [2, [$pipes[1]], null, 0], [2, [$pipes[1], $pipes[1]], null, 0],
        [2, [$pipes[2], $pipes[2]], null, 0], [2, [$pipes[1], $foreign], null, 0],
        [2, [$foreign, $pipes[2]], null, 0], [3, [$pipes[1], $pipes[2], $foreign], null, 0],
        [1, [$pipes[1]], null, 1], [1, [$pipes[2]], null, 2]];
    $invalid = array_merge([null, false, true, 0, 1, 1.0, '', '1', $foreign], array_values($containers));
    foreach ($invalid as $value) {
        $cases[] = [1, [$value], null, 0];
        $cases[] = [0, $value, $value === [] ? [] : null, 0];
    }
    $failures = [];
    try {
        foreach ($cases as $index => [$ready, $selection, $accepted, $retired])
        foreach ([0, 3] as $limit) foreach (['', 'stream failed'] as $diagnostic) foreach ([false, true] as $mirror) {
            $GLOBALS['ready'] = $ready; $GLOBALS['selection'] = $selection; $GLOBALS['retired'] = $retired;
            $GLOBALS['phase'] = 0; $GLOBALS['reads'] = []; $GLOBALS['mirroredError'] = '';
            $text = $GLOBALS['prefix']; $reads = [1, 2];
            foreach ($accepted ?? [] as $slot) { $text[$slot] .= $GLOBALS['suffix'][$slot]; $reads[] = $slot; }
            $expected = ['stdout' => $limit > 0 ? substr($text[1], -$limit) : $text[1],
                'stderr' => $limit > 0 ? substr($text[2], -$limit) : $text[2], 'timed_out' => false];
            if ($accepted === null && $diagnostic !== '') $expected['stderr'] .= "\n".$diagnostic;
            [$actual, $mirrored] = \pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssCommandOutputPipesDrain',
                [$pipes, 10, 100.0, $limit, $mirror, $diagnostic]);
            if ($actual !== $expected || $GLOBALS['reads'] !== $reads || $GLOBALS['phase'] !== 3
                || $mirrored !== ($mirror ? $text[1] : '') || $GLOBALS['mirroredError'] !== ($mirror ? $text[2] : '')
                || !is_resource($pipes[1]) || !is_resource($pipes[2]) || ftell($foreign) !== 0 || ftell($unread) !== 0) {
                $failures[] = [$index, $limit, $diagnostic, $mirror];
            }
        }
    } finally {
        \pmssTestingStreamLeaksClose(array_merge($pipes, [$foreign]));
    }
    return $failures;
});
echo json_encode($observed);
PHP;
        $this->assertSame([[], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    /** Input aliases remain valid occurrences; the guard rejects only copies added by selection. */
    public function testAliasedInputChannelsRetainTheirReadAndOwnershipContract(): void
    {
        $script = 'namespace CommandPipeAliasFixture; require '
            .var_export($this->pmssRepoPath('scripts/lib/runtime/commandPipes.php'), true).';'.<<<'PHP'
function microtime($asFloat = false) { return 100.0; }
function feof($stream) { return $GLOBALS['reads'] >= 2; }
function stream_select(&$read, &$write, &$except, $seconds, $microseconds) {
    ++$GLOBALS['polls'];
    return $GLOBALS['ready'];
}
function fread($stream, $length) { return ++$GLOBALS['reads'] === 1 ? "shared\0bytes" : ''; }
PHP;
        $script .= \pmssTestingFunctionExport('pmssCommandOutputPipesDrain', 'CommandPipeAliasFixture');
        $script .= <<<'PHP'
$rows = [];
foreach ([1, 2] as $ready) {
    $reads = $polls = 0;
    $stream = \fopen('php://memory', 'w+');
    try {
        $result = pmssCommandOutputPipesDrain([1 => $stream, 2 => $stream], 10, 100.0);
        $rows[] = [$result, $reads, $polls, is_resource($stream), ftell($stream)];
    } finally { \fclose($stream); }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 2, [['stdout' => "shared\0bytes", 'stderr' => '', 'timed_out' => false], 2, 1, true, 0]),
            $this->pmssRunInlinePhpJson($script));
    }
}
