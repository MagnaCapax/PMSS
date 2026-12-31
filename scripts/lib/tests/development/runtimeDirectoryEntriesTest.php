<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';
require_once dirname(__DIR__, 2).'/runtime.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';

class RuntimeDirectoryEntriesTest extends TextContainerTestCase
{
    public function testMalformedPathsReturnScanFailure(): void
    {
        $directory = $this->pmssMakeTempDir('pmss-directory-entries-');
        foreach (['', "\0", "\0".$directory, $directory."\0", $directory."\0/child"] as $path) {
            $this->assertSame(false, pmssDirectoryEntriesRead($path));
        }
    }

    public function testMissingAndRegularFilePathsReturnScanFailure(): void
    {
        $directory = $this->pmssMakeTempDir('pmss-directory-entries-');
        $this->pmssWriteFile($directory.'/file', 'fixture');
        foreach ([$directory.'/missing', $directory.'/file', $directory.'/file/child'] as $path) {
            $this->assertSame(false, pmssDirectoryEntriesRead($path));
        }
    }

    public function testEmptyDirectoryReturnsEmptyArray(): void
    {
        $this->assertSame([], pmssDirectoryEntriesRead($this->pmssMakeTempDir('pmss-directory-entries-')));
    }

    public function testScanPreservesKeysOrderingAndLiteralNames(): void
    {
        $directory = $this->pmssMakeTempDir('pmss-directory-entries-');
        $this->pmssWriteFiles($directory, array_fill_keys(['z', '.hidden', ' spaced ', "line\nbreak", 'A'], 'fixture'));
        $this->pmssEnsureDir($directory.'/child', 0777);
        symlink($directory.'/missing', $directory.'/broken-link');
        $expected = array_diff(scandir($directory), ['.', '..']);
        $this->assertSame([$expected, $expected],
            [pmssDirectoryEntriesRead($directory), pmssDirectoryEntriesRead($directory.'/')]);
    }

    public function testDirectorySymlinkAndWhitespacePathRemainSupported(): void
    {
        $directory = $this->pmssMakeTempDir('pmss-directory-entries-');
        $this->pmssWriteFile($directory.'/ spaced /entry', 'fixture', 0777);
        symlink($directory.'/ spaced ', $directory.'/alias');
        $expected = array_diff(scandir($directory.'/ spaced '), ['.', '..']);
        $this->assertSame([$expected, $expected],
            [pmssDirectoryEntriesRead($directory.'/ spaced '), pmssDirectoryEntriesRead($directory.'/alias')]);
    }

    public function testMalformedChildrenRefuseTheWholeScanWithoutConversionOrConsumption(): void
    {
        $invalid = [null, false, true, 0, 1, -1, 0.0, 1.5, INF, NAN, '',
            '/absolute', '../outside', 'child/leaf', 'child/', './child'];
        $invalid = array_merge($invalid, iterator_to_array(\pmssTestingNulInsertions('entry')));
        $this->assertSame([array_fill(0, 3 * (count($invalid) + 9),
            [false, [['scan', '/fixture/directory']]]), true, false, 0, 0, 0],
            $this->pmssRunTextContainerRowsFixture($this->scanFixture().'$invalid = '.var_export($invalid, true).';', 'entry', <<<'PHP'
    foreach (array_merge($GLOBALS['invalid'], $containers) as $entry) {
        // Corruption before, between or after valid children must not become an empty/partial success.
        foreach ([0, 1, 2] as $position) {
            $entries = ['first', 'last'];
            array_splice($entries, $position, 0, [$entry]);
            $rows[] = scanObserve($entries);
        }
    }
PHP));
    }

    public function testNativeEntriesKeepSparseKeysDuplicatesAndLiteralBytes(): void
    {
        $children = [2 => 'z', 5 => '0', 6 => ' spaced ', 9 => "line\nbreak", 10 => '.hidden',
            11 => 'back\\slash', 12 => '..suffix', 13 => 'z', 14 => "tab\tname"];
        $this->assertSame([[[], [['scan', '/fixture/directory']]], [[], [['scan', '/fixture/directory']]],
            [$children, [['scan', '/fixture/directory']]]],
            $this->pmssRunInlinePhpJson($this->scanFixture().'$children = '.var_export($children, true).';'.<<<'PHP'
echo json_encode([scanObserve([]), scanObserve(['.', '..']),
    scanObserve([0 => '.', 1 => '..'] + $children)]);
PHP));
    }

    public function testInvalidContainersAndPathsKeepScanFailureAndIoOrder(): void
    {
        $this->assertSame(array_merge(array_fill(0, 7, [false, [['scan', '/fixture/directory']]]),
            array_fill(0, 15, [false, []])), $this->pmssRunInlinePhpJson($this->scanFixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, null, true, 0, 1.0, 'entry', new \stdClass()] as $entries) $rows[] = scanObserve($entries);
foreach (['', "\0", "\0/fixture", "/fixture\0", "/fix\0ture"] as $path) {
    foreach (\pmssTestingFaults('pending scan fault', true) as $pending) {
        $GLOBALS['faults'] = ['scan' => $pending];
        $rows[] = scanObserve(['entry'], $path);
    }
}
PHP)));
    }

    /** A scan result may be an array, but objects and resources cannot stand in for directory entries. */
    public function testScanContainersRemainUnconvertedUnconsumedAndCallerOwned(): void
    {
        $scan = [['scan', '/fixture/directory']];
        $expected = array_merge([[[], $scan], [['entry'], $scan]], array_fill(0, 7, [false, $scan]));
        $this->assertSame([[$expected, true, 0], true, false, 0, 0, 0],
            $this->pmssRunTextContainerRowsFixture($this->scanFixture(), 'entry', <<<'PHP'
    // Keep array success distinct from unavailable scans; neither outcome owns the observed stream.
    \fwrite($stream, 'scan evidence'); \rewind($stream);
    foreach ($containers as $entries) $rows[] = scanObserve($entries);
PHP
                , [], 'Unexpected scan observation conversion', '[$rows, is_resource($stream), \\ftell($stream)]'));
    }

    public function testScanFaultsPropagateUnchanged(): void
    {
        $scan = [['scan', '/fixture/directory']];
        $this->assertSame(array_fill(0, 2, [[null, true, $scan], [['entry'], $scan]]),
            $this->pmssRunInlinePhpJson($this->scanFixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([\RuntimeException::class, \Error::class] as $kind) {
    caseStart(['scan'], $kind);
    [$value, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\scanObserve', [['entry']]);
    $failed = [$value, $caught === $GLOBALS['faults']['scan'], $GLOBALS['events']];
    // A later call must scan afresh after the injected failure is removed.
    $GLOBALS['faults'] = [];
    $rows[] = [$failed, scanObserve(['entry'])];
}
PHP)));
    }

    /** Intercept scripts/lib/runtime/filesystem.php scans; no directory or pathname is probed. */
    private function scanFixture(): string
    {
        return $this->pmssInputObservationFixture('RuntimeDirectoryScanFixture',
            'scripts/lib/runtime/filesystem.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/processFailureFixture.php'), true).';'.<<<'PHP'
function scandir($path) { return observe(['scan', $path], $GLOBALS['entries'] ?? null, 'scan'); }
function scanObserve($entries, $path = '/fixture/directory') {
    $GLOBALS['entries'] = $entries;
    return operationObserve(__NAMESPACE__.'\\pmssDirectoryEntriesRead', [$path]);
}
PHP
        , ['caseStart', 'observe', 'operationObserve']);
    }
}
