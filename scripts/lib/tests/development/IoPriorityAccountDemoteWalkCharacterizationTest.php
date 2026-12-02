<?php
/** Lock account I/O demotion traversal, probe order and interruption boundaries without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/ioPriorityAccountDemote.php';

final class IoPriorityAccountDemoteWalkCharacterizationTest extends TestCase
{
    private const STATUS = "PPid:\t1000\nUid:\t1000\t1000\t1000\t1000\n";
    private const PATH = '/fixture/proc/4000/task/4000/status';

    /** Export scripts/lib/update/ioPriorityAccountDemoteWalk.php and ioPriorityAccountTasks.php through the facade. */
    private function observe(array $scenario = []): array
    {
        $stubs = <<<'PHP'
namespace PMSS\IoPriorityWalkFixture;
function record($event, $value = null) {
    return \PMSS\Testing\ProcessFixture\observe($event, $value, count($GLOBALS['events']) + 1);
}
function pmssDirectoryEntriesRead($path) {
    return record(['list', $path], ['4000']);
}
function file_get_contents($path) { return record(['status', $path], array_shift($GLOBALS['status'])); }
PHP;
        $script = 'require '.var_export($this->pmssRepoPath('scripts/lib/update/ioPriorityAccountDemote.php'), true).';'
            .'require '.var_export($this->pmssRepoPath('scripts/lib/testing/processFixture.php'), true).';'
            .'eval('.var_export($stubs, true).');'
            .\pmssTestingFunctionExports(['pmssIoPriorityNumericEntries', 'pmssIoPriorityAccountDemoteRun'], 'PMSS\\IoPriorityWalkFixture')
            .'$scenario = '.var_export($scenario, true).';'
            .'\PMSS\Testing\ProcessFixture\caseStart(["fixture" => "probe failure"], $scenario["throwType"] ?? null);'
            .'$GLOBALS["faults"] = isset($scenario["throwAt"]) ? [$scenario["throwAt"] => $GLOBALS["faults"]["fixture"]] : [];'
            .'$GLOBALS["status"] = '.var_export($scenario['status'] ?? [self::STATUS, self::STATUS, self::STATUS], true).';'
            .'$classes = '.var_export($scenario['classes'] ?? ['realtime: prio 2', 'best-effort: prio 4'], true).';'
            .'[$result, $error] = pmssTestingOperationSnapshot("PMSS\\\\IoPriorityWalkFixture\\\\pmssIoPriorityAccountDemoteRun", ['
            .'"/fixture/proc/", static function ($tid) use (&$classes) { return \\PMSS\\IoPriorityWalkFixture\\record(["read", $tid], array_shift($classes)); },'
            .'static function ($tid) use ($scenario) { return \\PMSS\\IoPriorityWalkFixture\\record(["set", $tid], $scenario["set"] ?? true); },'
            .'$scenario["dryRun"] ?? false, $scenario["maxTasks"] ?? 20000, $scenario["maxSeconds"] ?? 120, $scenario["afterPid"] ?? 0,'
            .'static function () { return \\PMSS\\IoPriorityWalkFixture\\record(["clock"], 0.0); }]);'
            .'echo json_encode([$result, $error, $GLOBALS["events"]]);';
        $run = $this->pmssExecInlinePhpWithTempStderr($script);
        $this->assertSame(0, $run['result']['rc'], $this->pmssReadFileOrEmpty($run['stderrPath']));
        return $this->pmssDecodeJsonArray($run['result']['output']);
    }

    private function result(array $overrides = []): array
    {
        return array_replace(['checked' => 1, 'realtime' => 1, 'demoted' => 0, 'failed' => 0, 'unread' => 0,
            'truncated' => '', 'lastPid' => 4000, 'lines' => []], $overrides);
    }

    private function trace(): array
    {
        return [['clock'], ['list', '/fixture/proc'], ['list', '/fixture/proc/4000/task'], ['status', self::PATH],
            ['clock'], ['read', 4000], ['status', self::PATH], ['set', 4000], ['read', 4000]];
    }

    public function testSuccessDryRunAndFailedSetKeepExactEventsAndFieldOrder(): void
    {
        $this->assertSame([$this->result(['demoted' => 1, 'lines' => ['demoted task 4000 of process 4000']]), null, $this->trace()], $this->observe());
        $this->assertSame([$this->result(['lines' => ['would demote task 4000 of process 4000']]), null, array_slice($this->trace(), 0, 6)], $this->observe(['dryRun' => true]));
        $failed = array_merge(array_slice($this->trace(), 0, 8), [['status', self::PATH]]);
        $this->assertSame([$this->result(['failed' => 1, 'lines' => ['could not demote task 4000 of process 4000']]), null, $failed], $this->observe(['set' => false]));
    }

    public function testReadbackFailureAndDisappearingTaskKeepTheirDifferentOutcomes(): void
    {
        $trace = array_merge($this->trace(), [['status', self::PATH]]);
        foreach (['realtime: prio 2', null] as $after) {
            $this->assertSame([$this->result(['failed' => 1, 'lines' => ['could not demote task 4000 of process 4000']]), null, $trace],
                $this->observe(['classes' => ['realtime: prio 2', $after]]));
        }
        $this->assertSame([$this->result(), null, $trace], $this->observe(['classes' => ['realtime', null], 'status' => [self::STATUS, self::STATUS, false]]));
    }

    public function testUnreadableClassAndUidReuseRetainTheirRechecks(): void
    {
        foreach ([false => false, true => self::STATUS] as $exists => $status) {
            $this->assertSame([$this->result(['realtime' => 0, 'unread' => (int) $exists]), null,
                array_merge(array_slice($this->trace(), 0, 6), [['status', self::PATH]])], $this->observe(['classes' => [null], 'status' => [self::STATUS, $status]]));
        }
        $this->assertSame([$this->result(), null, array_slice($this->trace(), 0, 7)],
            $this->observe(['status' => [self::STATUS, "PPid: 1\nUid: 0 0 0 0\n"]]));
    }

    public function testTaskLimitPrecedesClockAndResumeSkipsFinishedProcesses(): void
    {
        foreach (['tasks' => ['maxTasks' => 0], 'time' => ['maxSeconds' => 0]] as $limit => $scenario) {
            $this->assertSame([$this->result(['checked' => 0, 'realtime' => 0, 'truncated' => $limit, 'lastPid' => 0]), null,
                array_slice($this->trace(), 0, $limit === 'tasks' ? 4 : 5)], $this->observe($scenario));
        }
        $this->assertSame([$this->result(['checked' => 0, 'realtime' => 0]), null, array_slice($this->trace(), 0, 2)], $this->observe(['afterPid' => 4000]));
    }

    public function testEveryObservationFaultStopsAtTheOriginalProbe(): void
    {
        foreach (['RuntimeException', 'Error'] as $type) {
            foreach ($this->trace() as $index => $event) {
                $this->assertSame([null, [$type, 'probe failure'], array_slice($this->trace(), 0, $index + 1)],
                    $this->observe(['throwAt' => $index + 1, 'throwType' => $type]));
            }
        }
    }
}
