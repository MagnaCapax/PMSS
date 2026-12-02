<?php
/** Verify resource reader account guards before file or command access. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';
require_once dirname(__DIR__, 2).'/resources/show.php';

class ResourceReaderUserInputSafetyTest extends TestCase
{
    public function testMalformedInputsNeverConvertOrReachReaders(): void
    {
        $script = $this->readerFixture();
        $script .= <<<'PHP'
$stringable = pmssTestingStringableValue('fixtur01');
$throwing = pmssTestingStringableValue('', new \RuntimeException('Unexpected conversion'));
$stream = pmssTestingMemoryStreamCreate();
$closed = pmssTestingClosedMemoryStreamCreate();
$rows = [];
try {
    foreach ([[], ['fixtur01'], new \stdClass(), $stringable, $throwing, $stream, $closed,
        stream_context_create()] as $user) {
        $GLOBALS['events'] = [];
        $value = $stats->getData($user);
        $report = pmssResourceBuildReport('/fixture/stats', [$user]);
        $rows[] = [$value, $report === $empty, $GLOBALS['events']];
    }
    $rows[] = [$stringable->calls, is_resource($stream), ftell($stream)];
} finally {
    fclose($stream);
}
echo json_encode($rows);
PHP;
        $expected = array_fill(0, 8, ['', true, []]);
        $expected[] = [0, true, 0];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testMalformedNeighboursCannotInterruptValidReportRows(): void
    {
        $script = $this->readerFixture();
        $script .= <<<'PHP'
$GLOBALS['events'] = [];
$report = pmssResourceBuildReport('/fixture/stats', [[], 'fixtur01', new \stdClass(), 'fixtur02', ['fixtur01']]);
echo json_encode([$report, $GLOBALS['events']]);
PHP;
        $row = \pmssResourceReportTemplate();
        foreach (\ResourceStatsAccumulator::RAW_METRICS as $metric) {
            $row[$metric] = array_fill_keys(['month', 'week', 'day', 'hour'], 1.0);
        }
        $this->assertEquals([
            ['rows' => ['fixtur01' => $row], 'missing' => ['fixtur02'], 'totals' => $row],
            [['read', '/fixture/stats/fixtur01'], ['read', '/fixture/stats/fixtur02']],
        ], $this->pmssRunInlinePhpJson($script));
    }

    public function testScalarsKeepConversionValidationAndMissingEntryTypes(): void
    {
        $inputs = [null, false, true, 0, 1, 12345678, 1.5, '', '0', 'Fixtur01', '../etc',
            "fixtur01\0", 'fixtur01', 'www-data', 'fixtur02'];
        $script = $this->readerFixture();
        $script .= '$inputs = '.var_export($inputs, true).';';
        $script .= <<<'PHP'
$rows = [];
foreach ($inputs as $user) {
    $GLOBALS['events'] = [];
    $value = $stats->getData($user, 0);
    $report = pmssResourceBuildReport('/fixture/stats', [$user]);
    $rows[] = [$value, $report['missing'], $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ($inputs as $input) {
            $user = (string) $input;
            $accepted = \pmssResourceUserIsValid($user);
            $events = $accepted ? [['safe', '/fixture/resources/'.$user, false, true],
                ['capture', \pmssCommandArgvShellQuote(['/fixture/tail', '-n', '1', '/fixture/resources/'.$user]), 5],
                ['read', '/fixture/stats/'.$user]] : [];
            $expected[] = [$accepted ? 'sample' : '', $accepted && $user !== 'fixtur01' ? [$input] : [], $events];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept all data probes in scripts/lib/resources.php and resources/show.php. */
    private function readerFixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('ResourceReaderUserInputFixture', ['observe']).'require '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssPathTargetIsSafe($path, $allowMissing, $regular) {
    return observe(['safe', $path, $allowMissing, $regular], true, 'safe');
}
function pmssCommandPath($command) { return '/fixture/'.$command; }
function pmssCommandCapture($command, $timeout) {
    return observe(['capture', $command, $timeout], ['rc' => 0, 'stdout' => " sample\n"], 'capture');
}
function pmssReadSerializedArrayFile($path) {
    return observe(['read', $path], basename($path) === 'fixtur01' ? array_fill_keys(\ResourceStatsAccumulator::RAW_METRICS,
        ['raw' => array_fill_keys(['month', 'week', 'day', 'hour'], 1.0)]) : null, 'read');
}
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/resources.php', 'ResourceReaderUserInputFixture');
        $script .= $this->pmssInlinePhpLibraryInNamespace('scripts/lib/resources/show.php', 'ResourceReaderUserInputFixture');
        $script .= <<<'PHP'
set_error_handler(static function ($severity, $message, $file, $line) {
    if (error_reporting() & $severity) throw new \ErrorException($message, 0, $severity, $file, $line);
    return false;
});
$stats = new resourceStatistics(['resource_dir' => '/fixture/resources']);
$empty = ['rows' => [], 'missing' => [], 'totals' => pmssResourceReportTemplate()];
PHP;
        return $script;
    }
}
