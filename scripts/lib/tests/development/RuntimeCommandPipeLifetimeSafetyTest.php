<?php
/** Verify borrowed command-pipe lifetime boundaries with memory streams and intercepted polling. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../runtime/commandPipes.php';
require_once __DIR__.'/../../testing/inputFixture.php';

final class RuntimeCommandPipeLifetimeSafetyTest extends TestCase
{
    /** Export scripts/lib/runtime/commandPipes.php's drainer beside deterministic stream callbacks. */
    private function fixture(): string
    {
        $script = 'namespace CommandPipeLifetimeFixture; require_once '
            .var_export($this->pmssRepoPath('scripts/lib/runtime/commandPipes.php'), true).';require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/processFixture.php'), true).';'.<<<'PHP'
function closeAt($phase, $slot) {
    [$selected, $trigger, $target] = $GLOBALS['case'];
    $poll = in_array($phase, ['eof', 'retired'], true) ? 1 : 2;
    if ($selected === $phase && $trigger === $slot && $GLOBALS['polls'] === $poll) {
        \fclose($GLOBALS['pipes'][$target]);
    }
}
function feof($stream) {
    // Native operations expose any closed stream that escapes the runtime guard.
    \feof($stream);
    $slot = array_search($stream, $GLOBALS['pipes'], true);
    closeAt('eof', $slot);
    closeAt('complete', $slot);
    closeAt('retired', $slot);
    return $GLOBALS['polls'] >= 2
        || ($GLOBALS['polls'] === 1 && $slot === ($GLOBALS['case'][5] ?? null));
}
function stream_select(&$read, &$write, &$except, $seconds, $microseconds) {
    foreach ($read as $stream) if (!\is_resource($stream)) throw new \RuntimeException('closed polling stream');
    if (++$GLOBALS['polls'] > 2) throw new \RuntimeException('unexpected extra poll');
    closeAt('select', 0);
    closeAt('idle', 0);
    closeAt('unselected', 0);
    closeAt('unwatched', 0);
    if (in_array($GLOBALS['case'][0], ['unselected', 'unwatched'], true) && $GLOBALS['polls'] === 2) {
        $read = [$GLOBALS['pipes'][3 - $GLOBALS['case'][2]]];
    }
    if ($GLOBALS['case'][0] === 'idle' && $GLOBALS['polls'] === 2) { $read = []; return 0; }
    return count($read);
}
function fread($stream, $length) {
    \fread($stream, 1);
    $slot = array_search($stream, $GLOBALS['pipes'], true);
    $GLOBALS['reads'][] = $slot;
    closeAt('read', $slot);
    return $GLOBALS['polls'] === 1 ? $GLOBALS['prefix'][$slot] : $GLOBALS['suffix'][$slot];
}
function fwrite($stream, $chunk) { $GLOBALS['mirroredError'] .= $chunk; return strlen($chunk); }
function fflush($stream) { return true; }
function microtime($asFloat = false) {
    // Let retirement coincide with an expired deadline without sleeping or launching a child.
    return $GLOBALS['expired'] && (!\is_resource($GLOBALS['pipes'][1]) || !\is_resource($GLOBALS['pipes'][2]))
        ? 111.0 : 100.0;
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.\pmssTestingFunctionExport('pmssCommandOutputPipesDrain', 'CommandPipeLifetimeFixture');
    }

    public function testClosedChannelsUseStreamFailureWithoutLosingCapturedBytesOrOtherStreams(): void
    {
        $script = $this->fixture().<<<'PHP'
// Each case declares accepted second-poll reads, poll count and optional completed channel.
$cases = [
    ['eof', 1, 1, [], 1], ['eof', 1, 2, [], 1],
    ['eof', 2, 1, [], 1], ['eof', 2, 2, [], 1],
    ['select', 0, 1, [], 2], ['select', 0, 2, [], 2],
    // Polling must not consume the survivor after retiring a channel absent from the returned selection.
    ['unselected', 0, 1, [], 2], ['unselected', 0, 2, [], 2],
    ['unwatched', 0, 1, [], 2, 1], ['unwatched', 0, 2, [], 2, 2],
    ['idle', 0, 1, [], 2], ['idle', 0, 2, [], 2],
    ['idle', 0, 1, [], 2, 1], ['idle', 0, 2, [], 2, 2],
    ['read', 1, 1, [1, 2], 2], ['read', 1, 2, [1], 2],
    ['read', 2, 1, [1, 2], 2], ['read', 2, 2, [1, 2], 2],
    // Completion must not hide retired handles, even when the other channel remains readable.
    ['complete', 1, 1, [1, 2], 2], ['complete', 1, 2, [1, 2], 2],
    ['complete', 2, 1, [1, 2], 2], ['complete', 2, 2, [1, 2], 2],
    ['retired', 1, 1, [], 1, 1], ['retired', 1, 2, [], 1, 1],
    ['retired', 2, 1, [], 1, 1], ['retired', 2, 2, [], 1, 1],
    ['retired', 1, 1, [], 1, 2], ['retired', 1, 2, [], 1, 2],
    ['retired', 2, 1, [], 1, 2], ['retired', 2, 2, [], 1, 2],
    ['none', 0, 0, [1, 2], 2],
    ['none', 0, 0, [2], 2, 1], ['none', 0, 0, [1], 2, 2],
];
$GLOBALS['prefix'] = [1 => "out\0bytes\n", 2 => "err\0bytes\n"];
$failures = [];
foreach ([[1 => '+out', 2 => '+err'], [1 => '', 2 => '']] as $suffix) foreach ([false, true] as $expired) {
foreach ($cases as $case) foreach ([0, 3] as $limit) foreach (['', 'stream failed'] as $diagnostic) {
    foreach ([false, true] as $mirror) foreach ([0, 10] as $timeout) {
        $GLOBALS['suffix'] = $suffix; $GLOBALS['expired'] = $expired;
        $GLOBALS['case'] = $case; $GLOBALS['polls'] = 0;
        $GLOBALS['reads'] = []; $GLOBALS['mirroredError'] = '';
        $pipes = $GLOBALS['pipes'] = [1 => \pmssTestingMemoryStreamCreate(), 2 => \pmssTestingMemoryStreamCreate()];
        try {
            $text = $GLOBALS['prefix'];
            foreach ($case[3] as $slot) $text[$slot] .= $GLOBALS['suffix'][$slot];
            $expected = ['stdout' => $limit > 0 ? substr($text[1], -$limit) : $text[1],
                'stderr' => $limit > 0 ? substr($text[2], -$limit) : $text[2], 'timed_out' => false];
            if ($case[0] !== 'none' && $diagnostic !== '') $expected['stderr'] .= "\n".$diagnostic;
            [$result, $mirrored] = \pmssTestingStdoutCapture(__NAMESPACE__.'\\pmssCommandOutputPipesDrain',
                [$pipes, $timeout, 100.0, $limit, $mirror, $diagnostic]);
            if ($result !== $expected || $GLOBALS['polls'] !== $case[4]
                || $GLOBALS['reads'] !== array_merge([1, 2], $case[3])
                || $mirrored !== ($mirror ? $text[1] : '')
                || $GLOBALS['mirroredError'] !== ($mirror ? $text[2] : '')
                || is_resource($pipes[1]) !== ($case[2] !== 1)
                || is_resource($pipes[2]) !== ($case[2] !== 2)) {
                $failures[] = [$case, $limit, $diagnostic, $mirror, $timeout, $suffix, $expired];
            }
        } finally {
            // Only the fixture retires borrowed survivors; the runtime owns neither pipe.
            \pmssTestingStreamLeaksClose($pipes);
        }
    }
}
}
echo json_encode($failures);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }
}
