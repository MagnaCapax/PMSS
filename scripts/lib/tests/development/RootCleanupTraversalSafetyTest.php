<?php
/** Verify root-cleanup traversal failures retain only validated candidates without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class RootCleanupTraversalSafetyTest extends InputObservationTestCase
{
    /** Both filesystem exception families stop traversal without losing earlier safe entries. */
    public function testTraversalFailuresKeepOnlyCompletedCandidates(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['rewind', 'advance', 'finish'] as $phase) {
    foreach (['\RuntimeException', '\UnexpectedValueException'] as $kind) $rows[] = collect($phase, $kind);
}
PHP
        ));
        $first = ['/var/log/first.log.1' => 9];
        $both = $first + ['/var/log/second.log.1' => 9];
        $this->assertSame([
            [[], false, ['rewind']], [[], false, ['rewind']],
            [$first, false, ['rewind', 'first', 'advance']], [$first, false, ['rewind', 'first', 'advance']],
            [$both, false, ['rewind', 'first', 'advance', 'second', 'finish']],
            [$both, false, ['rewind', 'first', 'advance', 'second', 'finish']],
        ], $rows);
    }

    /** Successful traversal retains discovery order, candidate bytes and iterator flags. */
    public function testSuccessfulTraversalKeepsTheCompleteScan(): void
    {
        $this->assertSame([
            [['/var/log/first.log.1' => 9, '/var/log/second.log.1' => 9], false,
                ['rewind', 'first', 'advance', 'second', 'finish']],
            [['/var/log', \FilesystemIterator::SKIP_DOTS],
                [\RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD]],
        ], $this->fixture('echo json_encode([collect(), $GLOBALS["arguments"]]);'));
    }

    /** Unrelated exceptions and programming errors still propagate as the original object. */
    public function testNonFilesystemThrowablesKeepTheirIdentity(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['rewind', 'advance', 'finish'] as $phase) {
    foreach (['\LogicException', '\Error'] as $kind) {
        [$result, $caught, $events] = collect($phase, $kind);
        $rows[] = [$result, $caught, end($events)];
    }
}
PHP
        ));
        $this->assertSame([[null, true, 'rewind'], [null, true, 'rewind'],
            [null, true, 'advance'], [null, true, 'advance'],
            [null, true, 'finish'], [null, true, 'finish']], $rows);
    }

    /** Execute scripts/lib/rootCleanup/collect.php with an observed in-memory traversal. */
    private function fixture(string $body): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationLibraryFixture(
            'RootCleanupTraversalFixture', 'scripts/lib/rootCleanup/collect.php',
            \pmssTestingDirectoryIteratorSource('[]',
                '$GLOBALS["arguments"][] = [$path, $flags];',
                '$GLOBALS["arguments"][] = [$mode, $flags]; $iterator = walk();').<<<'PHP'
function is_dir($path) { return true; }
function pmssSafeRootCleanupIsRotatedLog($path) { return true; }
function pmssSafeRootCleanupIsDeletableFile($path) { return true; }
function walk() {
    observe('rewind');
    yield new FileInfo('first');
    observe('advance');
    yield new FileInfo('second');
    observe('finish');
}
class FileInfo {
    private $name;
    public function __construct($name) { $this->name = $name; }
    public function isFile() { return true; }
    public function getPathname() { return observe($this->name, '/var/log/'.$this->name.'.log.1'); }
    public function getMTime() { return 1; }
    public function getSize() { return 9; }
}
function collect($phase = '', $kind = '\RuntimeException') {
    $GLOBALS['events'] = $GLOBALS['arguments'] = [];
    $failure = new $kind('fixture traversal failure');
    $GLOBALS['faults'] = [$phase => $failure];
    [$result, $error] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssSafeRootCleanupCollectRotatedLogs', [1, 100000]);
    return [$result, $error === $failure, $GLOBALS['events']];
}
PHP, ['observe']).$body);
    }
}
