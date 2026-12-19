<?php
/** Verify resource tail counts reject containers and handles while preserving scalar command arguments. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/InputObservationTestCase.php';
require_once dirname(__DIR__, 2).'/runtime/commandShell.php';

class ResourceTailInputSafetyTest extends InputObservationTestCase
{
    public function testMalformedCountsUseMinimumWithoutConversionOrHandleChanges(): void
    {
        $expected = array_fill(0, 8, $this->expectedRow(1));
        $expected[] = [0, true, 0];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$stringable = pmssTestingStringableValue('42');
$throwing = pmssTestingStringableValue('', new \RuntimeException('Unexpected conversion'));
$stream = pmssTestingMemoryStreamCreate();
$closed = pmssTestingClosedMemoryStreamCreate();
PHP."\n".FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
try {
    foreach ([[], [42], new \stdClass(), $stringable, $throwing, $stream, $closed,
        stream_context_create()] as $count) {
        $rows[] = array_merge([pmssResourceTailLineCount($count)], operationObserve([$stats, 'getData'], ['fixtur01', $count]));
    }
    // The limit is an observation, never ownership of the supplied handle.
    $rows[] = [$stringable->calls, is_resource($stream), ftell($stream)];
} finally {
    fclose($stream);
}
PHP)
        ));
    }

    public function testScalarCountsKeepLegacyConversionsBoundsAndCommandBytes(): void
    {
        // Include odd but historically accepted scalar forms as compatibility checks.
        $cases = [[null, 1], [false, 1], [true, 1], [0, 1], [-10, 1], [PHP_INT_MIN, 1],
            ['', 1], ['not-a-number', 1], [42, 42], [42.9, 42], ['42', 42], [' 42 ', 42],
            ['42suffix', 42], ["42\0", 42], ['4.2e1', 42], [10080, 10080], [10081, 10080],
            [PHP_INT_MAX, 10080], [INF, 1], [-INF, 1], [NAN, 1]];
        $expected = [];
        foreach ($cases as $case) $expected[] = $this->expectedRow($case[1]);
        $expected[] = $this->expectedRow(10080);
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture().'$cases = '.var_export($cases, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($cases as [$count, $expected]) {
    $rows[] = array_merge([pmssResourceTailLineCount($count)], operationObserve([$stats, 'getData'], ['fixtur01', $count]));
}
// The ordinary call still uses the maximum when the caller omits a count.
$rows[] = array_merge([PMSS_RESOURCE_LOG_TAIL_LINES_MAX], operationObserve([$stats, 'getData'], ['fixtur01']));
PHP)
        ));
    }

    /** Keep expected command arguments explicit without depending on the count normalizer. */
    private function expectedRow(int $count): array
    {
        return [$count, 'sample', [[\pmssCommandArgvShellQuote([
            '/fixture/tail', '-n', (string) $count, '/fixture/resources/fixtur01',
        ]), 5]]];
    }

    /** Intercept scripts/lib/resources.php path checks and command execution, with no host reads. */
    private function fixture(): string
    {
        return $this->pmssObservationLibraryFixture('ResourceTailInputFixture', 'scripts/lib/resources.php',
            'require '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssPathTargetIsSafe($path, $allowMissing, $regular) { return true; }
function pmssCommandPath($command) { return '/fixture/'.$command; }
function pmssCommandCapture($command, $timeout) { return observe([$command, $timeout], ['rc' => 0, 'stdout' => " sample\n"], 'capture'); }
PHP
            ).<<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \RuntimeException($message); });
$stats = new resourceStatistics(['resource_dir' => '/fixture/resources']);
PHP;
    }
}
