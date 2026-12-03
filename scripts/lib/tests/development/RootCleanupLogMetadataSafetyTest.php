<?php
/** Verify root-cleanup log discovery refuses unavailable metadata without accessing host logs. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RootCleanupLogMetadataSafetyTest extends TestCase
{
    /** Intercept scripts/lib/rootCleanup/collect.php filesystem and iterator boundaries. */
    private function fixture(string $body): array
    {
        $script = <<<'PHP'
namespace RootCleanupLogMetadataFixture;
function record($event, $value) { $GLOBALS['events'][] = $event; return $value; }
function is_dir($path) { return record('directory', true); }
function glob($pattern) { return record('glob', array_keys($GLOBALS['files'])); }
function is_file($path) { return record('file', $GLOBALS['files'][$path]['file'] ?? true); }
function filemtime($path) { return record('mtime', $GLOBALS['files'][$path]['mtime']); }
function filesize($path) { return record('size', $GLOBALS['files'][$path]['size']); }
function realpath($path) { return record('realpath', $GLOBALS['files'][$path]['real'] ?? $path); }
function pmssSafeRootCleanupIsRotatedLog($path) { return record('rotated', true); }
function pmssSafeRootCleanupIsDeletableFile($path) { return record('guard', $GLOBALS['files'][$path]['allowed'] ?? true); }
class FilesystemIterator { const SKIP_DOTS = \FilesystemIterator::SKIP_DOTS; }
class RecursiveDirectoryIterator extends \ArrayIterator {
    public function __construct($path, $flags) {
        $rows = [];
        foreach (array_keys($GLOBALS['files']) as $path) $rows[] = new FileInfo($path);
        parent::__construct($rows);
    }
}
class RecursiveIteratorIterator extends \IteratorIterator {
    const LEAVES_ONLY = \RecursiveIteratorIterator::LEAVES_ONLY;
    const CATCH_GET_CHILD = \RecursiveIteratorIterator::CATCH_GET_CHILD;
    public function __construct($iterator, $mode, $flags) { parent::__construct($iterator); }
}
class FileInfo {
    private $path;
    public function __construct($path) { $this->path = $path; }
    public function isFile() { return is_file($this->path); }
    public function getPathname() { return $this->path; }
    public function getMTime() { return $this->metadata('mtime'); }
    public function getSize() { return $this->metadata('size'); }
    private function metadata($key) {
        $value = $key === 'mtime' ? filemtime($this->path) : filesize($this->path);
        if ($value instanceof \Throwable) throw $value;
        return $value;
    }
}
function collect($kind, $fields) {
    $path = $kind === 'atop' ? '/var/log/atop/atop_fixture' : '/var/log/fixture.log.1';
    $GLOBALS['files'] = [$path => $fields]; $GLOBALS['events'] = [];
    $result = $kind === 'atop' ? pmssSafeRootCleanupCollectAtopLogs(1, 100000)
        : pmssSafeRootCleanupCollectRotatedLogs(1, 100000);
    return [$result, $GLOBALS['events'], $path];
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/rootCleanup/collect.php',
            'RootCleanupLogMetadataFixture');
        return $this->pmssRunInlinePhpJson($script.$body);
    }

    /** An unusable timestamp cannot reach path authorization or size lookup. */
    public function testMalformedModificationTimesNeverAdmitCandidates(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach (['rotated', 'atop'] as $kind) {
    foreach ([false, null, true, '', '0', '13600', 0.0, -1.0, [], new \stdClass(), INF, NAN] as $mtime) {
        [$result, $events] = collect($kind, ['mtime' => $mtime, 'size' => 5]);
        $rows[] = [$result, $events];
    }
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(24, count($rows));
        foreach ($rows as $index => [$result, $events]) {
            $this->assertSame([], $result);
            $this->assertSame($index < 12 ? ['directory', 'file', 'rotated', 'mtime'] : ['glob', 'file', 'mtime'], $events);
        }
    }

    /** Failed sizes must not enter deletion maps as false, negative or coerced byte counts. */
    public function testMalformedSizesNeverAdmitCandidates(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach (['rotated', 'atop'] as $kind) {
    foreach ([false, null, true, '', '5', 5.0, -1, [], new \stdClass(), INF, NAN] as $size) {
        [$result, $events] = collect($kind, ['mtime' => 1, 'size' => $size]);
        $rows[] = [$result, end($events)];
    }
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(array_fill(0, 22, [[], 'size']), $rows);
    }

    /** A disappearing rotated log is skipped while the following log is still discovered. */
    public function testMetadataExceptionsDoNotAbortRemainingDiscovery(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach (['mtime', 'size'] as $field) {
    $bad = ['mtime' => 1, 'size' => 5]; $bad[$field] = new \RuntimeException('fixture metadata unavailable');
    $GLOBALS['files'] = ['/var/log/fixture.log.1' => $bad, '/var/log/fixture.log.2' => ['mtime' => 1, 'size' => 9]];
    $GLOBALS['events'] = [];
    $rows[] = pmssSafeRootCleanupCollectRotatedLogs(1, 100000);
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(array_fill(0, 2, ['/var/log/fixture.log.2' => 9]), $rows);
    }

    /** Keep zero sizes, pre-epoch stamps, the inclusive cutoff and existing path refusals. */
    public function testValidMetadataRetainsAgeAndPathBoundaries(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach (['rotated', 'atop'] as $kind) {
    foreach ([[-1, 0], [0, 5], [13600, PHP_INT_MAX], [13601, 5]] as [$mtime, $size]) {
        [$result, $events, $path] = collect($kind, ['mtime' => $mtime, 'size' => $size]);
        $rows[] = $result === ($mtime <= 13600 ? [$path => $size] : []);
    }
    foreach ([['file' => false], ['allowed' => false, 'real' => '/var/log/other']] as $fields) {
        [$result] = collect($kind, $fields + ['mtime' => 1, 'size' => 5]);
        $rows[] = $result === [];
    }
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(array_fill(0, 12, true), $rows);
    }
}
