<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/runtime.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class RuntimeDirectoryEntriesTest extends TestCase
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
        $this->assertSame($expected, pmssDirectoryEntriesRead($directory));
        $this->assertSame($expected, pmssDirectoryEntriesRead($directory.'/'));
    }

    public function testDirectorySymlinkAndWhitespacePathRemainSupported(): void
    {
        $directory = $this->pmssMakeTempDir('pmss-directory-entries-');
        $this->pmssWriteFile($directory.'/ spaced /entry', 'fixture', 0777);
        symlink($directory.'/ spaced ', $directory.'/alias');
        $expected = array_diff(scandir($directory.'/ spaced '), ['.', '..']);
        $this->assertSame($expected, pmssDirectoryEntriesRead($directory.'/ spaced '));
        $this->assertSame($expected, pmssDirectoryEntriesRead($directory.'/alias'));
    }

    public function testMalformedChildrenRefuseTheWholeScanWithoutConversionOrConsumption(): void
    {
        $invalid = [null, false, true, 0, 1, -1, 0.0, 1.5, INF, NAN, '',
            '/absolute', '../outside', 'child/leaf', 'child/', './child'];
        $invalid = array_merge($invalid, iterator_to_array(\pmssTestingNulInsertions('entry')));
        $script = $this->scanFixture().'$invalid = '.var_export($invalid, true).';'.<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('entry', static function ($containers) {
    $rows = [];
    foreach (array_merge($GLOBALS['invalid'], array_values($containers)) as $entry) {
        // Corruption before, between or after valid children must not become an empty/partial success.
        foreach ([0, 1, 2] as $position) {
            $entries = ['first', 'last'];
            array_splice($entries, $position, 0, [$entry]);
            $rows[] = scanObserve($entries);
        }
    }
    return $rows;
}));
PHP;
        $this->assertSame([array_fill(0, 3 * (count($invalid) + 9),
            [false, [['scan', '/fixture/directory']]]), true, false, 0, 0, 0],
            $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeEntriesKeepSparseKeysDuplicatesAndLiteralBytes(): void
    {
        $children = [2 => 'z', 5 => '0', 6 => ' spaced ', 9 => "line\nbreak", 10 => '.hidden',
            11 => 'back\\slash', 12 => '..suffix', 13 => 'z', 14 => "tab\tname"];
        $script = $this->scanFixture().'$children = '.var_export($children, true).';'.<<<'PHP'
echo json_encode([scanObserve([]), scanObserve(['.', '..']),
    scanObserve([0 => '.', 1 => '..'] + $children)]);
PHP;
        $this->assertSame([[[], [['scan', '/fixture/directory']]], [[], [['scan', '/fixture/directory']]],
            [$children, [['scan', '/fixture/directory']]]], $this->pmssRunInlinePhpJson($script));
    }

    public function testInvalidContainersAndPathsKeepScanFailureAndIoOrder(): void
    {
        $script = $this->scanFixture().<<<'PHP'
$rows = [];
foreach ([false, null, true, 0, 1.0, 'entry', new \stdClass()] as $entries) $rows[] = scanObserve($entries);
foreach (['', "\0", "\0/fixture", "/fixture\0", "/fix\0ture"] as $path) $rows[] = scanObserve(['entry'], $path);
echo json_encode($rows);
PHP;
        $this->assertSame(array_merge(array_fill(0, 7, [false, [['scan', '/fixture/directory']]]),
            array_fill(0, 5, [false, []])), $this->pmssRunInlinePhpJson($script));
    }

    public function testScanFaultsPropagateUnchanged(): void
    {
        $script = $this->scanFixture().<<<'PHP'
$rows = [];
foreach ([\RuntimeException::class, \Error::class] as $kind) {
    caseStart(['scan'], $kind);
    [$value, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\scanObserve', [['entry']]);
    $rows[] = [$value, $caught === $GLOBALS['faults']['scan'], $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 2, [null, true, [['scan', '/fixture/directory']]]),
            $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept scripts/lib/runtime/filesystem.php scans; no directory or pathname is probed. */
    private function scanFixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('RuntimeDirectoryScanFixture', ['caseStart', 'observe', 'operationObserve'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function scandir($path) { return observe(['scan', $path], $GLOBALS['entries'] ?? null, 'scan'); }
function scanObserve($entries, $path = '/fixture/directory') {
    $GLOBALS['entries'] = $entries;
    return operationObserve(__NAMESPACE__.'\\pmssDirectoryEntriesRead', [$path]);
}
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP;
        return $script.\pmssTestingFunctionExports(['pmssDirectoryEntriesRead', 'pmssFilesystemPathHasNulByte'],
            'RuntimeDirectoryScanFixture');
    }
}
