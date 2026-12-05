<?php
/** Verify ioping capture evidence and timeout fallbacks without launching probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class IopingCaptureSafetyTest extends TestCase
{
    public function testMalformedContainersStatusesAndConsumedFieldsRemainUnavailable(): void
    {
        $output = $this->output();
        $captures = [null, false, true, 0, 1.0, '0', 'capture', [], ['stdout' => $output], ['rc' => 0]];
        foreach ([null, false, true, '0', '0suffix', '124', '137oops', '', 0.0, 0.5, -0.5,
            124.0, 137.5, INF, NAN, [], [0]] as $status) {
            $captures[] = ['rc' => $status, 'stdout' => $output, 'stderr' => $output];
        }
        foreach ([null, false, true, 0, 1.5, [], ['time=1 ms']] as $value) {
            $captures[] = ['rc' => 0, 'stdout' => $value, 'stderr' => $output];
            $captures[] = ['rc' => 0, 'stdout' => '', 'stderr' => $value];
        }
        $script = $this->fixture().'$captures = '.var_export($captures, true).';'.<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate();
$text = \pmssTestingStringableValue('', new \RuntimeException('unexpected text conversion'));
foreach ([$stream, new \stdClass(), $text] as $value) {
    $captures[] = $value;
    $captures[] = ['rc' => $value, 'stdout' => 'time=1 ms'];
    $captures[] = ['rc' => 0, 'stdout' => $value, 'stderr' => 'time=1 ms'];
    $captures[] = ['rc' => 0, 'stdout' => '', 'stderr' => $value];
}
$rows = [];
foreach ($captures as $capture) {
    $GLOBALS['capture'] = $capture;
    $GLOBALS['events'] = [];
    $rows[] = [[pmssIopingProbeOutput('/fixture/data'), pmssIopingAverageMs('/fixture/data'),
        pmssIopingMedianMs('/fixture/data')], $GLOBALS['events']];
}
\fclose($stream);
echo json_encode($rows);
PHP;
        $this->assertSame(array_fill(0, count($captures) + 12, [[null, null, null], $this->calls()]),
            $this->pmssRunInlinePhpJson($script));
    }

    public function testNativeStatusesPreserveStreamPrecedenceAndCensoredTimeouts(): void
    {
        $output = $this->output();
        $valid = [$output, 4.5, 2.0];
        $censored = ['censored time=60000 ms', null, 60000.0];
        $cases = [
            [['rc' => 0, 'stdout' => " \n".$output."\n", 'stderr' => "ignored\0"], $valid],
            [['rc' => 0, 'stdout' => '', 'stderr' => $output], $valid],
            [['rc' => 0, 'stdout' => $output], $valid],
            [['rc' => 0, 'stdout' => " \n", 'stderr' => $output], [null, null, null]],
            [['rc' => 0, 'stdout' => ''], [null, null, null]],
            [['rc' => 0, 'stdout' => $output."\0", 'stderr' => $output], [null, null, null]],
        ];
        foreach ([1, 75, -1, 255] as $status) $cases[] = [['rc' => $status], [null, null, null]];
        foreach ([124, 137] as $status) {
            foreach ([null, false, true, 0, [], ['time=1 ms'], '', $output."\0"] as $value) {
                $cases[] = [['rc' => $status, 'stdout' => $value, 'stderr' => $output], $censored];
            }
            $cases[] = [['rc' => $status], $censored];
            $cases[] = [['rc' => $status, 'stdout' => $output],
                ["time=1.000000 ms\ntime=3.000000 ms\ncensored time=60000 ms", null, 3.0]];
        }
        $script = $this->fixture().'$cases = '.var_export($cases, true).';'.<<<'PHP'
$rows = [];
foreach ($cases as [$capture]) {
    $GLOBALS['capture'] = $capture;
    $GLOBALS['events'] = [];
    $rows[] = [[pmssIopingProbeOutput('/fixture/data'), pmssIopingAverageMs('/fixture/data'),
        pmssIopingMedianMs('/fixture/data')], $GLOBALS['events']];
}
echo json_encode($rows, JSON_PRESERVE_ZERO_FRACTION);
PHP;
        $expected = [];
        foreach ($cases as $case) $expected[] = [$case[1], $this->calls()];
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testTimeoutAndUnusedStreamsNeverConvertObjectsOrConsumeResources(): void
    {
        $script = $this->fixture().<<<'PHP'
$stream = \pmssTestingMemoryStreamCreate('time=1 ms');
$text = \pmssTestingStringableValue('', new \RuntimeException('unexpected text conversion'));
$rows = [];
foreach ([$stream, new \stdClass(), $text] as $value) {
    foreach ([124, 137, 75] as $status) {
        $GLOBALS['capture'] = ['rc' => $status, 'stdout' => $value, 'stderr' => $value];
        $rows[] = pmssIopingProbeOutput('/fixture/data');
    }
    $GLOBALS['capture'] = ['rc' => 0, 'stdout' => 'time=2 ms', 'stderr' => $value];
    $rows[] = pmssIopingProbeOutput('/fixture/data');
}
$rows[] = \ftell($stream);
\fclose($stream);
echo json_encode($rows);
PHP;
        $expected = array_merge(...array_fill(0, 3, ['censored time=60000 ms',
            'censored time=60000 ms', null, 'time=2 ms']));
        $expected[] = 0;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    /** Pin the existing command and hard timeout independently of the capture decoder. */
    private function calls(): array
    {
        return array_fill(0, 3, ["'/fixture/bin/ioping' '-c' '60' '-i' '0.1' '-w' '12' '-D' '/fixture/data'", 60]);
    }

    private function output(): string { return "time=1 ms\ntime=3 ms\nmin/avg/max/mdev = 1 ms / 4.5 ms / 5 ms / 0 ms"; }

    /** Intercept scripts/lib/runtime/ioping.php lookup and capture; no host command or lock is used. */
    private function fixture(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('IopingCaptureSafetyFixture', ['observe']).'require_once '
            .var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function pmssCommandPath($name) { return $name === 'ioping' ? '/fixture/bin/ioping' : ''; }
function pmssCommandCapture($command, $timeout) {
    return observe([$command, $timeout], $GLOBALS['capture'], 'capture');
}
\set_error_handler(static function ($level, $message) { throw new \ErrorException($message, 0, $level); });
PHP;
        $script .= 'require_once '.var_export(dirname(__DIR__, 2).'/runtime.php', true).';';
        return $script.$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/ioping.php', 'IopingCaptureSafetyFixture');
    }
}
