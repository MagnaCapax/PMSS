<?php
/** Lock customer server-report text and probe ordering using synthetic observations. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

final class StatsServerCharacterizationTest extends LibraryFixtureTestCase
{
    public function testServerReportKeepsBytesAndReadBoundaries(): void
    {
        $results = $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('StatsServerFixture', 'etc/skel/www/statsServer.php', <<<'PHP'
function pmssInfoShellExec($command, $label) {
    $GLOBALS['trace'][] = [$command, $label];
    return $GLOBALS['uptime'];
}
function pmssCustomerFileRead($path, $verified) {
    $GLOBALS['trace'][] = [$path, $verified];
    return $GLOBALS['files'][$path] ?? null;
}
PHP).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$memory = "MemTotal: 2048 kB\nMemAvailable: 1024 kB\nSwapTotal: 4096 kB\nSwapFree: 3072 kB\n";
$some = 'some avg10=1.20 avg60=2.30 avg300=3.40';
$full = 'full avg10=0.10 avg60=0.20 avg300=0.30';
foreach (['both', 'some', 'full', 'missing', 'invalid', 'empty', 'partial', 'duplicate', 'uptime-error'] as $case) {
    $GLOBALS['trace'] = [];
    $GLOBALS['uptime'] = ['output' => "  synthetic uptime\n", 'error' => null];
    if ($case === 'uptime-error') $GLOBALS['uptime'] = ['output' => null, 'error' => 'Uptime unavailable'];
    $GLOBALS['files'] = ['/proc/meminfo' => $memory, '/proc/pressure/memory' => $some."\n".$full];
    if ($case === 'some') $GLOBALS['files']['/proc/pressure/memory'] = $some;
    if ($case === 'full') $GLOBALS['files']['/proc/pressure/memory'] = $full;
    if ($case === 'missing') $GLOBALS['files']['/proc/meminfo'] = null;
    if ($case === 'invalid') $GLOBALS['files']['/proc/meminfo'] = 'not counters';
    if ($case === 'empty') $GLOBALS['files']['/proc/meminfo'] = '';
    if ($case === 'partial') $GLOBALS['files']['/proc/meminfo'] = "MemTotal: 2048 kB\n";
    if ($case === 'duplicate') $GLOBALS['files']['/proc/meminfo'] .= "MemTotal: 5120 kB\n";
    $rows[$case] = [pmssStatsServerResourceTextBuild(), $GLOBALS['trace']];
}
PHP)
        );
        foreach ($results as $case => [$actual, $trace]) {
            $expected = ($case === 'uptime-error' ? 'Uptime unavailable' : 'synthetic uptime')."\n\nMemory usage:\n";
            $expectedTrace = [['uptime', 'Uptime'], ['/proc/meminfo', true]];
            if (in_array($case, ['missing', 'invalid', 'empty'], true)) {
                $expected .= "Failed to read /proc/meminfo\n";
            } else {
                $expected .= 'Memory total:'.str_repeat(' ', 10).($case === 'duplicate' ? '5' : '2')." MiB\n"
                    .'Memory available:'.str_repeat(' ', 6).($case === 'partial' ? '0' : '1')." MiB\n"
                    .'Swap total:'.str_repeat(' ', 12).($case === 'partial' ? '0' : '4')." MiB\n"
                    .'Swap free:'.str_repeat(' ', 13).($case === 'partial' ? '0' : '3')." MiB\n";
                $expected .= $case === 'full' ? "Memory pressure: unavailable\n"
                    : "Memory pressure (some):  1.20 / 2.30 / 3.40\n".($case === 'some' ? '' : "Memory pressure (full):  0.10 / 0.20 / 0.30\n");
                $expectedTrace[] = ['/proc/pressure/memory', true];
            }
            $this->assertSame([$expected, $expectedTrace], [$actual, $trace], $case);
        }
    }
}
