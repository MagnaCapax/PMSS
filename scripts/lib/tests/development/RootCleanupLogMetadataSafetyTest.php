<?php
/** Verify root-cleanup log discovery refuses unavailable metadata without accessing host logs. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class RootCleanupLogMetadataSafetyTest extends InputObservationTestCase
{
    /** Intercept scripts/lib/rootCleanup/collect.php filesystem and iterator boundaries. */
    private function fixture(string $body): array
    {
        return $this->pmssRunInlinePhpJson(
            $this->pmssObservationLibraryFixture('RootCleanupLogMetadataFixture', 'scripts/lib/rootCleanup/collect.php',
                'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'
                .\pmssTestingDirectoryIteratorSource('$rows', <<<'PHP'
$rows = [];
foreach (array_keys($GLOBALS['files']) as $path) $rows[] = new FileInfo($path);
PHP
        ).<<<'PHP'
function record($event, $value) { $GLOBALS['events'][] = $event; return $value; }
function is_dir($path) { return record('directory', true); }
function glob($pattern) { return record('glob', array_keys($GLOBALS['files'])); }
function is_file($path) {
    $fields = $GLOBALS['files'][$path];
    return record('file', array_key_exists('file', $fields) ? $fields['file'] : true);
}
function filemtime($path) { return record('mtime', $GLOBALS['files'][$path]['mtime']); }
function filesize($path) { return record('size', $GLOBALS['files'][$path]['size']); }
function realpath($path) { return record('realpath', $GLOBALS['files'][$path]['real'] ?? $path); }
function pmssSafeRootCleanupIsRotatedLog($path) { return record('rotated', true); }
function pmssSafeRootCleanupIsDeletableFile($path) { return record('guard', $GLOBALS['files'][$path]['allowed'] ?? true); }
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
    $GLOBALS['files'] = [$path => $fields];
    return array_merge(operationObserve(__NAMESPACE__.'\\'.($kind === 'atop'
        ? 'pmssSafeRootCleanupCollectAtopLogs' : 'pmssSafeRootCleanupCollectRotatedLogs'), [1, 100000]), [$path]);
}
PHP, ['operationObserve']).$body);
    }

    /** An unusable timestamp cannot reach path authorization or size lookup. */
    public function testMalformedModificationTimesNeverAdmitCandidates(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['rotated', 'atop'] as $kind) {
    foreach ([false, null, true, '', '0', '13600', 0.0, -1.0, [], new \stdClass(), INF, NAN] as $mtime) {
        [$result, $events] = collect($kind, ['mtime' => $mtime, 'size' => 5]);
        $rows[] = [$result, $events];
    }
}
PHP)
        );
        $this->assertSame(array_merge(array_fill(0, 12, [[], ['directory', 'file', 'rotated', 'mtime']]),
            array_fill(0, 12, [[], ['glob', 'file', 'mtime']])), $rows);
    }

    /** Failed sizes must not enter deletion maps as false, negative or coerced byte counts. */
    public function testMalformedSizesNeverAdmitCandidates(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['rotated', 'atop'] as $kind) {
    foreach ([false, null, true, '', '5', 5.0, -1, [], new \stdClass(), INF, NAN] as $size) {
        [$result, $events] = collect($kind, ['mtime' => 1, 'size' => $size]);
        $rows[] = [$result, end($events)];
    }
}
PHP)
        );
        $this->assertSame(array_fill(0, 22, [[], 'size']), $rows);
    }

    /** A disappearing rotated log is skipped while the following log is still discovered. */
    public function testMetadataExceptionsDoNotAbortRemainingDiscovery(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (\pmssTestingFieldMutations(['mtime' => 1, 'size' => 5], ['mtime', 'size'],
    [new \RuntimeException('fixture metadata unavailable')]) as [, $bad]) {
    $GLOBALS['files'] = ['/var/log/fixture.log.1' => $bad, '/var/log/fixture.log.2' => ['mtime' => 1, 'size' => 9]];
    $rows[] = operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupCollectRotatedLogs', [1, 100000])[0];
}
PHP)
        );
        $this->assertSame(array_fill(0, 2, ['/var/log/fixture.log.2' => 9]), $rows);
    }

    /** Keep zero sizes, pre-epoch stamps, the inclusive cutoff and existing path refusals. */
    public function testValidMetadataRetainsAgeAndPathBoundaries(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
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
PHP)
        );
        $this->assertSame(array_fill(0, 12, true), $rows);
    }

    /** A corrupt file classification cannot authorize timestamp, path or size lookup. */
    public function testMalformedFileClassificationsStopBeforeMetadata(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['rotated', 'atop'] as $kind) {
    foreach ([null, 0, 1, 1.5, '', 'true', [], [true], new \stdClass()] as $value) {
        [$result, $events] = collect($kind, ['file' => $value, 'mtime' => 1, 'size' => 5]);
        $rows[] = [$result, $events];
    }
}
PHP)
        );
        $this->assertSame(array_merge(array_fill(0, 9, [[], ['directory', 'file']]),
            array_fill(0, 9, [[], ['glob', 'file']])), $rows);
    }
}
