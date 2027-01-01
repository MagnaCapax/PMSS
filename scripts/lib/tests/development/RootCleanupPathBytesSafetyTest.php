<?php
/** Verify root-cleanup byte measurements reject corrupt observations without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/CaseRowsTestCase.php';

class RootCleanupPathBytesSafetyTest extends CaseRowsTestCase
{
    /** Intercept scripts/lib/rootCleanup/collect.php path, metadata and command boundaries. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('RootCleanupPathBytesFixture', 'scripts/lib/rootCleanup/collect.php', <<<'PHP'
function is_file($path) { return observe(['file', $path], $GLOBALS['file'], 'file'); }
function is_dir($path) { return observe(['directory', $path], $GLOBALS['directory'], 'directory'); }
function filesize($path) { return observe(['size', $path], $GLOBALS['size'], 'size'); }
function shell_exec($command) { return observe(['command', $command], $GLOBALS['output'], 'command'); }
function measure($path, $file = false, $directory = true, $size = false, $output = null) {
    $GLOBALS['file'] = $file; $GLOBALS['directory'] = $directory;
    $GLOBALS['size'] = $size; $GLOBALS['output'] = $output;
    return operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupPathBytes', [$path]);
}
PHP, ['observe', 'operationObserve', 'operationFaultRows']);
    }

    /** Invalid selectors must stop before any file, directory, metadata or command probe. */
    public function testCorruptPathsSkipAllProbes(): void
    {
        $this->assertSame(array_fill(0, 11, [0, []]),
            $this->pmssRunCaseRowsFixture($this->fixture(), ['', "\0", "\0/var/tmp/fixture", "/var/tmp/fixt\0ure", "/var/tmp/fixture\0",
                '-', '--', '-s', '--help', '--files0-from=fixture', '-fixture'], <<<'PHP'
    $rows[] = measure($case, true, true, 42, "42\tfixture\n");
PHP));
    }

    /** Explicit relative paths remain usable even when the final component starts with a dash. */
    public function testUsableSelectorsKeepTheirProbeOrderAndCommandBytes(): void
    {
        $paths = ['/var/tmp/fixture', 'fixture', './-fixture', '../-fixture', '/var/tmp/-fixture'];
        $this->assertSame(array_map(function ($path) { return [42, $this->directoryEvents($path)]; }, $paths),
            $this->pmssRunCaseRowsFixture($this->fixture(), $paths, <<<'PHP'
    $rows[] = measure($case, false, true, false, "42\tfixture\n");
PHP));
    }

    /** A file disappearing after classification cannot fall through to a directory command. */
    public function testUnusableFileSizesReturnZeroWithoutFurtherProbes(): void
    {
        $this->assertSame(array_fill(0, 11, [0, [['file', '/var/tmp/fixture'], ['size', '/var/tmp/fixture']]]),
            $this->pmssRunCaseRowsFixture($this->fixture(),
                [false, null, true, '', '42', 42.0, -1, [], new \stdClass(), INF, NAN], <<<'PHP'
    $rows[] = measure('/var/tmp/fixture', true, true, $case);
PHP));
    }

    /** Integer zero and the platform limit remain valid native file-size observations. */
    public function testValidFileSizesKeepTheirValuesAndReadOrder(): void
    {
        $sizes = [0, 42, PHP_INT_MAX];
        $this->assertSame(array_map(static function ($size) {
            return [$size, [['file', '/var/tmp/fixture'], ['size', '/var/tmp/fixture']]];
        }, $sizes), $this->pmssRunCaseRowsFixture($this->fixture(), $sizes, <<<'PHP'
    $rows[] = measure('/var/tmp/fixture', true, false, $case);
PHP));
    }

    /** Corruption anywhere in the observation and unrepresentable counts cannot certify bytes. */
    public function testMalformedDirectoryCountsReturnZero(): void
    {
        $this->assertSame(array_fill(0, 15, [0, $this->directoryEvents('/var/tmp/fixture')]),
            $this->pmssRunCaseRowsFixture($this->fixture(),
                [null, false, true, [], new \stdClass(), '', "\tfixture\n", "-1\tfixture\n", "1.5\tfixture\n",
                    "1e3\tfixture\n", "42junk\tfixture\n", PHP_INT_MAX."0\tfixture\n", "\00042\tfixture\n",
                    "42\0\tfixture\n", "42\tfixt\0ure\n"], <<<'PHP'
    $rows[] = measure('/var/tmp/fixture', false, true, false, $case);
PHP));
    }

    /** Preserve whitespace normalization, zero padding, bounds and quoting for usable counts. */
    public function testValidDirectoryCountsKeepValuesAndCommandBytes(): void
    {
        $cases = [["0\tfixture\n", 0], ["42\tfixture\n", 42], ["00042\tfixture\n", 42],
            [" 42 \tfixture\n", 42], [PHP_INT_MAX."\tfixture\n", PHP_INT_MAX]];
        $this->assertSame(array_map(function ($case) {
            return [$case[1], $this->directoryEvents("/var/tmp/fixture'quoted")];
        }, $cases), $this->pmssRunCaseRowsFixture($this->fixture(), $cases, <<<'PHP'
    $rows[] = measure("/var/tmp/fixture'quoted", false, true, false, $case[0]);
PHP));
    }

    /** Missing paths keep the zero fallback and never acquire a child command. */
    public function testMissingPathStopsAfterClassification(): void
    {
        $this->assertSame([0, [['file', '/var/tmp/fixture'], ['directory', '/var/tmp/fixture']]],
            $this->pmssRunInlinePhpJson($this->fixture().'echo json_encode(measure("/var/tmp/fixture", false, false));'));
    }

    /** Unknown file kinds cannot certify sizes or fall through into a du command. */
    public function testMalformedClassificationsStopBeforeMeasurement(): void
    {
        $this->assertSame(array_merge(...array_fill(0, 9, [
            [0, [['file', '/var/tmp/fixture']]],
            [0, [['file', '/var/tmp/fixture'], ['directory', '/var/tmp/fixture']]]])),
            $this->pmssRunCaseRowsFixture($this->fixture(), [null, 0, 1, 1.5, '', 'true', [], [true], new \stdClass()], <<<'PHP'
    $rows[] = measure('/var/tmp/fixture', $case, true, 42, "42\tfixture\n");
    $rows[] = measure('/var/tmp/fixture', false, $case, 42, "42\tfixture\n");
PHP));
    }

    /** Classification exceptions and errors still propagate as the original object. */
    public function testClassificationThrowablesRetainTheirIdentity(): void
    {
        $this->assertSame(array_fill(0, 4, true),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(array_column(operationFaultRows(['file' => 'probe', 'directory' => 'probe'],
    __NAMESPACE__.'\\measure', ['/var/tmp/fixture']), 1));
PHP));
    }

    /** The historical command remains bounded to the one shell-quoted path. */
    private function directoryEvents(string $path): array
    {
        return [['file', $path], ['directory', $path], ['command', 'du -sb '.escapeshellarg($path).' 2>/dev/null']];
    }
}
