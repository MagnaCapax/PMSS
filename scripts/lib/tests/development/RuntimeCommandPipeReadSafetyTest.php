<?php
/** Verify command pipe read failures and capture compatibility with memory-only I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RuntimeCommandPipeReadSafetyTest extends TestCase
{
    public function testReadFailuresUseTheSelectFailurePathWithoutPollingAgain(): void
    {
        $script = 'namespace CommandPipeReadFixture; require '
            .var_export(dirname(__DIR__, 2).'/testing/outputFixture.php', true).';'.<<<'PHP'
function microtime($asFloat = false) { return 100.0; }
function feof($stream) {
    return $GLOBALS['eof'][array_search($stream, $GLOBALS['pipes'], true)];
}
function stream_select(&$read, &$write, &$except, $seconds, $microseconds) {
    ++$GLOBALS['selects'];
    // Fail promptly on the old retry loop instead of hanging the testing machine.
    if ($GLOBALS['steps'] === []) throw new \RuntimeException('unexpected extra poll');
    $step = array_shift($GLOBALS['steps']);
    if ($step === null) return false;
    $GLOBALS['readStep'] = $step;
    $read = [$GLOBALS['pipes'][$step[0]]];
    return 1;
}
function fread($stream, $length) {
    [$slot, $chunk] = $GLOBALS['readStep'];
    $GLOBALS['reads'][] = $slot;
    if (!empty($GLOBALS['readStep'][2])) $GLOBALS['eof'][$slot] = true;
    return $chunk;
}
function fwrite($stream, $chunk) { $GLOBALS['mirroredError'] .= $chunk; return strlen($chunk); }
function fflush($stream) { return true; }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandPipes.php', 'CommandPipeReadFixture');
        $script .= <<<'PHP'
$results = [];
foreach (json_decode(getenv('PMSS_TEST_PIPE_READ'), true) as $case) {
    $GLOBALS['pipes'] = [1 => \pmssTestingMemoryStreamCreate(), 2 => \pmssTestingMemoryStreamCreate()];
    $GLOBALS['steps'] = $case['steps']; $GLOBALS['eof'] = [1 => false, 2 => false];
    $GLOBALS['selects'] = 0; $GLOBALS['reads'] = []; $GLOBALS['mirroredError'] = '';
    [$observation, $mirroredOutput] = \pmssTestingStdoutCapture(static function () use ($case): array {
        return \pmssTestingOperationMessageCapture(__NAMESPACE__.'\\pmssCommandOutputPipesDrain',
            [$GLOBALS['pipes'], $case['timeout'], 100.0, $case['limit'], $case['mirror'], $case['diagnostic']]);
    });
    // Draining borrows the streams; observe ownership before shared fixture cleanup.
    $live = \pmssTestingStreamLeaksClose($GLOBALS['pipes']);
    $results[] = [$observation, $GLOBALS['selects'], $GLOBALS['reads'], $live,
        $mirroredOutput, $GLOBALS['mirroredError']];
}
echo json_encode($results);
PHP;
        $cases = $expected = [];
        foreach ([1, 2] as $failedSlot) {
            foreach ([[], [[1, "out\0bytes\n"]], [[1, "out\0bytes\n"], [2, "err\0bytes\n"]]] as $prefix) {
                foreach ([0, 3] as $limit) {
                    foreach (['', 'stream failed'] as $diagnostic) {
                        foreach ([false, true] as $mirror) {
                            foreach ([0, 10] as $timeout) {
                                $this->captureCaseAdd($cases, $expected, array_merge($prefix, [[$failedSlot, false]]),
                                    $limit, $diagnostic, $mirror, $timeout);
                            }
                        }
                    }
                }
            }
        }
        // Empty non-EOF reads still poll; EOF and selection failure retain their old exits.
        foreach ([false, true] as $mirror) {
            foreach (['', 'stream failed'] as $diagnostic) {
                $this->captureCaseAdd($cases, $expected,
                    [[1, ''], [2, 'error'], [1, 'output'], [1, '', true], [2, '', true]], 3, $diagnostic, $mirror, 0);
                $this->captureCaseAdd($cases, $expected, [[1, 'output'], [2, 'error'], null], 3, $diagnostic, $mirror, 0);
            }
        }
        $results = $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_PIPE_READ' => json_encode($cases)]);
        $this->assertSame(count($cases), count($results));
        foreach ($expected as $index => $result) {
            $this->assertSame($result, $results[$index], json_encode($cases[$index]));
        }
    }

    /** Build the expected capture from scripted reads, independently of polling and stream state. */
    private function captureCaseAdd(array &$cases, array &$expected, array $steps, int $limit,
        string $diagnostic, bool $mirror, int $timeout): void
    {
        $cases[] = compact('steps', 'limit', 'diagnostic', 'mirror', 'timeout');
        $contents = [1 => '', 2 => '']; $reads = []; $failed = false;
        foreach ($steps as $step) {
            if ($step === null) { $failed = true; break; }
            [$slot, $chunk] = $step;
            $reads[] = $slot;
            if ($chunk === false) { $failed = true; break; }
            $contents[$slot] .= $chunk;
        }
        $stdout = $limit > 0 ? substr($contents[1], -$limit) : $contents[1];
        $stderr = $limit > 0 ? substr($contents[2], -$limit) : $contents[2];
        if ($failed && $diagnostic !== '') $stderr .= ($stderr !== '' ? "\n" : '').$diagnostic;
        $expected[] = [[['stdout' => $stdout, 'stderr' => $stderr, 'timed_out' => false], null],
            count($steps), $reads, 2, $mirror ? $contents[1] : '', $mirror ? $contents[2] : ''];
    }
}
