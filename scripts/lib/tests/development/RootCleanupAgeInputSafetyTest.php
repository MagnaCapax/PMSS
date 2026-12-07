<?php
/** Verify root-cleanup age guards and exact cutoff boundaries without host log access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class RootCleanupAgeInputSafetyTest extends TestCase
{
    /** Intercept scripts/lib/rootCleanup/collect.php discovery and metadata reads. */
    private function fixture(string $body): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('RootCleanupAgeInputFixture', ['operationObserve'])
            .\pmssTestingDirectoryIteratorSource('[new FileInfo()]', "observe('open', null);").<<<'PHP'
function observe($event, $value) { $GLOBALS['events'][] = $event; return $value; }
function is_dir($path) { return observe('directory', true); }
function glob($pattern) { return observe('glob', [$GLOBALS['path']]); }
function is_file($path) { return observe('file', true); }
function filemtime($path) { return observe('mtime', $GLOBALS['mtime']); }
function filesize($path) { return observe('size', 9); }
function realpath($path) { return observe('realpath', $path); }
function pmssSafeRootCleanupIsRotatedLog($path) { return observe('rotated', true); }
function pmssSafeRootCleanupIsDeletableFile($path) { return observe('guard', true); }
class FileInfo {
    public function isFile() { return is_file($GLOBALS['path']); }
    public function getPathname() { return $GLOBALS['path']; }
    public function getMTime() { return filemtime($GLOBALS['path']); }
    public function getSize() { return filesize($GLOBALS['path']); }
}
function collect($kind, $days, $now, $mtime = 0) {
    $GLOBALS['path'] = $kind === 'atop' ? '/var/log/atop/atop_fixture' : '/var/log/fixture.log.1';
    $GLOBALS['mtime'] = $mtime;
    return operationObserve(__NAMESPACE__.'\\'.($kind === 'atop'
        ? 'pmssSafeRootCleanupCollectAtopLogs' : 'pmssSafeRootCleanupCollectRotatedLogs'), [$days, $now]);
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/rootCleanup/collect.php',
            'RootCleanupAgeInputFixture');
        return $this->pmssRunInlinePhpJson($script.$body);
    }

    /** Reversed retention and overflowing multiplication/subtraction stop before discovery. */
    public function testUnusableAgeInputsSkipAllFilesystemOperations(): void
    {
        $cases = [[-1, 100000], [-2, 100000], [PHP_INT_MIN, 100000],
            [PHP_INT_MAX, 100000], [intdiv(PHP_INT_MAX, 86400) + 1, PHP_INT_MAX],
            [1, PHP_INT_MIN], [1, PHP_INT_MIN + 86399]];
        $this->assertSame(array_fill(0, 2 * count($cases), [[], []]), $this->fixture('$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach (['rotated', 'atop'] as $kind) {
    foreach ($cases as [$days, $now]) {
        $rows[] = collect($kind, $days, $now);
    }
}
echo json_encode($rows);
PHP
        ));
    }

    /** Keep inclusive cutoffs, zero retention, pre-epoch stamps and both integer extremes. */
    public function testExactCutoffsRetainCandidatesAndProbeOrder(): void
    {
        $cases = $expected = [];
        $maxDays = intdiv(PHP_INT_MAX, 86400);
        foreach (['rotated', 'atop'] as $kind) {
            $path = $kind === 'atop' ? '/var/log/atop/atop_fixture' : '/var/log/fixture.log.1';
            $prefix = $kind === 'atop' ? ['glob', 'file', 'mtime']
                : ['directory', 'open', 'file', 'rotated', 'mtime'];
            foreach ([[1, 100000, 13600], [0, 0, 0], [1, 0, -86400],
                [0, PHP_INT_MIN, PHP_INT_MIN], [1, PHP_INT_MIN + 86400, PHP_INT_MIN],
                [0, PHP_INT_MAX, PHP_INT_MAX], [$maxDays, PHP_INT_MAX, PHP_INT_MAX - $maxDays * 86400]] as [$days, $now, $cutoff]) {
                foreach (array_unique([$cutoff, $cutoff === PHP_INT_MIN ? $cutoff : $cutoff - 1,
                    $cutoff === PHP_INT_MAX ? $cutoff : $cutoff + 1]) as $mtime) {
                    $cases[] = [$kind, $days, $now, $mtime];
                    $eligible = $mtime <= $cutoff;
                    $expected[] = [$eligible ? [$path => 9] : [], $eligible
                        ? array_merge($prefix, [$kind === 'atop' ? 'realpath' : 'guard', 'size']) : $prefix];
                }
            }
        }
        $this->assertSame($expected, $this->fixture('$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$kind, $days, $now, $mtime]) $rows[] = collect($kind, $days, $now, $mtime);
echo json_encode($rows);
PHP
        ));
    }
}
