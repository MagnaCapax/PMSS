<?php
/** Verify ioping target refusal and valid command forwarding without host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

class IopingTargetInputSafetyTest extends TestCase
{
    public function testMalformedTargetsStopBeforeAcquisitionAcrossAllWrappers(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach (['-', '--', '--help', '-W', '-c1000000', '--interval=0', "-\npath",
    "\0/fixture", "/fixture\0", "/fix\0ture"] as $target) {
    foreach ([false, true] as $keep) {
        $GLOBALS['events'] = [];
        $rows[] = [[pmssIopingProbeOutput($target, $keep), pmssIopingAverageMs($target),
            pmssIopingMedianMs($target, $keep)], $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 20, [[null, null, null], []]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testMissingAndBlankTargetsStillReturnUnavailableWithoutCapture(): void
    {
        $script = $this->fixture().<<<'PHP'
$rows = [];
foreach ([null, '', ' ', "\t\n"] as $target) {
    $GLOBALS['events'] = [];
    $rows[] = [pmssIopingProbeOutput($target), $GLOBALS['events']];
}
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, 4, [null, [['lookup', 'ioping']]]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testValidTargetsKeepCommandBytesKeepFlagLockAndTimeout(): void
    {
        $script = $this->fixture().<<<'PHP'
[$targets, $GLOBALS['flock']] = json_decode(getenv('PMSS_TEST_IOPING_TARGETS'), true);
$rows = [];
foreach ($targets as $target) {
    foreach ([false, true] as $keep) {
        $GLOBALS['events'] = [];
        $rows[] = [pmssIopingProbeOutput($target, $keep), $GLOBALS['events']];
    }
}
echo json_encode($rows);
PHP;
        // Check original bytes: leading spaces are path bytes, and ./ protects dash-named paths.
        $targets = ['/', '/fixture/data', 'relative/data', './-name', "/fixture/space 'path",
            ' -relative', 'relative/-child'];
        foreach ([false, true] as $flock) {
            $expected = [];
            foreach ($targets as $target) {
                foreach ([false, true] as $keep) {
                    $argv = ['/fixture/bin/ioping', '-c', '60', '-i', '0.1', '-w', '12'];
                    if ($keep) $argv[] = '-k';
                    $argv = array_merge($argv, ['-D', $target]);
                    $command = implode(' ', array_map('escapeshellarg', $argv));
                    $events = [['lookup', 'ioping'], ['quote', $argv], ['lookup', 'flock']];
                    if ($flock) {
                        $name = 'pmss-ioping-'.(preg_replace('#[^A-Za-z0-9]+#', '-', trim($target, '/')) ?: 'root').'.lock';
                        $events[] = ['lock', $name];
                        $command = "'/fixture/bin/flock' -xn -E 75 '/fixture/probe.lock' ".$command;
                    }
                    $events[] = ['capture', $command, 60];
                    $expected[] = ['time=2 ms', $events];
                }
            }
            $this->assertSame($expected, $this->pmssRunInlinePhpJson($script,
                ['PMSS_TEST_IOPING_TARGETS' => json_encode([$targets, $flock])]));
        }
    }

    /** Intercept scripts/lib/runtime/ioping.php acquisition while using real quoting helpers. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('IopingTargetInputFixture', ['observe']).<<<'PHP'
function pmssCommandPath($name) {
    return observe(['lookup', $name], $name === 'flock' && !$GLOBALS['flock'] ? '' : '/fixture/bin/'.$name, 'lookup');
}
function pmssCommandArgvShellQuote($argv) {
    observe(['quote', $argv], null, 'quote');
    return \pmssCommandArgvShellQuote($argv);
}
function pmssRuntimeLockPath($name) { return observe(['lock', $name], '/fixture/probe.lock', 'lock'); }
function pmssCommandCapture($command, $timeout) {
    return observe(['capture', $command, $timeout], ['rc' => 0, 'stdout' => " time=2 ms\n", 'stderr' => ''], 'capture');
}
$GLOBALS['flock'] = false;
PHP;
        $script .= 'require_once '.var_export(dirname(__DIR__, 2).'/runtime.php', true).';';
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/ioping.php',
            'IopingTargetInputFixture');
    }
}
