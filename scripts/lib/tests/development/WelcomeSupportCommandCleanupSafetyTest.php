<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

/** Exercise only command capture from etc/skel/www/welcome.php, without launching Pikkumies. */
class WelcomeSupportCommandCleanupSafetyTest extends TestCase
{
    public function testEveryOwnedCleanupStageIsAttemptedAfterIoFaults(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('WelcomeSupportCommandFixture').<<<'PHP'
function proc_open($command, $descriptor, &$pipes) {
    launchRecord([$command, $descriptor]);
    if ($GLOBALS['case'] === 'launch-false') return false;
    return processOpen($pipes, [0, 1, 2]);
}
function fwrite($handle, $data) {
    $GLOBALS['input'] = [$GLOBALS['names'][(int) $handle], $data];
    return observe('write', $GLOBALS['case'] === 'write-false' ? false : strlen($data));
}
function stream_get_contents($handle, $length) {
    $index = $GLOBALS['names'][(int) $handle];
    $GLOBALS['reads'][] = [$index, $length];
    return observe('read-'.$index, $GLOBALS['case'] === 'read-false' ? false
        : ($index === 1 ? ($GLOBALS['case'] === 'stderr' ? '' : " \tfixture output\n") : " fixture error\n"));
}
function fclose($handle) {
    return releaseThenObserve('close-'.$GLOBALS['names'][(int) $handle], $handle, true);
}
function proc_close($process) {
    return releaseThenObserve('reap', $process, $GLOBALS['case'] === 'zero-exit' ? 0 : 7);
}
PHP;
        // The page's top level performs requests; isolate its existing command function only.
        $source = $this->pmssReadRepoFile('etc/skel/www/welcome.php');
        $start = strpos($source, 'function pmssWelcomeHomeSupportPikkumiesRun(');
        $end = strpos($source, '/** What the customer reads for each `pikkumies ask` exit code');
        $this->assertTrue($start !== false && $end !== false && $end > $start);
        $script .= substr($source, $start, $end - $start);
        $script .= <<<'PHP'
$rows = [];
foreach (json_decode(getenv('PMSS_TEST_WELCOME_COMMAND_CLEANUP'), true) as [$case, $keys]) foreach (caseKinds($keys, $keys !== []) as $kind) {
    $GLOBALS['case'] = $case;
    $GLOBALS['reads'] = [];
    $GLOBALS['input'] = null;
    [$result, $caught, $live] = operationCaptureAndClose(__NAMESPACE__.'\\pmssWelcomeHomeSupportPikkumiesRun',
        ['/fixture/pikkumies', ['ask', 'two words'], "fixture request\n", 20]);
    $rows[] = [$result, $caught === $GLOBALS['lastFault'], $live, $GLOBALS['events'],
        $GLOBALS['launch'], $GLOBALS['input'], $GLOBALS['reads']];
}
echo json_encode($rows);
PHP;
        $normal = ['open', 'write', 'close-0', 'read-1', 'read-2', 'close-1', 'close-2', 'reap'];
        $writeFault = ['open', 'write', 'close-0', 'close-1', 'close-2', 'reap'];
        $readFault = ['open', 'write', 'close-0', 'read-1', 'close-1', 'close-2', 'reap'];
        $cases = [
            ['success', [], $normal, [7, 'fixture output']],
            ['zero-exit', [], $normal, [0, 'fixture output']],
            ['stderr', [], $normal, [7, 'fixture error']],
            ['write-false', [], $normal, [7, 'fixture output']],
            ['read-false', [], $normal, [7, '']],
            ['launch-false', [], ['open'], [-1, '']],
        ];
        // Both throwable families cover every I/O/cleanup boundary and later-fault precedence.
        $faultTraces = [
            [['open'], ['open']],
            [['write'], $writeFault],
            [['close-0'], $writeFault],
            [['read-1'], $readFault],
            [['read-2'], $normal],
            [['close-1'], $normal],
            [['close-2'], $normal],
            [['reap'], $normal],
            [['write', 'close-0', 'close-1', 'close-2', 'reap'], $writeFault],
            [['read-1', 'close-1'], $readFault],
        ];
        foreach ($faultTraces as [$keys, $events]) $cases[] = ['fault', $keys, $events, null];
        $expected = [];
        $launch = ["timeout --kill-after=5s 20 '/fixture/pikkumies' 'ask' 'two words'",
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']]];
        foreach ($cases as [, $keys, $events, $result]) {
            $reads = [];
            foreach ([1 => 65536, 2 => 4096] as $pipe => $limit) {
                if (in_array('read-'.$pipe, $events, true)) $reads[] = [$pipe, $limit];
            }
            $input = in_array('write', $events, true) ? [0, "fixture request\n"] : null;
            array_push($expected, ...array_fill(0, $keys === [] ? 1 : 2, [$result, true, false, $events, $launch, $input, $reads]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script,
            ['PMSS_TEST_WELCOME_COMMAND_CLEANUP' => json_encode($cases)]));
    }
}
