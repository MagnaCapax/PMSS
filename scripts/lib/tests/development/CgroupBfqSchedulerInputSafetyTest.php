<?php
/** Cover BFQ scheduler observation guards in scripts/lib/cgroup/readIopsStorage.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class CgroupBfqSchedulerInputSafetyTest extends TestCase
{
    /** Malformed observations cannot prove either scheduler state or invoke conversion hooks. */
    public function testMalformedSchedulerReadsKeepUnknownResultWithoutConversion(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
\PMSS\Testing\ProcessFixture\warningsThrow();
echo json_encode(\pmssTestingTextContainerCapture('[bfq]', static function ($containers) {
    $values = array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN,
        "\0[bfq]", "[bfq]\0", "mq\0 [bfq]", "[none] bfq\0", "\0", "[bfq]\0ignored"],
        array_values($containers));
    $rows = [];
    foreach ($values as $raw) {
        $GLOBALS['schedulers'] = ['sda' => $raw];
        $rows[] = operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountBfqActive',
            ['/home', '/dev/sda', '/fixture/sys']);
    }
    return $rows;
}));
PHP;
        $this->assertSame([array_fill(0, 25, [null, $this->events(['sda'])]), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    /** A corrupt sibling marks an incomplete negative result but cannot erase valid BFQ evidence. */
    public function testValidTextAndSiblingFallbackKeepExistingSelectionOrder(): void
    {
        $cases = [
            [['sda' => "mq-deadline [bfq] none\n"], true, ['sda']],
            [['sda' => "[none] mq-deadline bfq\n"], false, ['sda']],
            [['sda' => ''], false, ['sda']],
            [['sda' => " \t[bfq]\r\n"], true, ['sda']],
            [['sda' => false], null, ['sda']],
            [['sda' => "[bfq]\0", 'sdb' => '[bfq]'], true, ['sda', 'sdb']],
            [['sda' => '[none] bfq', 'sdb' => "[bfq]\0"], null, ['sda', 'sdb']],
            [['sda' => '[bfq]', 'sdb' => "[bfq]\0"], true, ['sda']],
            [['sda' => "[bfq]\0", 'sdb' => '[none] bfq'], null, ['sda', 'sdb']],
            [['sda' => false, 'sdb' => '[none] bfq'], null, ['sda', 'sdb']],
        ];
        $script = $this->fixtureScript().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$schedulers]) {
    $GLOBALS['schedulers'] = $schedulers;
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountBfqActive',
        ['/home', '/dev/sda', '/fixture/sys']);
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as [, $result, $visited]) $expected[] = [$result, $this->events($visited)];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** An unreadable scheduler never reaches acquisition or becomes a definitive negative. */
    public function testUnreadableSchedulerStillSkipsTheRead(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$GLOBALS['schedulers'] = ['sda' => '[bfq]'];
$GLOBALS['readable'] = false;
echo json_encode(operationObserve(__NAMESPACE__.'\\pmssCgroupPolicyMountBfqActive',
    ['/home', '/dev/sda', '/fixture/sys']));
PHP;
        $events = $this->events(['sda']);
        array_pop($events);
        $this->assertSame([null, $events], $this->pmssRunInlinePhpJson($script));
    }

    /** Pin path forwarding and read order independently of scheduler parsing. */
    private function events(array $visited): array
    {
        $events = [['topology', 'sda', '/fixture/sys']];
        foreach ($visited as $device) {
            $path = '/fixture/sys/'.$device.'/queue/scheduler';
            $events[] = ['readable', $path];
            $events[] = ['read', $path];
        }
        return $events;
    }

    /** Intercept all topology and file observations; no sysfs or command execution is needed. */
    private function fixtureScript(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('BfqSchedulerInputFixture', ['observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';';
        $script .= <<<'PHP'
function pmssBlockDeviceLeaves($device, $root, $globber) {
    return observe(['topology', $device, $root], ['leaves' => array_keys($GLOBALS['schedulers']), 'complete' => true], 'topology');
}
function is_readable($path) { return observe(['readable', $path], $GLOBALS['readable'] ?? true, 'readable'); }
function file_get_contents($path) { return observe(['read', $path], $GLOBALS['schedulers'][basename(dirname($path, 2))], 'read'); }
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace(
            'scripts/lib/cgroup/readIopsStorage.php', 'BfqSchedulerInputFixture');
    }
}
