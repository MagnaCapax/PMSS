<?php
/** Verify root-cleanup age guards and exact cutoff boundaries without host log access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RootCleanupAgeInputSafetyTest extends TestCase
{
    /** Intercept scripts/lib/rootCleanup/collect.php discovery and metadata reads. */
    private function fixture(string $body): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('RootCleanupAgeInputFixture', ['operationObserve']).<<<'PHP'
function observe($event, $value) { $GLOBALS['events'][] = $event; return $value; }
function is_dir($path) { return observe('directory', true); }
function glob($pattern) { return observe('glob', [$GLOBALS['path']]); }
function is_file($path) { return observe('file', true); }
function filemtime($path) { return observe('mtime', $GLOBALS['mtime']); }
function filesize($path) { return observe('size', 9); }
function realpath($path) { return observe('realpath', $path); }
function pmssSafeRootCleanupIsRotatedLog($path) { return observe('rotated', true); }
function pmssSafeRootCleanupIsDeletableFile($path) { return observe('guard', true); }
class FilesystemIterator { const SKIP_DOTS = \FilesystemIterator::SKIP_DOTS; }
class RecursiveDirectoryIterator extends \ArrayIterator {
    public function __construct($path, $flags) {
        observe('open', null); parent::__construct([new FileInfo()]);
    }
}
class RecursiveIteratorIterator extends \IteratorIterator {
    const LEAVES_ONLY = \RecursiveIteratorIterator::LEAVES_ONLY;
    const CATCH_GET_CHILD = \RecursiveIteratorIterator::CATCH_GET_CHILD;
    public function __construct($iterator, $mode, $flags) { parent::__construct($iterator); }
}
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
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach (['rotated', 'atop'] as $kind) {
    foreach ([[-1, 100000], [-2, 100000], [PHP_INT_MIN, 100000],
        [PHP_INT_MAX, 100000], [intdiv(PHP_INT_MAX, 86400) + 1, PHP_INT_MAX],
        [1, PHP_INT_MIN], [1, PHP_INT_MIN + 86399]] as [$days, $now]) {
        $rows[] = collect($kind, $days, $now);
    }
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(array_fill(0, 14, [[], []]), $rows);
    }

    /** Keep inclusive cutoffs, zero retention, pre-epoch stamps and both integer extremes. */
    public function testExactCutoffsRetainCandidatesAndProbeOrder(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
$maxDays = intdiv(PHP_INT_MAX, 86400);
foreach (['rotated', 'atop'] as $kind) {
    foreach ([[1, 100000, 13600], [0, 0, 0], [1, 0, -86400],
        [0, PHP_INT_MIN, PHP_INT_MIN], [1, PHP_INT_MIN + 86400, PHP_INT_MIN],
        [0, PHP_INT_MAX, PHP_INT_MAX], [$maxDays, PHP_INT_MAX, PHP_INT_MAX - $maxDays * 86400]] as [$days, $now, $cutoff]) {
        foreach (array_unique([$cutoff, $cutoff === PHP_INT_MIN ? $cutoff : $cutoff - 1,
            $cutoff === PHP_INT_MAX ? $cutoff : $cutoff + 1]) as $mtime) {
            [$result, $events] = collect($kind, $days, $now, $mtime);
            $rows[] = [$kind, $mtime <= $cutoff, $result, $events];
        }
    }
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(36, count($rows));
        foreach ($rows as [$kind, $eligible, $result, $events]) {
            $path = $kind === 'atop' ? '/var/log/atop/atop_fixture' : '/var/log/fixture.log.1';
            $expectedEvents = $kind === 'atop' ? ['glob', 'file', 'mtime']
                : ['directory', 'open', 'file', 'rotated', 'mtime'];
            if ($eligible) $expectedEvents = array_merge($expectedEvents,
                [$kind === 'atop' ? 'realpath' : 'guard', 'size']);
            $this->assertSame([$eligible ? [$path => 9] : [], $expectedEvents], [$result, $events]);
        }
    }
}
