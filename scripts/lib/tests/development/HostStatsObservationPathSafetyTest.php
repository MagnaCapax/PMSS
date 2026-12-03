<?php
/** Verify kernel-observation path refusals and forwarding without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/diskIostat.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class HostStatsObservationPathSafetyTest extends TestCase
{
    private const PSI = "some avg10=0 avg300=4.25\nfull avg300=0.567\n";
    private const CONTENTION = ['psiSomeAvg300' => 4.25, 'procsBlocked' => 0,
        'dirtyKb' => 128, 'writebackKb' => 0, 'mdSyncActive' => true];

    public function testUnusablePsiSelectorsNeverReachReadabilityOrContentProbes(): void
    {
        $cases = $expected = [];
        // Even a readable-looking fixture must not rescue a corrupt selector.
        foreach ($this->unusablePaths() as $path) {
            foreach (['text', 'number'] as $kind) {
                $cases[] = ['kind' => $kind, 'paths' => [$path]];
                $expected[] = [$kind === 'text' ? 'na' : null, []];
            }
        }
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testValidPsiSelectorsRetainBytesReadOrderAndUnavailableResults(): void
    {
        $cases = $expected = [];
        foreach (['/proc/pressure/io', '/fixture/with spaces', "relative'quote", '0', '/', " \t "] as $path) {
            foreach (['text', 'number'] as $kind) {
                foreach (['ok', 'unreadable', 'missing'] as $state) {
                    $cases[] = ['kind' => $kind, 'paths' => [$path], 'state' => $state];
                    $events = [['readable', $path]];
                    if ($state !== 'unreadable') $events[] = [$kind === 'text' ? 'read' : 'file', $path];
                    $expected[] = [$state === 'ok' ? ($kind === 'text' ? '0.0/na/na/4.3/na/0.6/na/na' : 0.567)
                        : ($kind === 'text' ? 'na' : null), $events];
                }
            }
        }
        $cases[] = ['kind' => 'number', 'paths' => []];
        $expected[] = [0.567, [['readable', '/proc/pressure/io'], ['file', '/proc/pressure/io']]];
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testUnusableProcRootsCannotSelectRootLevelFiles(): void
    {
        $cases = [];
        foreach ($this->unusablePaths() as $path) $cases[] = ['kind' => 'contention', 'paths' => [$path]];
        $this->assertSame(array_fill(0, count($cases), [array_fill_keys(array_keys(self::CONTENTION), null), []]),
            $this->observe($cases));
    }

    public function testValidProcRootsRetainConcatenationAndFieldOrder(): void
    {
        $cases = $expected = [];
        // Preserve caller-supplied slashes and relative selectors without normalization.
        foreach (['/proc', '/fixture/proc///', 'relative', '/', '0', " \t "] as $root) {
            foreach (['ok', 'missing'] as $state) {
                $cases[] = ['kind' => 'contention', 'paths' => [$root], 'state' => $state];
                $expected[] = [$state === 'ok' ? self::CONTENTION : array_fill_keys(array_keys(self::CONTENTION), null),
                    [['read', $root.'/pressure/io'], ['read', $root.'/stat'], ['read', $root.'/mdstat'], ['memory', $root.'/meminfo']]];
            }
        }
        $cases[] = ['kind' => 'contention', 'paths' => []];
        $expected[] = [self::CONTENTION, [['read', '/proc/pressure/io'], ['read', '/proc/stat'],
            ['read', '/proc/mdstat'], ['memory', '/proc/meminfo']]];
        $this->assertSame($expected, $this->observe($cases));
    }

    public function testAnyUnusableJournalSelectorRefusesBeforeTheFirstRead(): void
    {
        $cases = [];
        foreach ($this->unusablePaths() as $path) {
            // Every argument is checked before mountinfo, including later path failures.
            foreach ([0, 1, 2] as $index) {
                $paths = ['/fixture/mountinfo', '/fixture/sys', '/fixture/journal'];
                $paths[$index] = $path;
                $cases[] = ['kind' => 'journal', 'paths' => $paths];
            }
        }
        $this->assertSame(array_fill(0, count($cases), ['na', []]), $this->observe($cases));
    }

    public function testValidJournalSelectorsRetainBytesAndProbeOrder(): void
    {
        $cases = $expected = [];
        foreach (['/fixture', 'relative', '/', '0', "space 'quote\t"] as $root) {
            $cases[] = ['kind' => 'journal', 'paths' => [$root.'/mounts', $root.'/sys/', $root.'/journal/']];
            $expected[] = ['0/0/na/na/na/na/na/na/na', [['read', $root.'/mounts'],
                ['link', $root.'/sys//9:1'], ['scan', $root.'/journal/'], ['read', $root.'/journal//md1-8/info']]];
        }
        $cases[] = ['kind' => 'journal', 'paths' => []];
        $expected[] = ['0/0/na/na/na/na/na/na/na', [['read', '/proc/self/mountinfo'],
            ['link', '/sys/dev/block/9:1'], ['scan', '/proc/fs/jbd2'], ['read', '/proc/fs/jbd2/md1-8/info']]];
        $this->assertSame($expected, $this->observe($cases));
    }

    private function unusablePaths(): array
    {
        return ['', "\0", "\0/fixture/proc", "/fixture/pr\0oc", "/fixture/proc\0", "/fixture/proc\0ignored"];
    }

    /** Intercept scripts/lib/systemStats/observe.php and scripts/lib/diskIostat/observe.php acquisition. */
    private function observe(array $cases): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('HostStatsObservationPathFixture', ['observe']);
        $script .= 'require '.var_export(dirname(__DIR__, 2).'/diskIostat.php', true).';';
        $script .= '$GLOBALS["psi"] = '.var_export(self::PSI, true).';'.<<<'PHP'
function is_readable($path) { return observe(['readable', $path], ($GLOBALS['case']['state'] ?? 'ok') !== 'unreadable'); }
function file_get_contents($path) { return observe(['file', $path], ($GLOBALS['case']['state'] ?? 'ok') === 'missing' ? false : $GLOBALS['psi']); }
function pmssReadRegularFileContents($path) {
    $value = $GLOBALS['psi'];
    if ($GLOBALS['case']['kind'] === 'journal') $value = count($GLOBALS['events']) === 0
        ? "48 29 9:1 / /home rw - ext4 /dev/md1 rw\n" : "0 transactions (0 requested), each up to 1 blocks\n";
    if (basename($path) === 'stat') $value = "procs_blocked 0\n";
    if (basename($path) === 'mdstat') $value = "resync = 2.5%\n";
    return observe(['read', $path], ($GLOBALS['case']['state'] ?? 'ok') === 'missing' ? null : $value);
}
function pmssProcMeminfoFieldsRead($path) {
    return observe(['memory', $path], ($GLOBALS['case']['state'] ?? 'ok') === 'missing' ? [] : ['Dirty' => 128, 'Writeback' => 0]);
}
function readlink($path) { return observe(['link', $path], '../../devices/md1'); }
function scandir($path) { return observe(['scan', $path], ['.', '..', 'md1-8']); }
PHP;
        // The real parsers and path guard remain active; only acquisition is replaced.
        $script .= \pmssTestingFunctionExports(['pmssSystemStatsPsiRead', 'pmssDiskIostatReadPsiFullAvg300',
            'pmssDiskIostatReadContention', 'pmssSystemStatsJbd2HomeRead'], 'HostStatsObservationPathFixture');
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as $case) {
    $GLOBALS['case'] = $case; $GLOBALS['events'] = [];
    $functions = ['text' => 'pmssSystemStatsPsiRead', 'number' => 'pmssDiskIostatReadPsiFullAvg300',
        'contention' => 'pmssDiskIostatReadContention', 'journal' => 'pmssSystemStatsJbd2HomeRead'];
    $function = __NAMESPACE__.'\\'.$functions[$case['kind']];
    $value = $function(...$case['paths']);
    $rows[] = [$value, $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        return $this->pmssRunInlinePhpJson($script);
    }
}
