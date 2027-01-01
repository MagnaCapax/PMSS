<?php
/** Verify process lifetimes in scripts/lib/runtime/commandTimeout.php without real signals or sleeps. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

final class RuntimeCommandTimeoutLifetimeSafetyTest extends CaseRowsTestCase
{
    public function testRetiredStatusCannotAuthorizeGroupLookup(): void
    {
        $this->assertSame([[0, ['status'], false, true],
            [41001, ['status', 'pgid'], true, true]], $this->runCases([
                ['leader', 'status'], ['leader', ''],
            ]));
    }

    public function testRetiredGroupSignalSkipsChildFallbackForBothSignals(): void
    {
        $cases = $expected = [];
        foreach (['term', 'kill'] as $operation) foreach ([false, true] as $success) {
            $cases[] = [$operation, 'group', true, $success];
            $expected[] = [null, [$operation === 'term' ? 'group-15' : 'group-9'], false, true];
        }
        $this->assertSame($expected, $this->runCases($cases));
    }

    public function testRetirementStopsPollingWithoutSleepingOrEscalating(): void
    {
        $this->assertSame(array_map(static function (array $trace): array {
            return ['SIGTERM', $trace, false, true];
        }, [['status'], ['status', 'pgid'], ['status', 'pgid', 'group-15'],
            ['status', 'pgid', 'group-15'], ['status', 'pgid', 'group-15', 'child-15'],
            ['status', 'pgid', 'group-15', 'poll'], ['status', 'pgid', 'group-15', 'poll']]), $this->runCases([
                ['timeout', 'status'], ['timeout', 'pgid'], ['timeout', 'group'],
                ['timeout', 'group', true, false], ['timeout', 'child', true, false],
                ['timeout', 'poll'], ['timeout', 'poll', false],
            ]));
    }

    public function testLiveChildrenKeepSignalFallbackPollingAndEscalation(): void
    {
        $this->assertSame([
            [null, ['group-15', 'child-15'], true, true],
            [null, ['group-9', 'child-9'], true, true],
            ['SIGTERM', ['status', 'pgid', 'group-15', 'poll'], true, true],
            ['SIGKILL', ['status', 'pgid', 'group-15', 'poll', 'sleep', 'group-9'], true, true],
            ['SIGKILL', ['status', 'pgid', 'group-15', 'child-15', 'poll', 'sleep', 'group-9', 'child-9'], true, true],
        ], $this->runCases([['term', '', true, false], ['kill', '', true, false],
            ['timeout', '', false], ['timeout', ''], ['timeout', '', true, false]]));
    }

    public function testObservationThrowablesKeepTheirIdentityAfterRetirement(): void
    {
        $cases = $expected = [];
        foreach (['RuntimeException', 'Error'] as $kind) {
            foreach (['status', 'pgid', 'group', 'child', 'poll'] as $stage) {
                $cases[] = ['timeout', $stage, true, false, $kind];
                $trace = ['status'];
                if ($stage !== 'status') $trace[] = 'pgid';
                if (!in_array($stage, ['status', 'pgid'], true)) $trace[] = 'group-15';
                if (in_array($stage, ['child', 'poll'], true)) $trace[] = 'child-15';
                if ($stage === 'poll') $trace[] = 'poll';
                $expected[] = [null, $trace, false, true];
            }
        }
        $this->assertSame($expected, $this->runCases($cases));
    }

    /** Retired children cannot reach armed later signals or probes; the next child keeps normal escalation. */
    public function testPendingFaultsAfterRetirementStayUnreachedAndFreshChildrenRecover(): void
    {
        $cases = $expected = [];
        $all = ['status', 'pgid', 'group-15', 'child-15', 'poll', 'sleep', 'group-9', 'child-9'];
        foreach (['status', 'pgid', 'group', 'child', 'poll', 'sleep'] as $index => $stage) {
            $trace = array_slice($all, 0, $index + 1);
            foreach ([null, 'RuntimeException', 'Error'] as $kind) {
                foreach (['RuntimeException', 'Error'] as $laterKind) {
                    $cases[] = ['timeout', $stage, true, false, $kind, array_slice($all, $index + 1), $laterKind];
                    $expected[] = [$kind === null ? ($stage === 'sleep' ? 'SIGKILL' : 'SIGTERM') : null,
                        $trace, false, true];
                    $cases[] = ['timeout', '', true, false];
                    $expected[] = ['SIGKILL', $all, true, true];
                }
            }
        }
        $this->assertSame($expected, $this->runCases($cases));
    }

    /** Memory streams model process ownership; every OS operation is intercepted. */
    private function runCases(array $cases): array
    {
        return $this->pmssRunCaseRowsFixture($this->pmssObservationFixture('TimeoutLifetimeFixture',
            'scripts/lib/runtime/commandTimeout.php', <<<'PHP'
function get_resource_type($handle) {
    return $handle === $GLOBALS['process'] ? 'process' : \get_resource_type($handle);
}
function function_exists($name) { return true; }
function step($stage, $result, $event = null) {
    $GLOBALS['events'][] = $event ?? $stage;
    if (isset($GLOBALS['pending'][$event ?? $stage])) throw $GLOBALS['pending'][$event ?? $stage];
    if ($stage === $GLOBALS['retire']) {
        \fclose($GLOBALS['process']);
        if ($GLOBALS['failure'] !== null) throw $GLOBALS['failure'];
    }
    return $result;
}
function proc_get_status($process) {
    if (!\is_resource($process)) throw new \RuntimeException('Retired status probe');
    return step(++$GLOBALS['statuses'] === 1 ? 'status' : 'poll',
        ['pid' => 41001, 'running' => $GLOBALS['running']]);
}
function posix_getpgid($pid) { return step('pgid', $pid); }
function posix_kill($pid, $signal) { return step('group', $GLOBALS['success'], 'group-'.$signal); }
function proc_terminate($process, $signal) {
    if (!\is_resource($process)) throw new \RuntimeException('Retired child signal');
    return step('child', true, 'child-'.$signal);
}
function microtime($asFloat) { return [100.0, 100.1, 101.1][min($GLOBALS['ticks']++, 2)]; }
function usleep($usec) { step('sleep', null); }
PHP
        ), $cases, <<<'PHP'
    [$operation, $retire] = $case;
    $running = $case[2] ?? true; $success = $case[3] ?? true;
    $kind = $case[4] ?? null;
    $failure = $kind === null ? null : new $kind('fixture fault');
    $laterKind = $case[6] ?? 'RuntimeException';
    $pending = array_fill_keys($case[5] ?? [], new $laterKind('pending boundary fault'));
    $events = []; $statuses = $ticks = 0;
    $process = \fopen('php://memory', 'w+');
    [$function, $arguments] = $operation === 'leader' ? ['pmssCommandProcessGroupLeaderPid', [$process]]
        : ($operation === 'timeout' ? ['pmssCommandTimeoutTerminate', [$process, 1]]
            : ['pmssCommandSignalChildOrGroup', [$process, 41001, $operation === 'term' ? 15 : 9]]);
    [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\'.$function, $arguments);
    $rows[] = [$result, $events, \is_resource($process), $caught === $failure];
    if (\is_resource($process)) \fclose($process);
PHP);
    }
}
