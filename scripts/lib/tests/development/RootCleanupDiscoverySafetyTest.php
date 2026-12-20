<?php
/** Verify root-cleanup iterator acquisition and entry faults without reading host logs. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/inputFixture.php';

class RootCleanupDiscoverySafetyTest extends InputObservationTestCase
{
    /** Intercept scripts/lib/rootCleanup/collect.php at its directory and entry boundaries. */
    private function fixture(string $body): array
    {
        return $this->pmssRunInlinePhpJson($this->pmssObservationLibraryFixture(
            'RootCleanupDiscoveryFixture', 'scripts/lib/rootCleanup/collect.php',
            \pmssTestingDirectoryIteratorSource("[new FileInfo('first'), new FileInfo('second')]",
                "observe('open'); \$GLOBALS['arguments'][] = [\$path, \$flags];",
                "observe('wrap'); \$GLOBALS['arguments'][] = [\$mode, \$flags];").<<<'PHP'
function is_dir($path) { return observe('directory', $GLOBALS['directory']); }
function pmssSafeRootCleanupIsRotatedLog($path) { return observe('rotated', true); }
function pmssSafeRootCleanupIsDeletableFile($path) { return observe('guard', true); }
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
    $GLOBALS['directory'] = $directory;
    $GLOBALS['regular'] = $regular;
    $GLOBALS['failure'] = new $kind('fixture discovery failure');
    $GLOBALS['faults'] = [$phase => $GLOBALS['failure']];
    [$result, $error] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssSafeRootCleanupCollectRotatedLogs', [1, 100000]);
    return [$result, $error === null ? null : $error === $GLOBALS['failure'], $GLOBALS['events'], $GLOBALS['arguments']];
}
PHP, ['observe']).$body);
    }

    public function testAcquisitionFailuresReturnNoCandidatesBeforeEntryInspection(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['open', 'wrap'] as $phase) {
    foreach (['\RuntimeException', '\UnexpectedValueException'] as $kind) $rows[] = array_slice(collect($phase, $kind), 0, 3);
}
PHP)
        );
        $this->assertSame(array_merge(array_fill(0, 2, [[], null, ['directory', 'open']]),
            array_fill(0, 2, [[], null, ['directory', 'open', 'wrap']])), $rows);
    }

    public function testEntryFailuresSkipOnlyTheAffectedLog(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['first-file', 'first-path', 'first-mtime', 'first-size'] as $phase) {
    foreach (['\RuntimeException', '\UnexpectedValueException'] as $kind) {
        [$result, $caught, $events] = collect($phase, $kind);
        $rows[] = [$result, $caught, end($events)];
    }
}
PHP)
        );
        $this->assertSame(array_fill(0, 8, [['/var/log/second.log.1' => 9], null, 'second-size']), $rows);
    }

    public function testSuccessfulDiscoveryKeepsOrderAndNonFollowingIteratorFlags(): void
    {
        $this->assertSame([['/var/log/first.log.1' => 9, '/var/log/second.log.1' => 9], null,
            ['directory', 'open', 'wrap', 'first-file', 'first-path', 'rotated', 'first-mtime',
                'guard', 'first-size', 'second-file', 'second-path', 'rotated', 'second-mtime', 'guard', 'second-size'],
            [['/var/log', \FilesystemIterator::SKIP_DOTS],
                [\RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD]]],
            $this->fixture('echo json_encode(collect());'));
    }

    public function testProgrammingErrorsStillPropagateFromAcquisitionAndEntries(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['open', 'wrap', 'first-file', 'first-path', 'first-mtime', 'first-size'] as $phase) {
    $rows[] = array_slice(collect($phase, '\Error'), 0, 2);
}
PHP)
        );
        $this->assertSame(array_fill(0, 6, [null, true]), $rows);
    }

    public function testMissingDirectoryAndNonFilesKeepTheirEarlyRefusals(): void
    {
        $rows = $this->fixture("echo json_encode([collect('', '\\RuntimeException', false), collect('', '\\RuntimeException', true, false)]);");
        $this->assertSame([[[], null, ['directory'], []],
            [[], null, ['directory', 'open', 'wrap', 'first-file', 'second-file'],
                [['/var/log', \FilesystemIterator::SKIP_DOTS],
                    [\RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD]]]], $rows);
    }

    /** Unknown classifications cannot authorize iterator acquisition or entry inspection. */
    public function testMalformedClassificationsStopBeforeFurtherDiscovery(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, 0, 1, 1.5, '', 'true', [], [true], new \stdClass()] as $value) {
    $rows[] = collect('', '\RuntimeException', $value);
    $rows[] = collect('', '\RuntimeException', true, $value);
}
PHP)
        );
        $expected = [];
        for ($i = 0; $i < 9; ++$i) {
            $expected[] = [[], null, ['directory'], []];
            $expected[] = [[], null, ['directory', 'open', 'wrap', 'first-file', 'second-file'],
                [['/var/log', \FilesystemIterator::SKIP_DOTS],
                    [\RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD]]];
        }
        $this->assertSame($expected, $rows);
    }
}
