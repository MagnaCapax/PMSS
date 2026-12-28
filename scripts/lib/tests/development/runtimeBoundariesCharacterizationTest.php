<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once dirname(__DIR__, 2).'/runtime.php';

/** Lock the runtime include surface, value bytes and both process observation policies. */
class RuntimeBoundariesCharacterizationTest extends EntrypointFixtureTestCase
{
    public function testEnvironmentAloneExportsEveryResponsibilityWithoutOutput(): void
    {
        $this->assertSame(['', '/var/log/pmss', '/var/run/pmss', '/var/lib/pmss', "printf 'a b' '0'",
            12, 1572864, [0, PHP_INT_MAX, null, PHP_INT_MIN, null, -1, null, null],
            [1 => ['a', 'b'], 2 => ['0']], [0.25], true], $this->pmssRunRepoInlinePhpRequireJson(
            'scripts/lib/testing/outputFixture.php',
            '[, $output] = pmssTestingStdoutCapture(static function () { require_once '.var_export(dirname(__DIR__, 2).'/runtime/environment.php', true).'; }); echo json_encode([$output, '
            .'pmssLogDir(), pmssRuntimeDir(), pmssStateDir(), pmssBuildCommand("printf", ["a b", "0"]), '
            .'pmssUnsignedDecimalIntParse("00012"), pmssParseSizeToBytes("1.5 MiB"), '
            .'array_map("pmssIntAdd", [0, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MIN, PHP_INT_MIN, PHP_INT_MAX, null, 0], '
            .'[0, 0, 1, 0, -1, PHP_INT_MIN, 0, null]), '
            .'iterator_to_array(pmssConfigTextRows("#skip\\na b\\n0", 1)), '
            .'pmssIopingSamplesMsFromOutput("time=250 us"), function_exists("pmssCommandPath")]);',
            ['PMSS_LOG_DIR' => '', 'PMSS_RUNTIME_DIR' => '', 'PMSS_STATE_DIR' => ''], '2>/dev/null', true));
    }

    public function testByteFormattingKeepsPromotionRoundingAndMinimumUnits(): void
    {
        foreach ([
            [0, 1, 0, '0 B'], [1023, 1, 0, '1023 B'], [1024, 1, 0, '1.0 KiB'],
            [1048575, 1, 0, '1024.0 KiB'], [1048576, 2, 0, '1.00 MiB'],
            [512, 3, 1, '0.500 KiB'], [-1024, 1, 0, '-1024 B'], [-1024, 1, 1, '-1.0 KiB'],
            [0, 2, 99, '0.00 PiB'], [1024, 0, -1, '1 KiB'], [1125899906842624, 1, 0, '1.0 PiB'],
        ] as [$bytes, $precision, $minimum, $expected]) {
            $this->assertSame($expected, \pmssFormatBytes($bytes, $precision, $minimum));
        }
    }

    public function testShellConstructionKeepsScalarAndAccountArgumentBytes(): void
    {
        $this->assertSame("'' '0' '' '1' 'a b' 'quote'\\''end'",
            \pmssCommandArgvShellQuote([null, 0, false, true, 'a b', "quote'end"]));
        $this->assertSame('printf', \pmssBuildCommand('printf'));
        $this->assertSame("printf '' '0'", \pmssBuildCommand('printf', ['', 0]));
        $this->assertSame("su 'fixtur01' -c 'printf \"a b\"'",
            \pmssBuildUserShellCommand('fixtur01', 'printf "a b"'));
        $this->assertSame("su -s '/bin/bash' -c 'printf \"a b\"' 'fixtur01'",
            \pmssBuildUserShellCommand('fixtur01', 'printf "a b"', '/bin/bash'));
    }

    public function testProcessPollingKeepsModeSpecificBoundariesAndExitFallbacks(): void
    {
        $exited = ['running' => false, 'exitcode' => 7];
        $running = ['running' => true, 'exitcode' => -1];
        $pipedBackoff = [];
        foreach ([500, 1000, 2000, 4000, 8000, 16000, 32000, 64000, 100000, 100000] as $pause) {
            array_push($pipedBackoff, ['status'], ['sleep', $pause]);
        }
        array_push($pipedBackoff, ['status'], ['close']);
        foreach ([
            // A terminal polls past equality; a bounded piped child times out there.
            [false, 5, [$running, $exited], [10, 15], false, 124, true, [['status'], ['timeout']]],
            [true, 5, [$running, $exited], [10, 15], false, 7, false, [['status'], ['sleep', 200000], ['status'], ['close']]],
            [false, 5, [$running, $exited], [10, 14], false, 7, false, [['status'], ['sleep', 500], ['status'], ['close']]],
            // Piped polling backs off to 100 ms and stays there; the terminal cadence is fixed.
            [false, 5, array_merge(array_fill(0, 10, $running), [$exited]), array_fill(0, 11, 10), false, 7, false, $pipedBackoff],
            [true, 5, [$running, $running, $running, $exited], array_fill(0, 4, 10), false, 7, false,
                [['status'], ['sleep', 200000], ['status'], ['sleep', 200000], ['status'], ['sleep', 200000], ['status'], ['close']]],
            [true, 5, [$running], [10, 16], false, 124, true, [['status'], ['timeout']]],
            // Failed status reads keep the inherited and piped policies distinct.
            [false, 5, [false], [10], false, 124, true, [['status'], ['timeout']]],
            [true, 5, [false], [10], false, -1, false, [['status'], ['close']]],
            [false, 5, [$exited], [10], false, 7, false, [['status'], ['close']]],
            [true, 5, [$exited], [10], false, 7, false, [['status'], ['close']]],
            [false, 0, [], [10], false, -1, false, [['close']]],
            [true, 0, [$running, $exited], [10], false, 7, false, [['status'], ['sleep', 200000], ['status'], ['close']]],
            [false, 5, [], [10], true, 124, true, [['timeout']]],
        ] as [$inherited, $timeout, $statuses, $times, $drainTimeout, $rc, $timedOut, $tail]) {
            $expected = ['rc' => $rc, 'stdout' => $inherited ? '' : 'out', 'stderr' => $inherited ? '' : 'err',
                'timed_out' => $timedOut, 'launch_failed' => false, 'pipe_failed' => false];
            $trace = array_merge([['open', $inherited]], $inherited ? [] : [['drain']], $tail);
            // Supply the real pipe descriptor helper while keeping process I/O stubbed.
            $this->assertSame([$expected, $trace], $this->pmssRunInlinePhpJson(
                $this->pmssLibraryFixture('RuntimeProcessCharacterization', 'scripts/lib/runtime/commandProcess.php',
                    $this->pmssEntrypointFileSource('scripts/lib/tests/fixtures/runtimeProcessCharacterization.php', [])
                    .'require_once '.var_export(dirname(__DIR__, 2).'/runtime/commandPipes.php', true).';')
                .'$GLOBALS["case"] = '.var_export(['inherited' => $inherited, 'timeout' => $timeout,
                'statuses' => $statuses, 'times' => $times, 'drain_timeout' => $drainTimeout], true).';'.<<<'PHP'
$GLOBALS['trace'] = [];
$result = pmssCommandProcessCapture('fixture-command', 'fixture-command', $GLOBALS['case']['timeout'],
    0, false, '', 1, false, '', null, null, $GLOBALS['case']['inherited']);
echo json_encode([$result, $GLOBALS['trace']]);
PHP));
        }
    }
}
