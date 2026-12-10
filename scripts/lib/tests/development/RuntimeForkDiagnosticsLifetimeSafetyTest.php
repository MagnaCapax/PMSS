<?php
/** Verify directory lifetimes in scripts/lib/runtime/commandDiagnostics.php without host reads. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeForkDiagnosticsLifetimeSafetyTest extends TestCase
{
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
        $rows = $this->observe('$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$entries, $retireAt]) {
    $GLOBALS['retireAt'] = $retireAt;
    $rows[] = scan($entries);
}
echo json_encode($rows);
PHP
        );
        foreach ($cases as $index => [$entries, $retireAt, $reads, $remaining]) {
            $this->assertSame($this->expected('n/a', $reads, false, $remaining), $rows[$index]);
        }
    }

    public function testReadFaultsKeepTheirIdentityAndCloseOnlySurvivingHandles(): void
    {
        $rows = $this->observe(<<<'PHP'
$rows = [];
foreach ([\RuntimeException::class, \Error::class] as $kind) foreach ([null, 1] as $retireAt) {
    $GLOBALS['retireAt'] = $retireAt;
    $GLOBALS['failure'] = new $kind('directory read fault');
    $caught = null;
    try { scan(['17', '99']); } catch (\Throwable $error) { $caught = $error; }
    $rows[] = [$caught === $GLOBALS['failure'], $GLOBALS['events'], $GLOBALS['entries'],
        is_resource($GLOBALS['directory'])];
}
echo json_encode($rows);
PHP
        );
        $pair = [[true, ['open', 'read', 'close'], ['99'], false],
            [true, ['open', 'read'], ['99'], false]];
        $this->assertSame(array_merge($pair, $pair), $rows);
    }

    public function testLiveDirectoryCountsAndNativeEofKeepTheirCleanupOrder(): void
    {
        $cases = [[[], '0', 1, []], [['.', '17', '99', '..'], '2', 5, []],
            [['17', false, '99'], '1', 2, ['99']]];
        $rows = $this->observe('$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$entries]) $rows[] = scan($entries);
echo json_encode($rows);
PHP
        );
        foreach ($cases as $index => [$entries, $count, $reads, $remaining]) {
            $this->assertSame($this->expected($count, $reads, true, $remaining), $rows[$index]);
        }
    }

    /** Intercept acquisition and reads; native memory-stream operations expose stale-handle use. */
    private function observe(string $script): array
    {
        return $this->pmssRunInlinePhpJson(\PMSS\Testing\ProcessFixture\source('ForkLifetimeFixture', ['observe']).<<<'PHP'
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
    unset($GLOBALS['PMSS_LAST_FORK_DIAG_AT'], $GLOBALS['PMSS_LAST_FORK_DIAG_CONTEXT']);
    $GLOBALS['events'] = []; $GLOBALS['entries'] = $entries; $GLOBALS['reads'] = 0;
    $logs = [];
    pmssDumpForkDiagnostics('lifetime-fixture', static function ($line) use (&$logs) { $logs[] = $line; });
    return [array_slice($logs, 1), $GLOBALS['events'], $GLOBALS['entries'], is_resource($GLOBALS['directory'])];
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandDiagnostics.php', 'ForkLifetimeFixture')
            .$script);
    }

    private function expected(string $count, int $reads, bool $closed, array $remaining): array
    {
        $events = array_merge(['open'], array_fill(0, $reads, 'read'), $closed ? ['close'] : [], ['cgroup']);
        return [['[FORK] diag: kernel procs='.$count.' pid_max=n/a threads_max=n/a loadavg=n/a'],
            $events, $remaining, false];
    }
}
