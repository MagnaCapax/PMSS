<?php
/** Verify root-cleanup iterator acquisition and entry faults without reading host logs. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RootCleanupDiscoverySafetyTest extends TestCase
{
    /** Intercept scripts/lib/rootCleanup/collect.php at its directory and entry boundaries. */
    private function fixture(string $body): array
    {
        $script = <<<'PHP'
namespace RootCleanupDiscoveryFixture;
function observe($phase, $value = null) {
    $GLOBALS['events'][] = $phase;
    if ($GLOBALS['phase'] === $phase) throw $GLOBALS['failure'];
    return $value;
}
function is_dir($path) { return observe('directory', $GLOBALS['directory']); }
function pmssSafeRootCleanupIsRotatedLog($path) { return observe('rotated', true); }
function pmssSafeRootCleanupIsDeletableFile($path) { return observe('guard', true); }
class FilesystemIterator { const SKIP_DOTS = \FilesystemIterator::SKIP_DOTS; }
class RecursiveDirectoryIterator extends \ArrayIterator {
    public function __construct($path, $flags) {
        observe('open');
        $GLOBALS['arguments'][] = [$path, $flags];
        parent::__construct([new FileInfo('first'), new FileInfo('second')]);
    }
}
class RecursiveIteratorIterator extends \IteratorIterator {
    const LEAVES_ONLY = \RecursiveIteratorIterator::LEAVES_ONLY;
    const CATCH_GET_CHILD = \RecursiveIteratorIterator::CATCH_GET_CHILD;
    public function __construct($iterator, $mode, $flags) {
        observe('wrap');
        $GLOBALS['arguments'][] = [$mode, $flags];
        parent::__construct($iterator);
    }
}
class FileInfo {
    private $name;
    public function __construct($name) { $this->name = $name; }
    public function isFile() { return observe($this->name.'-file', $GLOBALS['regular']); }
    public function getPathname() { return observe($this->name.'-path', '/var/log/'.$this->name.'.log.1'); }
    public function getMTime() { return observe($this->name.'-mtime', 1); }
    public function getSize() { return observe($this->name.'-size', 9); }
}
function collect($phase = '', $kind = '\RuntimeException', $directory = true, $regular = true) {
    $GLOBALS['events'] = $GLOBALS['arguments'] = [];
    $GLOBALS['phase'] = $phase;
    $GLOBALS['directory'] = $directory;
    $GLOBALS['regular'] = $regular;
    $GLOBALS['failure'] = new $kind('fixture discovery failure');
    $caught = null; $result = null;
    try { $result = pmssSafeRootCleanupCollectRotatedLogs(1, 100000); }
    catch (\Throwable $error) { $caught = $error === $GLOBALS['failure']; }
    return [$result, $caught, $GLOBALS['events'], $GLOBALS['arguments']];
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/rootCleanup/collect.php',
            'RootCleanupDiscoveryFixture');
        return $this->pmssRunInlinePhpJson($script.$body);
    }

    public function testAcquisitionFailuresReturnNoCandidatesBeforeEntryInspection(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach (['open', 'wrap'] as $phase) {
    foreach (['\RuntimeException', '\UnexpectedValueException'] as $kind) $rows[] = collect($phase, $kind);
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(4, count($rows));
        foreach ($rows as $index => [$result, $caught, $events]) {
            $this->assertSame([], $result);
            $this->assertSame(null, $caught);
            $this->assertSame($index < 2 ? ['directory', 'open'] : ['directory', 'open', 'wrap'], $events);
        }
    }

    public function testEntryFailuresSkipOnlyTheAffectedLog(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach (['first-file', 'first-path', 'first-mtime', 'first-size'] as $phase) {
    foreach (['\RuntimeException', '\UnexpectedValueException'] as $kind) $rows[] = collect($phase, $kind);
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(8, count($rows));
        foreach ($rows as [$result, $caught, $events]) {
            $this->assertSame(['/var/log/second.log.1' => 9], $result);
            $this->assertSame(null, $caught);
            $this->assertSame('second-size', end($events));
        }
    }

    public function testSuccessfulDiscoveryKeepsOrderAndNonFollowingIteratorFlags(): void
    {
        [$result, $caught, $events, $arguments] = $this->fixture('echo json_encode(collect());');
        $this->assertSame(['/var/log/first.log.1' => 9, '/var/log/second.log.1' => 9], $result);
        $this->assertSame(null, $caught);
        $this->assertSame([['/var/log', \FilesystemIterator::SKIP_DOTS],
            [\RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD]], $arguments);
        $this->assertSame(['directory', 'open', 'wrap', 'first-file', 'first-path', 'rotated', 'first-mtime',
            'guard', 'first-size', 'second-file', 'second-path', 'rotated', 'second-mtime', 'guard', 'second-size'], $events);
    }

    public function testProgrammingErrorsStillPropagateFromAcquisitionAndEntries(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach (['open', 'wrap', 'first-file', 'first-path', 'first-mtime', 'first-size'] as $phase) {
    $rows[] = array_slice(collect($phase, '\Error'), 0, 2);
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(array_fill(0, 6, [null, true]), $rows);
    }

    public function testMissingDirectoryAndNonFilesKeepTheirEarlyRefusals(): void
    {
        $rows = $this->fixture("echo json_encode([collect('', '\\RuntimeException', false), collect('', '\\RuntimeException', true, false)]);");
        $this->assertSame([[], null, ['directory'], []], $rows[0]);
        $this->assertSame([[], null, ['directory', 'open', 'wrap', 'first-file', 'second-file'],
            [['/var/log', \FilesystemIterator::SKIP_DOTS],
                [\RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD]]], $rows[1]);
    }
}
