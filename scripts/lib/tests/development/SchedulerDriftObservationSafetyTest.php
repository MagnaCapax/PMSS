<?php
/** Guard scheduler observation types in scripts/lib/cgroup/schedulerDrift.php without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class SchedulerDriftObservationSafetyTest extends TestCase
{
    /** Malformed reads cannot certify even a partial result or invoke text conversion. */
    public function testNonTextReadsRefuseBeforeParsingOrLaterLeafReads(): void
    {
        $script = $this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('[bfq]', static function ($containers) {
    $rows = [];
    foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN], array_values($containers)) as $raw) {
        foreach ([['sda' => $raw], ['sda' => '[bfq] none', 'sdb' => $raw, 'sdc' => 'bfq [none]'],
            ['sda' => 'bfq [none]', 'sdb' => $raw, 'sdc' => '[bfq] none']] as $schedulers) {
            $GLOBALS['schedulers'] = $schedulers;
            $rows[] = operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountDriftedLeaves',
                ['/home', '/dev/sda', '/fixture/sys']);
        }
    }
    return $rows;
}));
PHP;
        $expected = [[null, $this->events(['sda'])], [null, $this->events(['sda', 'sdb'])],
            [null, $this->events(['sda', 'sdb'])]];
        $this->assertSame([array_merge(...array_fill(0, 19, $expected)), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    /** Existing empty-text and NUL refusals apply even after another leaf reported drift. */
    public function testCorruptTextRetainsUnknownResultAndReadOrder(): void
    {
        $cases = ['', " \t\r\n"];
        foreach (['[bfq] none', 'bfq [none]'] as $text) {
            foreach (\pmssTestingNulInsertions($text) as $raw) $cases[] = $raw;
        }
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $raw) {
    $GLOBALS['schedulers'] = ['sda' => 'bfq [none]', 'sdb' => $raw, 'sdc' => '[bfq]'];
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountDriftedLeaves',
        ['/home', '/dev/sda', '/fixture/sys']);
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, count($cases), [null, $this->events(['sda', 'sdb'])]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Keep scheduler parsing, supported classes, topology order and skipped classes unchanged. */
    public function testValidTextAndDeviceFilteringRetainDriftSelection(): void
    {
        $cases = [
            [[], [], []],
            [['sda' => " \t[bfq] none\r\n"], [], ['sda']],
            [['sda' => " \tbfq [none]\r\n"], ['sda'], ['sda']],
            [['sda' => '[bfq]', 'sdb' => 'bfq [none]', 'sdc' => '[none]'], ['sdb', 'sdc'], ['sda', 'sdb', 'sdc']],
            [['vda' => '[none]', 'xvda' => '[bfq]', 'bcache0' => '[none]', 'nvme0n1' => '[none] bfq'],
                ['vda', 'bcache0', 'nvme0n1'], ['vda', 'xvda', 'bcache0', 'nvme0n1']],
            [['md0' => null, 'dm-0' => [], 'loop0' => true], [], []],
        ];
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$schedulers]) {
    $GLOBALS['schedulers'] = $schedulers;
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountDriftedLeaves',
        ['/home', '/dev/sda', '/fixture/sys']);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [, $drifted, $visited]) $expected[] = [$drifted, $this->events($visited)];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** An incomplete walk still prevents all scheduler acquisition. */
    public function testIncompleteTopologyRetainsEarlyRefusal(): void
    {
        $script = $this->fixture().<<<'PHP'
$GLOBALS['schedulers'] = ['sda' => '[bfq]', 'sdb' => '[none]'];
$GLOBALS['complete'] = false;
echo json_encode(operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountDriftedLeaves',
    ['/home', '/dev/sda', '/fixture/sys']));
PHP;
        $this->assertSame([null, $this->events([])], $this->pmssRunInlinePhpJson($script));
    }

    /** Pin probe paths independently of observed scheduler values. */
    private function events(array $visited): array
    {
        $events = [['topology', 'sda', '/fixture/sys']];
        foreach ($visited as $device) $events[] = ['read', '/fixture/sys/'.$device.'/queue/scheduler'];
        return $events;
    }

    /** Intercept every topology and scheduler read; only input-fixture memory streams are acquired. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('SchedulerDriftObservationFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssBlockDeviceLeaves($device, $root, $globber) {
    return observe(['topology', $device, $root],
        ['leaves' => array_keys($GLOBALS['schedulers']), 'complete' => $GLOBALS['complete'] ?? true], 'topology');
}
function file_get_contents($path) {
    return observe(['read', $path], $GLOBALS['schedulers'][basename(dirname($path, 2))], 'read');
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/cgroup/schedulerDrift.php', 'SchedulerDriftObservationFixture');
    }
}
