<?php
/** Verify resource report directory guards and path forwarding without filesystem probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/resources/show.php';

class ResourceReportDirectoryInputSafetyTest extends TestCase
{
    public function testUnusableDirectoriesKeepMissingAccountsWithoutReading(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['', "\0", "\0/fixture/stats", "/fixture/stats\0", "/fixture/sta\0ts",
    "/fixture/stats\0suffix", " \0 ", "\0\0"] as $directory) {
    $GLOBALS['reads'] = [];
    $report = pmssResourceBuildReport($directory,
        [[], 'fixtur01', null, 'Fixtur01', 'www-data', new \stdClass(), '../etc', 'fixtur01', 'fixtur02']);
    $rows[] = [$report, $GLOBALS['reads']];
}
echo json_encode($rows);
PHP;
        $this->assertEquals(array_fill(0, 8, [[
            'rows' => [], 'missing' => ['fixtur01', 'www-data', 'fixtur01', 'fixtur02'],
            'totals' => \pmssResourceReportTemplate(),
        ], []]), $this->pmssRunInlinePhpJson($script));
    }

    public function testUsableDirectoriesKeepExactPathsRowsAndTotals(): void
    {
        $directories = ['/fixture/stats', 'relative/stats', '.', '/', '/fixture/stats/',
            '/fixture/stats//', ' spaced directory ', "\tstats\n"];
        $script = $this->fixture().'$directories = '.var_export($directories, true).';'.<<<'PHP'
$rows = [];
foreach ($directories as $directory) {
    $GLOBALS['reads'] = [];
    $rows[] = [pmssResourceBuildReport($directory, ['fixtur01', 'fixtur02']), $GLOBALS['reads']];
}
echo json_encode($rows);
PHP;
        $row = \pmssResourceReportTemplate();
        foreach (\ResourceStatsAccumulator::RAW_METRICS as $metric) {
            $row[$metric] = array_fill_keys(['month', 'week', 'day', 'hour'], 1.0);
        }
        $expected = [];
        foreach ($directories as $directory) {
            $expected[] = [['rows' => ['fixtur01' => $row], 'missing' => ['fixtur02'], 'totals' => $row],
                [$directory.'/fixtur01', $directory.'/fixtur02']];
        }
        $this->assertEquals($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testEmptyAccountListsKeepEmptyReportsForAllDirectories(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['', "\0", '/fixture/stats', '.', '/'] as $directory) {
    $GLOBALS['reads'] = [];
    $rows[] = [pmssResourceBuildReport($directory, []), $GLOBALS['reads']];
}
echo json_encode($rows);
PHP;
        $this->assertEquals(array_fill(0, 5, [[
            'rows' => [], 'missing' => [], 'totals' => \pmssResourceReportTemplate(),
        ], []]), $this->pmssRunInlinePhpJson($script));
    }

    /** Intercept the scripts/lib/resources/show.php read boundary; use the real row projection. */
    private function fixture(): string
    {
        $script = <<<'PHP'
namespace ResourceReportDirectoryInputFixture;
function pmssReadSerializedArrayFile($path) {
    $GLOBALS['reads'][] = $path;
    return basename($path) === 'fixtur01' ? array_fill_keys(\ResourceStatsAccumulator::RAW_METRICS,
        ['raw' => array_fill_keys(['month', 'week', 'day', 'hour'], 1.0)]) : null;
}
PHP;
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/resources/show.php', 'ResourceReportDirectoryInputFixture');
    }
}
