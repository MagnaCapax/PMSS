<?php
/** Verify resource field selectors refuse malformed entries before conversion or acquisition. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/resources/v1.php';

class ResourceFieldSelectionInputSafetyTest extends TestCase
{
    public function testMalformedEntriesRefuseTheWholeSelectionBeforeAnyRead(): void
    {
        $script = $this->fixture();
        $script .= <<<'PHP'
$stream = pmssTestingMemoryStreamCreate();
$closed = pmssTestingClosedMemoryStreamCreate();
$object = pmssTestingStringableValue('', new \RuntimeException('Unexpected selector conversion'));
$rows = [];
try {
    foreach ([null, false, true, 1.5, [], ['rss'], new \stdClass(), $object, $stream, $closed] as $invalid) {
        // A bad entry must refuse even a valid prefix, suffix or associative list.
        foreach ([[$invalid], ['rss', $invalid], ['bad' => $invalid, 'good' => 'rss']] as $fields) {
            $GLOBALS['events'] = [];
            $values = pmssResourceLogReadMemoryStatFields('/fixture/stat', $fields);
            $directCalls = $GLOBALS['events'];
            $GLOBALS['events'] = [];
            $sample = pmssResourceV1ReadMetrics(1234, '/fixture/cgroup', array_merge(['cpu_usage_nsec'], $fields));
            $rows[] = [$values, $directCalls, $sample, $GLOBALS['events']];
        }
    }
} finally {
    fclose($stream);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 30, [[], [], [], []]), $this->pmssRunInlinePhpJson($script));
    }

    public function testValidFieldListsRetainDuplicatesIntegerKeysAndEmptyReads(): void
    {
        $script = $this->fixture();
        $script .= <<<'PHP'
$rows = [];
foreach ([['rss', 'rss', 'swap'], ['label' => 'rss'], [0, '0', '', PHP_INT_MAX], [], ['unknown']] as $fields) {
    $GLOBALS['events'] = [];
    $rows[] = [pmssResourceLogReadMemoryStatFields('/fixture/stat', $fields), $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $read = [['read', '/fixture/stat']];
        $this->assertSame([
            [['rss' => 7, 'swap' => 0], $read], [['rss' => 7], $read], [[4], $read], [[], $read], [[], $read],
        ], $this->pmssRunInlinePhpJson($script));
    }

    public function testValidAcquisitionRetainsCatalogOrderAndIndependentIoReads(): void
    {
        $script = $this->fixture();
        $script .= <<<'PHP'
$rows = [];
foreach ([['mem_rss', 'cpu_usage_nsec', 'mem_rss'], ['label' => 'mem_rss'],
    [0, '0', '', PHP_INT_MAX, 'unknown'], []] as $wanted) {
    $GLOBALS['events'] = [];
    $rows[] = [pmssResourceV1ReadMetrics(1234, '/fixture/cgroup', $wanted), $GLOBALS['events']];
}
$GLOBALS['events'] = [];
$sample = pmssResourceV1ReadMetrics(1234, '/fixture/cgroup');
$rows[] = [$sample['cpu_usage_nsec'], $sample['mem_rss'], $sample['mem_swap'], count($GLOBALS['events'])];
echo json_encode($rows);
PHP;
        $slice = '/user.slice/user-1234.slice/';
        $scalar = ['scalar', '/fixture/cgroup/cpuacct'.$slice.'cpuacct.usage'];
        $stat = ['read', '/fixture/cgroup/memory'.$slice.'memory.stat'];
        $io = ['blkio', '/fixture/cgroup/blkio'.$slice];
        $this->assertSame([
            [['cpu_usage_nsec' => 7, 'mem_rss' => 7], [$scalar, $stat, $io]],
            [['mem_rss' => 7], [$stat, $io]], [[], [$io]], [[], [$io]], [7, 7, 0, 13],
        ], $this->pmssRunInlinePhpJson($script));
    }

    /** Export scripts/lib/resources/v1.php and scripts/lib/resources/v1Counters.php behind I/O stubs. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('ResourceFieldSelectionInputFixture', ['observe'])
            .'require '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \RuntimeException($message); });
function pmssReadRegularFileContents($path) {
    return observe(['read', $path], "rss 7\nrss 9\nswap 0\n0 4\n", 'read');
}
function pmssResourceLogReadSysfsCounter($path) { return observe(['scalar', $path], 7, 'scalar'); }
function pmssResourceLogReadBlkioBytesWithSource($path, $bfq, $throttle, $devices) { return observe(['blkio', $path], null, 'blkio'); }
PHP;
        // The child needs real parsing helpers and the global counter sentinel as well.
        $script .= 'require_once '.var_export($this->pmssRepoPath('scripts/lib/resources/v1.php'), true).';';
        $script .= \pmssTestingFunctionExports(['pmssResourceLogReadMemoryStatFields', 'pmssResourceV1ReadMetrics'],
            'ResourceFieldSelectionInputFixture');
        return $script;
    }
}
