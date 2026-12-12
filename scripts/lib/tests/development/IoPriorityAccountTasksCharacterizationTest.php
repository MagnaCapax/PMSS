<?php
/** Lock account-task UID policy, numeric discovery and ionice command bytes without invoking commands. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/update/ioPriorityAccountPolicy.php';

final class IoPriorityAccountTasksCharacterizationTest extends TestCase
{
    /** Exercise scripts/lib/update/ioPriorityAccountTasks.php with in-memory directory and command observations. */
    private function observe(string $helper, array $scenario): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('PMSS\\IoPriorityTasksFixture', ['observe', 'operationObserve']).<<<'PHP'
function pmssDirectoryEntriesRead($path) { return observe(['list', $path], $GLOBALS['scenario']['entries'], 'list'); }
function exec($command, &$output, &$rc) {
    observe([$command, $output, $rc], null, 'exec');
    $output = $GLOBALS['scenario']['output']; $rc = $GLOBALS['scenario']['rc'];
}
PHP;
        $script .= 'require '.var_export($this->pmssRepoPath('scripts/lib/runtime/commandShell.php'), true).';'
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/update/ioPriorityAccountTasks.php', 'PMSS\\IoPriorityTasksFixture')
            .'$GLOBALS["scenario"] = '.var_export($scenario, true).';'
            .'echo json_encode(operationObserve(__NAMESPACE__.'.var_export('\\'.$helper, true).', '
            .'['.var_export($helper === 'pmssIoPriorityNumericEntries' ? '/fixture/proc' : 4000, true).']));';
        $run = $this->pmssExecInlinePhpWithTempStderr($script);
        $this->assertSame(0, $run['result']['rc'], $this->pmssReadFileOrEmpty($run['stderrPath']));
        return $this->pmssDecodeJsonArray($run['result']['output']);
    }

    public function testNumericEntriesRetainSortingDuplicatesAndEmptyFallbacks(): void
    {
        foreach ([
            [['20', '.', '003', '3', '2x', '-1', '0', 'self', ''], [0, 3, 3, 20]],
            [[], []], [false, []], [null, []], [['self', '..'], []],
        ] as [$entries, $expected]) {
            $this->assertSame([$expected, [['list', '/fixture/proc']]], $this->observe('pmssIoPriorityNumericEntries', ['entries' => $entries]));
        }
    }

    public function testIoniceCommandsKeepOneTaskArgumentsRedirectionAndRcSemantics(): void
    {
        foreach ([0, 1, 2, 127, -1] as $rc) {
            $scenario = ['rc' => $rc, 'output' => ['realtime: prio 2', 'extra line']];
            $this->assertSame([$rc === 0 ? "realtime: prio 2\nextra line" : null,
                [["ionice '-p' '4000' 2>/dev/null", [], 1]]], $this->observe('pmssIoPriorityIoniceRead', $scenario));
            $this->assertSame([$rc === 0, [["ionice '-c' '2' '-n' '4' '-p' '4000' 2>&1", [], 1]]],
                $this->observe('pmssIoPriorityIoniceSet', $scenario));
        }
        $this->assertSame(['', [["ionice '-p' '4000' 2>/dev/null", [], 1]]],
            $this->observe('pmssIoPriorityIoniceRead', ['rc' => 0, 'output' => []]));
    }

    public function testEveryUidPositionMustMeetTheUnchangedFloor(): void
    {
        // scripts/lib/update/ioPriorityAccountPolicy.php preserves the four-field parser and task exclusions.
        foreach ([1000, 1001, PHP_INT_MAX] as $uid) {
            $status = "PPid: 1000\nUid: {$uid} {$uid} {$uid} {$uid}\n";
            $this->assertSame([$uid, $uid, $uid, $uid], \pmssIoPriorityStatusUids($status));
            $this->assertTrue(\pmssIoPriorityStatusIsAccountTask($status, 4000));
            foreach ([0, 1, 2] as $tid) $this->assertFalse(\pmssIoPriorityStatusIsAccountTask($status, $tid));
        }
        foreach ([0, 1, 33, 999] as $uid) {
            for ($slot = 0; $slot < 4; $slot++) {
                $uids = [1000, 1000, 1000, 1000]; $uids[$slot] = $uid;
                $this->assertFalse(\pmssIoPriorityStatusIsAccountTask("PPid: 1000\nUid: ".implode(' ', $uids)."\n", 4000));
            }
        }
    }

    public function testMalformedStatusAndKernelThreadsStayExcluded(): void
    {
        foreach (['', "Uid: 1000 1000 1000\n", "Uid: 1000 1000 1000 -1\n", "Uid: 1000 1000 1000 1.0\n", "Uid: 1000 1000 1000 1000x\n"] as $status) {
            $this->assertSame(null, \pmssIoPriorityStatusUids($status));
            $this->assertFalse(\pmssIoPriorityStatusIsAccountTask("PPid: 1000\n".$status, 4000));
        }
        foreach (['', 'PPid: unknown', 'PPid: 2'] as $parent) {
            $this->assertFalse(\pmssIoPriorityStatusIsAccountTask($parent."\nUid: 1000 1000 1000 1000\n", 4000));
        }
    }
}
