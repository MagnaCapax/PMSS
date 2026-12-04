<?php
/** Verify dd capture stream types and unchanged publication without running storage probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkDdCaptureSafetyTest extends TestCase
{
    public function testMalformedStreamsCannotPublishOrInvokeTextConversion(): void
    {
        $script = $this->fixture().<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate();
$closed = \pmssTestingClosedMemoryStreamCreate();
// Even a string-convertible object must remain unobserved by the text parser.
$text = \pmssTestingStringableValue($summary);
$rows = [];
try {
    foreach ([0, 1, 124] as $rc) {
        foreach (['stdout', 'stderr'] as $field) {
            // Validate selected and ignored streams, including alongside a plausible peer summary.
            foreach (['', $summary] as $peer) {
                foreach ([false, true, 0, 1, 1.5, INF, NAN, [], [$summary], new \stdClass(), $text, $stream, $closed] as $value) {
                    $other = $field === 'stdout' ? 'stderr' : 'stdout';
                    $rows[] = observeCapture(['rc' => $rc, $field => $value, $other => $peer]);
                }
            }
        }
    }
    $stillOpen = is_resource($stream); // Capture validation must not consume caller-owned streams.
} finally {
    \fclose($stream);
}
echo json_encode([$rows, $stillOpen, is_resource($closed), $text->calls]);
PHP;
        $expected = [];
        foreach ([0, 1, 124] as $rc) {
            array_push($expected, ...array_fill(0, 52, $this->expected(null, null, $rc)));
        }
        $this->assertSame([$expected, true, false, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testTextPrecedenceMissingDefaultsAndExitStatusesRemainUnchanged(): void
    {
        $script = $this->fixture().<<<'PHP'
$captures = [
    // Missing and explicit-null streams keep the established empty-stream fallback.
    ['stdout' => $summary], ['stderr' => $summary],
    ['stdout' => $summary, 'stderr' => null], ['stdout' => null, 'stderr' => $summary],
    ['stdout' => 'ignored stdout', 'stderr' => $summary],
    ['stdout' => " \t".$summary."\r\n", 'stderr' => ''],
    [], ['stdout' => null, 'stderr' => null],
    ['stdout' => $summary, 'stderr' => 'diagnostic wins'],
    // Failed commands and corrupt raw bytes still cannot certify a partial summary.
    ['rc' => 1, 'stdout' => $summary], ['rc' => 124, 'stderr' => $summary],
    ['stdout' => "\0".$summary], ['stderr' => $summary."\0"],
];
$rows = [];
foreach ($captures as $capture) $rows[] = observeCapture($capture + ['rc' => 0]);
echo json_encode($rows);
PHP;
        $this->assertSame(array_merge(array_fill(0, 6, $this->expected(2.1, 0.5)),
            array_fill(0, 3, $this->expected()), [$this->expected(null, null, 1), $this->expected(null, null, 124)],
            array_fill(0, 2, $this->expected())), $this->pmssRunInlinePhpJson($script));
    }

    public function testNulBytesInEitherStreamCannotHideBehindAValidPeerSummary(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([0, 1, 124] as $rc) {
    foreach (['stdout', 'stderr'] as $field) {
        foreach (["\0", "\0".$summary, $summary."\0", "diagnostic\0suffix",
            " \0".$summary."\0\n"] as $raw) {
            $other = $field === 'stdout' ? 'stderr' : 'stdout';
            $rows[] = observeCapture(['rc' => $rc, $field => $raw, $other => $summary]);
        }
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([0, 1, 124] as $rc) {
            array_push($expected, ...array_fill(0, 10, $this->expected(null, null, $rc)));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testCommandThrowablesStillPropagateUnchanged(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([new \RuntimeException('command fault'), new \Error('command fault')] as $fault) {
    // The guard must not convert command faults into an ordinary unavailable observation.
    $GLOBALS['faults'] = ['execute' => $fault];
    [, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\observeCapture', [['rc' => 0, 'stdout' => $summary]]);
    $rows[] = [$caught === $fault, $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 2, [true, $this->expected()[2]]), $this->pmssRunInlinePhpJson($script));
    }

    /** Pin measurement, publication shape and command bytes independently of stream selection. */
    private function expected(?float $mbps = null, ?float $secs = null, int $rc = 0): array
    {
        return [['rc' => $rc, 'mbps' => $mbps, 'secs' => $secs],
            ['device' => '/dev/fixture', 'test' => 'fixture-dd',
                'params' => ['bs' => '1M', 'count' => 2, 'skip_blocks' => 3], 'ok' => $mbps !== null]
                + ($mbps === null ? ['error' => 'dd parse failed']
                    : ['metrics' => ['seqread_MBps' => $mbps, 'elapsed_s' => $secs]]),
            [["dd if='/dev/fixture' of=/dev/null bs=1M count=2 skip=3 iflag=direct 2>&1", true]]];
    }

    /** Intercept scripts/lib/storageBenchmark/device.php execution; acquire only memory streams. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkDdCaptureFixture', ['observe']).'require_once '
            .var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function runCommand($command, $verbose) {
    $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = observe([$command, $verbose], $GLOBALS['capture'], 'execute');
    return $GLOBALS['capture']['rc'];
}
function observeCapture($capture) {
    $GLOBALS['capture'] = $capture;
    $GLOBALS['events'] = [];
    $dd = storageBenchmarkDdSeqread('/dev/fixture', 2, 3);
    return [$dd, storageBenchmarkDdResultEntry(['device' => '/dev/fixture'], 'fixture-dd', 2, 3, $dd), $GLOBALS['events']];
}
\set_error_handler(static function ($level, $message) { throw new \ErrorException($message, 0, $level); });
$summary = '2097152 bytes copied, 0.5 s, 2.1 MB/s';
PHP;
        return $script.'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark/device.php', 'BenchmarkDdCaptureFixture');
    }
}
