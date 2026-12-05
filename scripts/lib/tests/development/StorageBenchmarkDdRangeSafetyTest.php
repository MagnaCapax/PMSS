<?php
/** Verify read-only dd block-count boundaries without launching commands or reading devices. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class StorageBenchmarkDdRangeSafetyTest extends TestCase
{
    /** Capture command bytes and supply a summary entirely within the fixture. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('BenchmarkDdRangeFixture', ['observe', 'operationObserve']).<<<'PHP'
function runCommand($command, $verbose) { return observe([$command, $verbose], 0, 'execute'); }
PHP;
        $script .= 'require_once '.var_export($this->pmssRepoPath('scripts/lib/storageBenchmark.php'), true).';';
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/storageBenchmark/device.php',
            'BenchmarkDdRangeFixture');
        $script .= '$cases = '.var_export($cases, true).';';
        $script .= <<<'PHP'
$rows = [];
foreach ($cases as [$count, $skip]) {
    // A prior successful command must not turn a refused request into a measurement.
    $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'] = ['stdout' => "1048576 bytes copied, 0.5 s, 2.1 MB/s\n", 'stderr' => ''];
    $before = $GLOBALS['PMSS_LAST_COMMAND_OUTPUT'];
    $rows[] = array_merge(operationObserve(__NAMESPACE__.'\\storageBenchmarkDdSeqread', ['/dev/fixture', $count, $skip]),
        [$before === $GLOBALS['PMSS_LAST_COMMAND_OUTPUT']]);
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    public function testNegativeCountsAndOffsetsCannotLaunchDdOrReuseStaleOutput(): void
    {
        $cases = [[-1, 0], [1, -1], [-1, -1], [0, -1], [-PHP_INT_MAX, 0],
            [1, -PHP_INT_MAX], [PHP_INT_MAX, -1], [-1, PHP_INT_MAX]];
        $this->assertSame(array_fill(0, count($cases),
            [['rc' => 1, 'mbps' => null, 'secs' => null], [], true]), $this->observe($cases));
    }

    public function testNonnegativeCountsKeepCommandBytesAndSummaryDecoding(): void
    {
        // Zero remains a permitted no-op; large representable values retain the existing command.
        $cases = [[0, 0], [0, 3], [1, 0], [2, 3], [PHP_INT_MAX, 0], [1, PHP_INT_MAX]];
        $expected = [];
        foreach ($cases as [$count, $skip]) {
            $expected[] = [['rc' => 0, 'mbps' => 2.1, 'secs' => 0.5],
                [["dd if='/dev/fixture' of=/dev/null bs=1M count={$count} skip={$skip} iflag=direct 2>&1", true]], true];
        }
        $this->assertSame($expected, $this->observe($cases));
    }
}
