<?php
/** Verify resource tail counts reject containers and handles while preserving scalar command arguments. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/resources.php';

class ResourceTailInputSafetyTest extends TestCase
{
    public function testMalformedCountsUseMinimumWithoutConversionOrHandleChanges(): void
    {
        $script = $this->fixture();
        $script .= <<<'PHP'
$stringable = pmssTestingStringableValue('42');
$throwing = pmssTestingStringableValue('', new \RuntimeException('Unexpected conversion'));
$stream = pmssTestingMemoryStreamCreate();
$closed = pmssTestingClosedMemoryStreamCreate();
$rows = [];
try {
    foreach ([[], [42], new \stdClass(), $stringable, $throwing, $stream, $closed,
        stream_context_create()] as $count) {
        $GLOBALS['events'] = [];
        $rows[] = [pmssResourceTailLineCount($count), $stats->getData('fixtur01', $count), $GLOBALS['events']];
    }
    // The limit is an observation, never ownership of the supplied handle.
    $rows[] = [$stringable->calls, is_resource($stream), ftell($stream)];
} finally {
    fclose($stream);
}
echo json_encode($rows);
PHP;
        $expected = array_fill(0, 8, $this->expectedRow(1));
        $expected[] = [0, true, 0];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testScalarCountsKeepLegacyConversionsBoundsAndCommandBytes(): void
    {
        // Include odd but historically accepted scalar forms as compatibility checks.
        $cases = [[null, 1], [false, 1], [true, 1], [0, 1], [-10, 1], [PHP_INT_MIN, 1],
            ['', 1], ['not-a-number', 1], [42, 42], [42.9, 42], ['42', 42], [' 42 ', 42],
            ['42suffix', 42], ["42\0", 42], ['4.2e1', 42], [10080, 10080], [10081, 10080],
            [PHP_INT_MAX, 10080], [INF, 1], [-INF, 1], [NAN, 1]];
        $script = $this->fixture();
        $script .= '$cases = '.var_export($cases, true).';';
        $script .= <<<'PHP'
$rows = [];
foreach ($cases as [$count, $expected]) {
    $GLOBALS['events'] = [];
    $rows[] = [pmssResourceTailLineCount($count), $stats->getData('fixtur01', $count), $GLOBALS['events']];
}
// The ordinary call still uses the maximum when the caller omits a count.
$GLOBALS['events'] = [];
$rows[] = [PMSS_RESOURCE_LOG_TAIL_LINES_MAX, $stats->getData('fixtur01'), $GLOBALS['events']];
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($cases as $case) $expected[] = $this->expectedRow($case[1]);
        $expected[] = $this->expectedRow(10080);
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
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
        $script = \PMSS\Testing\ProcessFixture\source('ResourceTailInputFixture', ['observe'])
            .'require '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssPathTargetIsSafe($path, $allowMissing, $regular) { return true; }
function pmssCommandPath($command) { return '/fixture/'.$command; }
function pmssCommandCapture($command, $timeout) { return observe([$command, $timeout], ['rc' => 0, 'stdout' => " sample\n"], 'capture'); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/resources.php', 'ResourceTailInputFixture');
        $script .= <<<'PHP'
set_error_handler(static function ($severity, $message) { throw new \RuntimeException($message); });
$stats = new resourceStatistics(['resource_dir' => '/fixture/resources']);
PHP;
        return $script;
    }
}
