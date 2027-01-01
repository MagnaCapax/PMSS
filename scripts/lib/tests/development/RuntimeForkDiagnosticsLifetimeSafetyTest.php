<?php
/** Verify directory lifetimes in scripts/lib/runtime/commandDiagnostics.php without host reads. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';
require_once __DIR__.'/../../testing/TextContainerEvidenceTestTrait.php';

class RuntimeForkDiagnosticsLifetimeSafetyTest extends CaseRowsTestCase
{
    use TextContainerEvidenceTestTrait;
    public function testRetiredDirectoriesDiscardCountsWithoutAnotherReadOrClose(): void
    {
        $cases = [
            [[], 1, 1, []],
            [['17', '99'], 1, 1, ['99']],
            [['17', '99', '101'], 2, 2, ['101']],
            [['17'], 2, 2, []],
            [[null, '99'], 1, 1, ['99']],
            [['17', "\0", '99'], 2, 2, ['99']],
        ];
        $rows = $this->pmssRunCaseRowsFixture($this->observe(), $cases, <<<'PHP'
    [$entries, $retireAt] = $case;
    $rows[] = scan($entries);
PHP);
        foreach ($cases as $index => [$entries, $retireAt, $reads, $remaining]) {
            $this->assertSame($this->expected('n/a', $reads, false, $remaining), $rows[$index]);
        }
    }

    public function testReadFaultsKeepTheirIdentityAndCloseOnlySurvivingHandles(): void
    {
        $this->assertSame(array_merge(...array_fill(0, 2, [[true, ['open', 'read', 'close'], ['99'], false],
            [true, ['open', 'read'], ['99'], false]])), $this->pmssRunObservationRowsFixture($this->observe(), <<<'PHP'
foreach (\pmssTestingFaults('directory read fault') as $GLOBALS['failure']) foreach ([null, 1] as $retireAt) {
    [, $caught] = pmssTestingOperationCapture(__NAMESPACE__.'\\scan', [['17', '99']]);
    $rows[] = [$caught === $GLOBALS['failure'], $GLOBALS['events'], $GLOBALS['entries'],
        is_resource($GLOBALS['directory'])];
}
PHP));
    }

    public function testLiveDirectoryCountsAndNativeEofKeepTheirCleanupOrder(): void
    {
        $cases = [[[], '0', 1, []], [['.', '17', '99', '..'], '2', 5, []],
            [['17', false, '99'], '1', 2, ['99']]];
        $rows = $this->pmssRunCaseRowsFixture($this->observe(), $cases, <<<'PHP'
    [$entries] = $case;
    $rows[] = scan($entries);
PHP);
        foreach ($cases as $index => [$entries, $count, $reads, $remaining]) {
            $this->assertSame($this->expected($count, $reads, true, $remaining), $rows[$index]);
        }
    }

    /** Intercept acquisition and reads; native memory-stream operations expose stale-handle use. */
    private function observe(): string
    {
        return $this->pmssObservationFixture('ForkLifetimeFixture', 'scripts/lib/runtime/commandDiagnostics.php',
            'require_once '.var_export(__DIR__.'/RuntimeForkDiagnosticsFixture.php', true).';'
            .'require_once '.var_export(__DIR__.'/../../testing/processFailureFixture.php', true).';'.<<<'PHP'
function opendir($path) { return $GLOBALS['directory'] = observe('open', \fopen('php://memory', 'w+')); }
function readdir($handle) {
    \ftell($handle);
    $entry = observe('read', $GLOBALS['entries'] === [] ? false : array_shift($GLOBALS['entries']));
    if (++$GLOBALS['reads'] === ($GLOBALS['retireAt'] ?? null)) \fclose($handle);
    if (($GLOBALS['failure'] ?? null) !== null) throw $GLOBALS['failure'];
    return $entry;
}
function closedir($handle) { observe('close'); \fclose($handle); }
function is_readable($path) { return false; }
function pmssCgroupSelfPath() { return observe('cgroup', ''); }
function scan(array $entries): array {
    $GLOBALS['events'] = []; $GLOBALS['entries'] = $entries; $GLOBALS['reads'] = 0;
    return [\pmssTestingForkDiagnosticsCapture(__NAMESPACE__.'\\pmssDumpForkDiagnostics', 'lifetime-fixture'),
        $GLOBALS['events'], $GLOBALS['entries'], is_resource($GLOBALS['directory'])];
}
PHP
            , ['observe']);
    }

    private function expected(string $count, int $reads, bool $closed, array $remaining): array
    {
        return [['[FORK] diag: kernel procs='.$count.' pid_max=n/a threads_max=n/a loadavg=n/a'],
            array_merge(['open'], array_fill(0, $reads, 'read'), $closed ? ['close'] : [], ['cgroup']), $remaining, false];
    }
}
