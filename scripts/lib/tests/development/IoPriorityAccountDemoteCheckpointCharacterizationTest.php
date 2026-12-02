<?php
/** Lock account I/O pass checkpoint bytes, log order and fail-soft boundaries with in-memory operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/ioPriorityAccountDemote.php';

final class IoPriorityAccountDemoteCheckpointCharacterizationTest extends TestCase
{
    private const PATH = '/fixture/state/ioPriorityAccountDemote';
    private const SUMMARY = 'I/O class pass: checked=1 realtime=1 demoted=1 failed=0 unread=0';

    /** Characterize the checkpoint controller in scripts/lib/update/ioPriorityAccountDemote.php. */
    private function observe(array $scenario = []): array
    {
        $stubs = <<<'PHP'
namespace PMSS\IoPriorityCheckpointFixture;
function record($event, $value = null) {
    return \PMSS\Testing\ProcessFixture\observe($event, $value, count($GLOBALS['events']) + 1);
}
function pmssStateDir() { return '/fixture/state'; }
function pmssReadRegularFileContentsVerified($path, $owner, $limit) {
    return record(['state', $path, $owner, $limit], $GLOBALS['scenario']['state'] ?? null);
}
function pmssEnvFlagEnabled($key) { return record(['env', $key], $GLOBALS['scenario']['dryRun'] ?? false); }
function pmssIoPriorityAccountDemoteRun(...$args) { return record(array_merge(['walk'], $args), $GLOBALS['result']); }
function pmssWriteManagedPathFile($path, $bytes, $label, $log, $uid, $gid, $mode) {
    return record(['write', $path, $bytes, $label, $uid, $gid, $mode, is_callable($log)], $GLOBALS['scenario']['written'] ?? true);
}
PHP;
        $result = array_replace(['checked' => 1, 'realtime' => 1, 'demoted' => 1, 'failed' => 0, 'unread' => 0,
            'truncated' => '', 'lastPid' => 4000, 'lines' => ['demoted task 4000 of process 4000']], $scenario['result'] ?? []);
        $script = 'require '.var_export($this->pmssRepoPath('scripts/lib/update/ioPriorityAccountDemote.php'), true).';'
            .'require '.var_export($this->pmssRepoPath('scripts/lib/testing/processFixture.php'), true).';'
            .'eval('.var_export($stubs, true).');'
            .\pmssTestingFunctionExports(['pmssIoPriorityAccountDemoteStatePath', 'pmssIoPriorityAccountDemoteStateRead', 'pmssIoPriorityAccountDemoteUpdateStep'], 'PMSS\\IoPriorityCheckpointFixture')
            .'$GLOBALS["scenario"] = '.var_export($scenario, true).'; $GLOBALS["result"] = '.var_export($result, true).';'
            .'\PMSS\Testing\ProcessFixture\caseStart(["fixture" => "checkpoint failure"], $GLOBALS["scenario"]["throwType"] ?? null);'
            .'$GLOBALS["faults"] = isset($GLOBALS["scenario"]["throwAt"]) ? [$GLOBALS["scenario"]["throwAt"] => $GLOBALS["faults"]["fixture"]] : [];'
            .'$rc = \\PMSS\\IoPriorityCheckpointFixture\\pmssIoPriorityAccountDemoteUpdateStep(null, null, "/fixture/proc",'
            .'static function ($line) { \\PMSS\\IoPriorityCheckpointFixture\\record(["log", $line]); });'
            .'echo json_encode([$rc, $GLOBALS["events"]]);';
        $run = $this->pmssExecInlinePhpWithTempStderr($script);
        $this->assertSame(0, $run['result']['rc'], $this->pmssReadFileOrEmpty($run['stderrPath']));
        return $this->pmssDecodeJsonArray($run['result']['output']);
    }

    private function trace(): array
    {
        return [['state', self::PATH, null, 64], ['env', 'PMSS_DRY_RUN'],
            ['walk', '/fixture/proc', 'pmssIoPriorityIoniceRead', 'pmssIoPriorityIoniceSet', false, 20000, 120, 0, null],
            ['log', 'demoted task 4000 of process 4000'], ['log', self::SUMMARY],
            ['write', self::PATH, "done\n", 'I/O class pass record', null, null, 0644, true]];
    }

    public function testCompletedMissingAndMalformedCheckpointsRetainTheirDispatch(): void
    {
        $this->assertSame([0, array_slice($this->trace(), 0, 1)], $this->observe(['state' => "done\n"]));
        foreach ([null, '', 'unknown', 'resume nope', 'resume -1', 'resume 12 extra'] as $state) {
            $this->assertSame([0, $this->trace()], $this->observe(['state' => $state]));
        }
        $this->assertSame([0, $this->trace()], $this->observe(['written' => false]));
    }

    public function testResumePreservesTheFinishedProcessAndWarnsBeforePublishing(): void
    {
        $trace = $this->trace(); $trace[2][7] = 17;
        $trace[4][1] .= ' stopped=time after process 4000';
        $write = array_pop($trace); $write[2] = "resume 4000\n";
        $trace[] = ['log', '[WARN] I/O class pass truncated (time limit); the next update continues after process 4000'];
        $trace[] = $write;
        $this->assertSame([0, $trace], $this->observe(['state' => 'resume 17', 'result' => ['truncated' => 'time']]));
    }

    public function testFailedAndUnreadTasksPreventCheckpointPublication(): void
    {
        foreach ([[1, 0], [0, 1], [1, 1]] as [$failed, $unread]) {
            $trace = array_slice($this->trace(), 0, 5);
            $trace[4][1] = 'I/O class pass: checked=1 realtime=1 demoted=1 failed='.$failed.' unread='.$unread;
            $trace[] = ['log', '[WARN] I/O class pass not recorded: '.$failed.' task(s) could not be changed and '.$unread.' could not be read; the next update repeats it'];
            $this->assertSame([0, $trace], $this->observe(['result' => ['failed' => $failed, 'unread' => $unread]]));
        }
    }

    public function testDryRunSuppressesBothRecordingAndRetryWarnings(): void
    {
        $trace = array_slice($this->trace(), 0, 5); $trace[2][4] = true;
        $trace[4][1] = 'I/O class pass (dry run): checked=1 realtime=1 demoted=1 failed=1 unread=1';
        $this->assertSame([0, $trace], $this->observe(['dryRun' => true, 'result' => ['failed' => 1, 'unread' => 1]]));
    }

    public function testExceptionsAndErrorsAtEveryStageStillReturnZeroWithTheSameWarning(): void
    {
        foreach (['RuntimeException', 'Error'] as $type) {
            foreach ($this->trace() as $index => $event) {
                $trace = array_slice($this->trace(), 0, $index + 1);
                $trace[] = ['log', '[WARN] I/O class pass failed: '.$type.': checkpoint failure'];
                $this->assertSame([0, $trace], $this->observe(['throwAt' => $index + 1, 'throwType' => $type]));
            }
        }
    }
}
