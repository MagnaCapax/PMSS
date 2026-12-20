<?php
/** Verify root-cleanup byte measurements reject corrupt observations without host I/O. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';

class RootCleanupPathBytesSafetyTest extends InputObservationTestCase
{
    /** Intercept scripts/lib/rootCleanup/collect.php path, metadata and command boundaries. */
    private function fixture(string $body): array
    {
        return $this->pmssRunInlinePhpJson(
            $this->pmssObservationLibraryFixture('RootCleanupPathBytesFixture', 'scripts/lib/rootCleanup/collect.php', <<<'PHP'
function is_file($path) { return observe(['file', $path], $GLOBALS['file'], 'file'); }
function is_dir($path) { return observe(['directory', $path], $GLOBALS['directory'], 'directory'); }
function filesize($path) { return observe(['size', $path], $GLOBALS['size'], 'size'); }
function shell_exec($command) { return observe(['command', $command], $GLOBALS['output'], 'command'); }
function measure($path, $file = false, $directory = true, $size = false, $output = null) {
    $GLOBALS['file'] = $file; $GLOBALS['directory'] = $directory;
    $GLOBALS['size'] = $size; $GLOBALS['output'] = $output;
    return operationObserve(__NAMESPACE__.'\\pmssSafeRootCleanupPathBytes', [$path]);
}
PHP, ['observe', 'operationObserve']).$body);
    }

    /** Invalid selectors must stop before any file, directory, metadata or command probe. */
    public function testCorruptPathsSkipAllProbes(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['', "\0", "\0/var/tmp/fixture", "/var/tmp/fixt\0ure", "/var/tmp/fixture\0",
    '-', '--', '-s', '--help', '--files0-from=fixture', '-fixture'] as $path) {
    $rows[] = measure($path, true, true, 42, "42\tfixture\n");
}
PHP)
        );
        $this->assertSame(array_fill(0, 11, [0, []]), $rows);
    }

    /** Explicit relative paths remain usable even when the final component starts with a dash. */
    public function testUsableSelectorsKeepTheirProbeOrderAndCommandBytes(): void
    {
        $paths = ['/var/tmp/fixture', 'fixture', './-fixture', '../-fixture', '/var/tmp/-fixture'];
        $this->assertSame(array_map(function ($path) { return [42, $this->directoryEvents($path)]; }, $paths),
            $this->fixture(\pmssTestingCaseRowsSource($paths, <<<'PHP'
    $path = $case;
    $rows[] = measure($path, false, true, false, "42\tfixture\n");
PHP)));
    }

    /** A file disappearing after classification cannot fall through to a directory command. */
    public function testUnusableFileSizesReturnZeroWithoutFurtherProbes(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([false, null, true, '', '42', 42.0, -1, [], new \stdClass(), INF, NAN] as $size) {
    $rows[] = measure('/var/tmp/fixture', true, true, $size);
}
PHP)
        );
        $this->assertSame(array_fill(0, 11, [0, [['file', '/var/tmp/fixture'], ['size', '/var/tmp/fixture']]]), $rows);
    }

    /** Integer zero and the platform limit remain valid native file-size observations. */
    public function testValidFileSizesKeepTheirValuesAndReadOrder(): void
    {
        $sizes = [0, 42, PHP_INT_MAX];
        $this->assertSame(array_map(static function ($size) {
            return [$size, [['file', '/var/tmp/fixture'], ['size', '/var/tmp/fixture']]];
        }, $sizes), $this->fixture('$sizes = '.var_export($sizes, true).';'.<<<'PHP'
echo json_encode(array_map(static function ($size) { return measure('/var/tmp/fixture', true, false, $size); },
    $sizes));
PHP
        ));
    }

    /** Corruption anywhere in the observation and unrepresentable counts cannot certify bytes. */
    public function testMalformedDirectoryCountsReturnZero(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, false, true, [], new \stdClass(), '', "\tfixture\n", "-1\tfixture\n", "1.5\tfixture\n",
    "1e3\tfixture\n", "42junk\tfixture\n", PHP_INT_MAX."0\tfixture\n", "\00042\tfixture\n",
    "42\0\tfixture\n", "42\tfixt\0ure\n"] as $output) {
    $rows[] = measure('/var/tmp/fixture', false, true, false, $output);
}
PHP)
        );
        $this->assertSame(array_fill(0, 15, [0, $this->directoryEvents('/var/tmp/fixture')]), $rows);
    }

    /** Preserve whitespace normalization, zero padding, bounds and quoting for usable counts. */
    public function testValidDirectoryCountsKeepValuesAndCommandBytes(): void
    {
        $cases = [["0\tfixture\n", 0], ["42\tfixture\n", 42], ["00042\tfixture\n", 42],
            [" 42 \tfixture\n", 42], [PHP_INT_MAX."\tfixture\n", PHP_INT_MAX]];
        $this->assertSame(array_map(function ($case) {
            return [$case[1], $this->directoryEvents("/var/tmp/fixture'quoted")];
        }, $cases), $this->fixture(\pmssTestingCaseRowsSource($cases, <<<'PHP'
    [$output, $expected] = $case;
    $rows[] = measure("/var/tmp/fixture'quoted", false, true, false, $output);
PHP)
        ));
    }

    /** Missing paths keep the zero fallback and never acquire a child command. */
    public function testMissingPathStopsAfterClassification(): void
    {
        $this->assertSame([0, [['file', '/var/tmp/fixture'], ['directory', '/var/tmp/fixture']]],
            $this->fixture('echo json_encode(measure("/var/tmp/fixture", false, false));'));
    }

    /** Unknown file kinds cannot certify sizes or fall through into a du command. */
    public function testMalformedClassificationsStopBeforeMeasurement(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([null, 0, 1, 1.5, '', 'true', [], [true], new \stdClass()] as $value) {
    $rows[] = measure('/var/tmp/fixture', $value, true, 42, "42\tfixture\n");
    $rows[] = measure('/var/tmp/fixture', false, $value, 42, "42\tfixture\n");
}
PHP)
        );
        $expected = [];
        for ($i = 0; $i < 9; ++$i) {
            $expected[] = [0, [['file', '/var/tmp/fixture']]];
            $expected[] = [0, [['file', '/var/tmp/fixture'], ['directory', '/var/tmp/fixture']]];
        }
        $this->assertSame($expected, $rows);
    }

    /** Classification exceptions and errors still propagate as the original object. */
    public function testClassificationThrowablesRetainTheirIdentity(): void
    {
        $rows = $this->fixture(FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['file', 'directory'] as $phase) foreach ([new \RuntimeException('probe'), new \Error('probe')] as $fault) {
    $GLOBALS['faults'] = [$phase => $fault];
    $rows[] = \pmssTestingOperationCapture(__NAMESPACE__.'\\measure', ['/var/tmp/fixture'])[1] === $fault;
}
PHP)
        );
        $this->assertSame(array_fill(0, 4, true), $rows);
    }

    /** The historical command remains bounded to the one shell-quoted path. */
    private function directoryEvents(string $path): array
    {
        return [['file', $path], ['directory', $path], ['command', 'du -sb '.escapeshellarg($path).' 2>/dev/null']];
    }
}
