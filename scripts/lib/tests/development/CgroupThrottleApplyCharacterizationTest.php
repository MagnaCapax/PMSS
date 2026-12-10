<?php
/** Lock directThrottleApply.php reporting and read-clear traces without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class CgroupThrottleApplyCharacterizationTest extends TestCase
{
    private function observe(array $cases, bool $clear = false): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('CgroupThrottleApplyFixture', ['observe']).'require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'.<<<'PHP'
function syslog($level, $message) { observe(['log', $level, $message], null, 'log'); }
function pmssCgroupDirectAudit(...$args) { return observe(array_merge(['audit'], $args), false, 'audit'); }
function is_file($path) { return observe('file', $GLOBALS['case']['exists'] ?? true); }
function file_get_contents($path) { return observe('read', $GLOBALS['case']['held'] ?? '8:0 30'); }
function pmssIopsClearThrottle($path, $device, $dry) { return observe(['clear', $device, $dry], $GLOBALS['case']['result'], 'clear'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/cgroup/directThrottleApply.php', 'CgroupThrottleApplyFixture');
        $script .= '$cases = '.var_export($cases, true).'; $clear = '.var_export($clear, true).';';
        $script .= <<<'PHP'
$rows = [];
$operation = __NAMESPACE__.'\\'.($clear ? 'pmssCgroupIopsReadClear' : 'pmssCgroupThrottleResultLog');
foreach ($cases as $case) {
    $GLOBALS['case'] = $case; $GLOBALS['events'] = []; $written = 7; $errors = 3;
    [$result, $output] = \pmssTestingStdoutCapture($operation, $clear
        ? ['fixtur01', 1001, '8:0', $case['dry'] ?? false, &$written, &$errors, $case['recorded'] ?? null]
        : [$case['result'], 'fixtur01', 1001, 'read', $case['unit'],
            '8:0', 20, 'fixture-source', $case['preview'] ?? false, &$written, &$errors]);
    $rows[] = [$result, $written, $errors, $GLOBALS['events'], $output];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }

    public function testBothUnitsRetainMessagesAuditsCountersAndPreviewBytes(): void
    {
        $cases = $expected = [];
        foreach (['iops' => 'read', 'bps' => 'read-bps'] as $unit => $label) {
            foreach (['write-failed', 'written', 'already-set', 'no-slice', 'dry-run'] as $reason) {
                $cases[] = ['unit' => $unit, 'preview' => true,
                    'result' => ['ok' => $reason !== 'write-failed', 'reason' => $reason, 'cur' => '8:0 10']];
                $events = [];
                if ($reason === 'write-failed') $events[] = ['log', LOG_WARNING, "read-$unit fixtur01 uid=1001: write-failed"];
                if ($reason === 'written') $events = [
                    ['log', LOG_INFO, "read-$unit fixtur01 uid=1001: 8:0 20"],
                    ['audit', 'fixtur01', 1001, 'read_'.$unit, 10, 20, 'fixture-source'],
                ];
                $expected[] = [null, $reason === 'written' ? 8 : 7, $reason === 'write-failed' ? 4 : 3, $events,
                    $reason === 'dry-run' ? '[DRY-RUN] '.str_pad('fixtur01', 20)." uid=1001 $label: 8:0 20\n" : ''];
            }
        }
        // IOPS requires the CLI preview flag, whereas bandwidth also previews an environment-only dry run.
        $cases[] = ['unit' => 'iops', 'result' => ['ok' => true, 'reason' => 'dry-run']];
        $expected[] = [null, 7, 3, [], ''];
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testBudgetReleaseChecksOwnershipBeforeClearingAndKeepsTheRecordedAuditValue(): void
    {
        $written = ['ok' => true, 'reason' => 'written', 'cur' => '8:0 25'];
        $this->assertSame([
            [true, 7, 3, ['file'], ''],
            [true, 7, 3, ['file', 'read'], ''],
            [true, 8, 3, ['file', 'read', ['clear', '8:0', false],
                ['audit', 'fixtur01', 1001, 'read_iops', 30, 0, 'monthly-iops-budget-release']], ''],
            [true, 8, 3, [['clear', '8:0', false],
                ['audit', 'fixtur01', 1001, 'read_iops', 25, 0, 'dynamic-iops-off']], ''],
        ], $this->observe([
            ['recorded' => 30, 'exists' => false], ['recorded' => 30, 'held' => '8:0 20'],
            ['recorded' => 30, 'result' => $written], ['result' => $written],
        ], true));
    }

    public function testClearFailuresAndNoOpsKeepCountersAndDiagnostics(): void
    {
        $cases = $expected = [];
        foreach ([null, 30] as $recorded) {
            foreach (['write-failed', 'already-clear', 'no-slice', 'dry-run'] as $reason) {
                $failed = $reason === 'write-failed';
                $cases[] = ['recorded' => $recorded, 'dry' => true, 'result' => ['ok' => !$failed, 'reason' => $reason]];
                $events = $recorded === null ? [] : ['file', 'read'];
                $events[] = ['clear', '8:0', true];
                if ($failed) $events[] = ['log', LOG_WARNING,
                    'read-iops '.($recorded === null ? 'clear' : 'budget release').' fixtur01 uid=1001: write-failed'];
                $expected[] = [!$failed, 7, $failed ? 4 : 3, $events, ''];
            }
        }
        $this->assertSame($expected, $this->observe($cases, true));
    }

    public function testCronRetainsStrictFlagDispatchAndExitStatus(): void
    {
        $this->pmssAssertRepoFileContainsOrderedStrings('scripts/cron/cgroupIopsLimitApply.php', [
            'declare(strict_types=1);', "require_once __DIR__.'/../lib/cgroup/directIopsCycle.php';",
            "exit(pmssCgroupIopsCycle(in_array('--dry-run', \$argv ?? [], true), in_array('--census', \$argv ?? [], true)));",
        ]);
    }
}
