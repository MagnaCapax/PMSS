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
            'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'
            .\pmssTestingDirectoryIteratorSource("[new FileInfo('first'), new FileInfo('second')]",
                "observe('open'); \$GLOBALS['arguments'][] = [\$path, \$flags];",
                "observe('wrap'); \$GLOBALS['arguments'][] = [\$mode, \$flags];").<<<'PHP'
function is_dir($path) { return observe('directory', $GLOBALS['directory']); }
function pmssSafeRootCleanupIsRotatedLog($path) { return observe('rotated', true); }
function pmssSafeRootCleanupIsDeletableFile($path) { return observe('guard', true); }
class FileInfo {
    private $name;
    public function __construct($name) { $this->name = $name; }
    public function isFile() { return observe($this->name.'-file', $GLOBALS['regular']); }
    public function getPathname() {
        $path = $this->name === 'first' && array_key_exists('path', $GLOBALS)
            ? $GLOBALS['path'] : '/var/log/'.$this->name.'.log.1';
        return observe($this->name.'-path', $path);
    }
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

    /** Corrupt iterator paths skip only that entry, without conversion or metadata probes. */
    public function testMalformedPathnamesKeepValidNeighbours(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$object = \pmssTestingStringableValue('/var/log/first.log.1', new \Error('conversion'));
foreach (array_merge([null, false, true, 0, 1.5, [], ['path'], new \stdClass(), $object, ''],
    iterator_to_array(\pmssTestingNulInsertions('/var/log/first.log.1'))) as $path) {
    $GLOBALS['path'] = $path;
    $rows[] = array_slice(collect(), 0, 3) === [['/var/log/second.log.1' => 9], null,
        ['directory', 'open', 'wrap', 'first-file', 'first-path', 'second-file', 'second-path',
            'rotated', 'second-mtime', 'guard', 'second-size']] && $object->calls === 0;
}
PHP
        ));
        $this->assertSame(array_fill(0, 11 + strlen('/var/log/first.log.1'), true), $rows);
    }
}
