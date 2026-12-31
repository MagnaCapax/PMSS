<?php
/** Verify command-pipe refusals stop before pending faults and preserve borrowed streams. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/RuntimeCommandPipeTestCase.php';
require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';

class RuntimeCommandPipeRefusalSafetyTest extends RuntimeCommandPipeTestCase
{
    use TextContainerEvidenceTestTrait;

    /** Pair every refused boundary and primary throwable with faults at each later reachable boundary. */
    public function testRefusalsAndFirstFaultsSkipPendingFaultsAndAllowFreshCapture(): void
    {
        $this->pmssAssertObservationEvidence($this->fixture(), <<<'PHP'
$cases = [['eof1', null, false], ['eof2', 0, false], ['select', false, false],
    ['select', 2, true], ['read1', false, false], ['read2', str_repeat("\0", 8193), false], ['clock', INF, false]];
$prefix = [1 => "out\0bytes\n", 2 => "err\0bytes\n"];
$suffix = [1 => '+out', 2 => '+err'];
foreach ([0, 10] as $timeout) {
    // Independent event lists specify the observation order, including completion after the second poll.
    $stages = ['eof1', 'eof2', 'select', 'read1', 'read2'];
    if ($timeout > 0) $stages[] = 'clock';
    $initial = array_map(static function ($stage) { return '1:'.$stage; }, $stages);
    $later = array_merge(array_map(static function ($stage) { return '2:'.$stage; }, $stages), ['3:eof1', '3:eof2']);
    foreach ($cases as $case => [$stage, $invalid, $selection]) {
        if ($stage === 'clock' && $timeout === 0) continue;
        $primaryEvent = '2:'.$stage; $position = array_search($primaryEvent, $later, true);
        foreach (array_slice($later, $position + 1) as $pendingEvent)
        foreach (array_merge(['refuse'], \pmssTestingFaults('primary fault', true)) as $primary)
        foreach (\pmssTestingFaults('pending fault', true) as $pending)
        foreach ([0, 3] as $limit) foreach (['', 'stream failed'] as $diagnostic) foreach ([false, true] as $mirror) {
            $pipes = pipesStart();
            try {
                // Recovery reuses the same borrowed streams after clearing fixture-only faults.
                foreach ([false, true] as $recovery) {
                    $cycle = 0; $events = $faults = []; $GLOBALS['mirroredError'] = '';
                    $refusal = !$recovery && $primary === 'refuse' ? $primaryEvent : null;
                    $invalidSelection = $refusal !== null && $selection;
                    if (!$recovery && $primary instanceof \Throwable) $faults[$primaryEvent] = $primary;
                    if (!$recovery && $pending !== null) $faults[$pendingEvent] = $pending;
                    $expectedFault = $recovery ? null : ($primary instanceof \Throwable ? $primary
                        : ($primary === null ? $pending : null));
                    $terminal = !$recovery && $primary !== null ? $position
                        : ($expectedFault !== null ? array_search($pendingEvent, $later, true) : count($later) - 1);
                    $text = $prefix;
                    // A read that refuses or throws contributes no bytes, even if its sibling already succeeded.
                    foreach ([1, 2] as $slot) {
                        if ($terminal > array_search('2:read'.$slot, $later, true)) $text[$slot] .= $suffix[$slot];
                    }
                    $expectedResult = $expectedFault !== null ? null : pmssTestingCommandPipeExpected(
                        $text[1], $text[2], $limit, $refusal !== null ? $diagnostic : '');
                    [[$result, $caught], $mirrored] = pipesDrainCapture(
                        [$pipes, $timeout, 100.0, $limit, $mirror, $diagnostic], 'pmssTestingOperationCapture');
                    if ($result !== $expectedResult || $caught !== $expectedFault
                        || $events !== array_merge($initial, array_slice($later, 0, $terminal + 1))
                        || $mirrored !== ($mirror ? $text[1] : '')
                        || $GLOBALS['mirroredError'] !== ($mirror ? $text[2] : '')
                        || !is_resource($pipes[1]) || !is_resource($pipes[2])
                        || ftell($pipes[1]) !== 0 || ftell($pipes[2]) !== 0) {
                        $rows[] = [$timeout, $case, $pendingEvent, gettype($primary), gettype($pending),
                            $limit, $diagnostic, $mirror, $recovery];
                    }
                }
            } finally { \pmssTestingStreamLeaksClose($pipes); }
        }
    }
}
PHP);
    }

    /** Inline scripts/lib/runtime/commandPipes.php beside memory-only EOF, polling, read and clock shims. */
    private function fixture(): string
    {
        return $this->pmssCommandPipeFixture('CommandPipeRefusalFixture',
            'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function boundary($stage, $value) {
    $event = $GLOBALS['cycle'].':'.$stage;
    return observe($event, $event === $GLOBALS['refusal'] ? $GLOBALS['invalid'] : $value);
}
function feof($stream) {
    $slot = array_search($stream, $GLOBALS['pipes'], true);
    if ($slot === 1 && ++$GLOBALS['cycle'] > 3) throw new \RuntimeException('unexpected extra poll');
    return boundary('eof'.$slot, $GLOBALS['cycle'] === 3);
}
function stream_select(&$read, &$write, &$except, $seconds, $microseconds) {
    $ready = boundary('select', count($read));
    // Duplicate selection must be rejected as a whole before the first read.
    if ($GLOBALS['cycle'] === 2 && $GLOBALS['invalidSelection']) {
        $read = [$GLOBALS['pipes'][1], $GLOBALS['pipes'][1]];
    }
    return $ready;
}
function fread($stream, $length) {
    $slot = array_search($stream, $GLOBALS['pipes'], true);
    return boundary('read'.$slot, $GLOBALS[$GLOBALS['cycle'] === 1 ? 'prefix' : 'suffix'][$slot]);
}
function microtime($asFloat = false) { return boundary('clock', 100.0); }
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
        );
    }
}
