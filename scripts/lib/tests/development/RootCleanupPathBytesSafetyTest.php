<?php
/** Verify root-cleanup byte measurements reject corrupt observations without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RootCleanupPathBytesSafetyTest extends TestCase
{
    /** Intercept scripts/lib/rootCleanup/collect.php path, metadata and command boundaries. */
    private function fixture(string $body): array
    {
        $script = \PMSS\Testing\ProcessFixture\source('RootCleanupPathBytesFixture', ['observe', 'operationObserve']).<<<'PHP'
function is_file($path) { return observe(['file', $path], $GLOBALS['file'], 'file'); }
function is_dir($path) { return observe(['directory', $path], $GLOBALS['directory'], 'directory'); }
function filesize($path) { return observe(['size', $path], $GLOBALS['size'], 'size'); }
function shell_exec($command) { return observe(['command', $command], $GLOBALS['output'], 'command'); }
function measure($path, $file = false, $directory = true, $size = false, $output = null) {
    $GLOBALS['file'] = $file; $GLOBALS['directory'] = $directory;
    $GLOBALS['size'] = $size; $GLOBALS['output'] = $output;
    return operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupPathBytes', [$path]);
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/rootCleanup/collect.php',
            'RootCleanupPathBytesFixture');
        return $this->pmssRunInlinePhpJson($script.$body);
    }

    /** Invalid selectors must stop before any file, directory, metadata or command probe. */
    public function testCorruptPathsSkipAllProbes(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach (['', "\0", "\0/var/tmp/fixture", "/var/tmp/fixt\0ure", "/var/tmp/fixture\0",
    '-', '--', '-s', '--help', '--files0-from=fixture', '-fixture'] as $path) {
    $rows[] = measure($path, true, true, 42, "42\tfixture\n");
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(array_fill(0, 11, [0, []]), $rows);
    }

    /** Explicit relative paths remain usable even when the final component starts with a dash. */
    public function testUsableSelectorsKeepTheirProbeOrderAndCommandBytes(): void
    {
        $paths = ['/var/tmp/fixture', 'fixture', './-fixture', '../-fixture', '/var/tmp/-fixture'];
        $rows = $this->fixture('$paths = '.var_export($paths, true).';'.<<<'PHP'
$rows = [];
foreach ($paths as $path) $rows[] = measure($path, false, true, false, "42\tfixture\n");
echo json_encode($rows);
PHP
        );
        foreach ($paths as $index => $path) {
            $this->assertSame([42, $this->directoryEvents($path)], $rows[$index]);
        }
    }

    /** A file disappearing after classification cannot fall through to a directory command. */
    public function testUnusableFileSizesReturnZeroWithoutFurtherProbes(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach ([false, null, true, '', '42', 42.0, -1, [], new \stdClass(), INF, NAN] as $size) {
    $rows[] = measure('/var/tmp/fixture', true, true, $size);
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(array_fill(0, 11, [0, [['file', '/var/tmp/fixture'], ['size', '/var/tmp/fixture']]]), $rows);
    }

    /** Integer zero and the platform limit remain valid native file-size observations. */
    public function testValidFileSizesKeepTheirValuesAndReadOrder(): void
    {
        $rows = $this->fixture(<<<'PHP'
echo json_encode(array_map(static function ($size) { return measure('/var/tmp/fixture', true, false, $size); },
    [0, 42, PHP_INT_MAX]));
PHP
        );
        foreach ([0, 42, PHP_INT_MAX] as $index => $size) {
            $this->assertSame([$size, [['file', '/var/tmp/fixture'], ['size', '/var/tmp/fixture']]], $rows[$index]);
        }
    }

    /** Corruption anywhere in the observation and unrepresentable counts cannot certify bytes. */
    public function testMalformedDirectoryCountsReturnZero(): void
    {
        $rows = $this->fixture(<<<'PHP'
$rows = [];
foreach ([null, false, true, [], new \stdClass(), '', "\tfixture\n", "-1\tfixture\n", "1.5\tfixture\n",
    "1e3\tfixture\n", "42junk\tfixture\n", PHP_INT_MAX."0\tfixture\n", "\00042\tfixture\n",
    "42\0\tfixture\n", "42\tfixt\0ure\n"] as $output) {
    $rows[] = measure('/var/tmp/fixture', false, true, false, $output);
}
echo json_encode($rows);
PHP
        );
        $this->assertSame(array_fill(0, 15, [0, $this->directoryEvents('/var/tmp/fixture')]), $rows);
    }

    /** Preserve whitespace normalization, zero padding, bounds and quoting for usable counts. */
    public function testValidDirectoryCountsKeepValuesAndCommandBytes(): void
    {
        $cases = [["0\tfixture\n", 0], ["42\tfixture\n", 42], ["00042\tfixture\n", 42],
            [" 42 \tfixture\n", 42], [PHP_INT_MAX."\tfixture\n", PHP_INT_MAX]];
        $rows = $this->fixture('$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$output, $expected]) $rows[] = measure("/var/tmp/fixture'quoted", false, true, false, $output);
echo json_encode($rows);
PHP
        );
        foreach ($cases as $index => [$output, $expected]) {
            $this->assertSame([$expected, $this->directoryEvents("/var/tmp/fixture'quoted")], $rows[$index]);
        }
    }

    /** Missing paths keep the zero fallback and never acquire a child command. */
    public function testMissingPathStopsAfterClassification(): void
    {
        $this->assertSame([0, [['file', '/var/tmp/fixture'], ['directory', '/var/tmp/fixture']]],
            $this->fixture('echo json_encode(measure("/var/tmp/fixture", false, false));'));
    }

    /** The historical command remains bounded to the one shell-quoted path. */
    private function directoryEvents(string $path): array
    {
        return [['file', $path], ['directory', $path], ['command', 'du -sb '.escapeshellarg($path).' 2>/dev/null']];
    }
}
