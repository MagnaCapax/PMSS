<?php
/** Verify complete single-line dd measurement fields with intercepted command output. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkDdSummarySafetyTest extends TestCase
{
    /** Load scripts/lib/storageBenchmark/device.php without reading devices or starting dd. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkDdSummaryFixture', ['observe', 'operationObserve']).<<<'PHP'
function runCommand($command, $verbose) {
    [$rc, $stdout, $stderr] = observe([$command, $verbose], $GLOBALS['capture'], 'execute');
    $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = ['stdout' => $stdout, 'stderr' => $stderr];
    return $rc;
}
PHP;
        $script .= 'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark/device.php',
            'BenchmarkDdSummaryFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $capture) {
    $GLOBALS['capture'] = $capture;
    [$dd, $events] = operationObserve(__NAMESPACE__.'\\storageBenchmarkDdSeqread', ['/dev/fixture', 2, 3]);
    $rows[] = [$dd, storageBenchmarkDdResultEntry(['device' => '/dev/fixture'], 'fixture-dd', 2, 3, $dd), $events];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    /** Pin the unavailable measurement and downstream publication shape. */
    private function unavailable(int $rc = 0): array
    {
        return [['rc' => $rc, 'mbps' => null, 'secs' => null],
            ['device' => '/dev/fixture', 'test' => 'fixture-dd',
                'params' => ['bs' => '1M', 'count' => 2, 'skip_blocks' => 3],
                'ok' => false, 'error' => 'dd parse failed'],
            [["dd if='/dev/fixture' of=/dev/null bs=1M count=2 skip=3 iflag=direct 2>&1", true]]];
    }

    public function testMalformedUnitsAndSplitFieldsCannotPublishMeasurements(): void
    {
        $summaries = [];
        foreach (['uffix', '2', '/extra', '.', '-corrupt', ' trailing junk', "\rjunk"] as $suffix) {
            $summaries[] = 'copied, 0.5 s, 2.1 MB/s'.$suffix;
        }
        // Vertical whitespace cannot join separate output records into one measurement.
        foreach (["\n", "\r\n", "\r", "\v", "\f"] as $separator) {
            $summaries[] = 'copied, 0.5'.$separator.'s, 2.1 MB/s';
            $summaries[] = 'copied, 0.5 s,'.$separator.'2.1 MB/s';
            $summaries[] = 'copied, 0.5 s, 2.1'.$separator.'MB/s';
        }
        $cases = [];
        foreach ($summaries as $summary) {
            $cases[] = [0, $summary, ''];
            $cases[] = [0, '', $summary];
        }
        $this->assertSame(array_fill(0, count($cases), $this->unavailable()), $this->observe($cases));
    }

    public function testCompleteSummariesKeepWhitespaceStreamsAndDiagnostics(): void
    {
        $summary = '2097152 bytes copied, 0.5 s, 2.1 MB/s';
        $captures = [[0, $summary, ''], [0, '', $summary], [0, " \t".$summary."\r\n", ''],
            [0, "2+0 records in\n2+0 records out\n".$summary."\n", ''],
            [0, $summary."\nsubsequent diagnostic", ''],
            [0, 'copied, .5' ."\t".'s,' ."\t".'2.1' ."\t".'MB/s', ''],
            [0, 'copied, 0.5 s, 2.1 MB/s  ' ."\r\n".'diagnostic', ''],
            [0, 'ignored stdout', $summary]];
        $expected = [['rc' => 0, 'mbps' => 2.1, 'secs' => 0.5],
            ['device' => '/dev/fixture', 'test' => 'fixture-dd',
                'params' => ['bs' => '1M', 'count' => 2, 'skip_blocks' => 3], 'ok' => true,
                'metrics' => ['seqread_MBps' => 2.1, 'elapsed_s' => 0.5]],
            [["dd if='/dev/fixture' of=/dev/null bs=1M count=2 skip=3 iflag=direct 2>&1", true]]];
        $this->assertSame(array_fill(0, count($captures), $expected), $this->observe($captures));
    }

    public function testFailuresAndStderrPrecedenceStillWithholdMeasurements(): void
    {
        $summary = "copied, 0.5 s, 2.1 MB/s\n";
        $cases = [[1, $summary, ''], [124, '', $summary], [137, $summary, $summary],
            [0, $summary, 'diagnostic wins'], [0, $summary, 'copied, 0.5 s, 2.1 MB/suffix'],
            [0, "\0".$summary, ''], [0, '', $summary."\0"], [0, '', '']];
        $expected = [];
        foreach ($cases as $capture) $expected[] = $this->unavailable($capture[0]);
        $this->assertSame($expected, $this->observe($cases));
    }
}
