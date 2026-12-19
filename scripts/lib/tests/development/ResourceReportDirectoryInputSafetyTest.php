<?php
/** Verify resource report directory guards and path forwarding without filesystem probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/resources/show.php';

class ResourceReportDirectoryInputSafetyTest extends LibraryFixtureTestCase
{
    public function testUnusableDirectoriesKeepMissingAccountsWithoutReading(): void
    {
        $this->assertEquals(array_fill(0, 8, [[
            'rows' => [], 'missing' => ['fixtur01', 'www-data', 'fixtur01', 'fixtur02'],
            'totals' => \pmssResourceReportTemplate(),
        ], []]), $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['', "\0", "\0/fixture/stats", "/fixture/stats\0", "/fixture/sta\0ts",
    "/fixture/stats\0suffix", " \0 ", "\0\0"] as $directory) {
    $GLOBALS['reads'] = [];
    $report = pmssResourceBuildReport($directory,
        [[], 'fixtur01', null, 'Fixtur01', 'www-data', new \stdClass(), '../etc', 'fixtur01', 'fixtur02']);
    $rows[] = [$report, $GLOBALS['reads']];
}
PHP)));
    }

    public function testUsableDirectoriesKeepExactPathsRowsAndTotals(): void
    {
        $directories = ['/fixture/stats', 'relative/stats', '.', '/', '/fixture/stats/',
            '/fixture/stats//', ' spaced directory ', "\tstats\n"];
        $row = \pmssResourceReportTemplate();
        foreach (\ResourceStatsAccumulator::RAW_METRICS as $metric) {
            $row[$metric] = array_fill_keys(['month', 'week', 'day', 'hour'], 1.0);
        }
        $expected = [];
        foreach ($directories as $directory) {
            $expected[] = [['rows' => ['fixtur01' => $row], 'missing' => ['fixtur02'], 'totals' => $row],
                [$directory.'/fixtur01', $directory.'/fixtur02']];
        }
        $this->assertEquals($expected,
            $this->pmssRunInlinePhpJson($this->fixture().'$directories = '.var_export($directories, true).';'.FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ($directories as $directory) {
    $GLOBALS['reads'] = [];
    $rows[] = [pmssResourceBuildReport($directory, ['fixtur01', 'fixtur02']), $GLOBALS['reads']];
}
PHP)));
    }

    public function testEmptyAccountListsKeepEmptyReportsForAllDirectories(): void
    {
        $this->assertEquals(array_fill(0, 5, [[
            'rows' => [], 'missing' => [], 'totals' => \pmssResourceReportTemplate(),
        ], []]), $this->pmssRunInlinePhpJson($this->fixture().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['', "\0", '/fixture/stats', '.', '/'] as $directory) {
    $GLOBALS['reads'] = [];
    $rows[] = [pmssResourceBuildReport($directory, []), $GLOBALS['reads']];
}
PHP)));
    }

    /** Intercept the scripts/lib/resources/show.php read boundary; use the real row projection. */
    private function fixture(): string
    {
        return $this->pmssLibraryFixture('ResourceReportDirectoryInputFixture', 'scripts/lib/resources/show.php', <<<'PHP'
function pmssReadSerializedArrayFile($path) {
    $GLOBALS['reads'][] = $path;
    return basename($path) === 'fixtur01' ? array_fill_keys(\ResourceStatsAccumulator::RAW_METRICS,
        ['raw' => array_fill_keys(['month', 'week', 'day', 'hour'], 1.0)]) : null;
}
PHP);
    }
}
