<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
// processFixtureCapture.php records leaks before native fixture teardown.
require_once __DIR__.'/../../testing/processFixture.php';

/** Account command faults use memory streams; no child is launched or signalled. */
class AccountAgentCommandCleanupSafetyTest extends TestCase
{
    public function testCommandFaultsAttemptEveryOwnedCleanupStage(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('AccountAgentCommandCleanupFixture').<<<'PHP'
function proc_open($command, $descriptor, &$pipes, $cwd, $env) {
    launchRecord([$command, $descriptor, $cwd, $env], false);
    if ($GLOBALS['case'] === 'launch-failed') return false;
    return processOpen($pipes, ['close-0', 'close-1']);
}
function fclose($handle) { return release($GLOBALS['names'][(int) $handle], $handle, true); }
function stream_get_contents($handle) {
    return observe('read', $GLOBALS['case'] === 'read-failed' ? false : "fixture output\n");
}
function proc_terminate($process) { return observe('terminate', $GLOBALS['case'] !== 'terminate-failed'); }
function proc_close($process) { return release('reap', $process, 7); }
PHP;
        $script .= $this->pmssInlinePhpLibraryInNamespace('etc/skel/bin/pmssAccountAgent.php', 'AccountAgentCommandCleanupFixture');
        $script .= <<<'PHP'
$rows = [];
foreach (json_decode(getenv('PMSS_TEST_AGENT_COMMAND_CLEANUP'), true) as [$case, $keys]) foreach (caseKinds($keys, $keys !== []) as $kind) {
    $GLOBALS['case'] = $case;
    [$result, $caught, $live] = operationCaptureAndClose(__NAMESPACE__.'\\pmssAgentRun',
        [['fixture-command', 'two words'], ['PMSS_FIXTURE' => 'yes']]);
    $rows[] = [$result, $caught === $GLOBALS['lastFault'], $live, $GLOBALS['events'], $GLOBALS['launch']];
}
echo json_encode($rows);
PHP;
        $normal = ['open', 'close-0', 'read', 'close-1', 'reap'];
        $readFault = ['open', 'close-0', 'read', 'close-1', 'terminate', 'reap'];
        $cases = [['success', [], $normal, [7, "fixture output\n"]],
            ['read-failed', [], $normal, [7, '']],
            ['launch-failed', [], ['open'], [1, 'Could not launch command']]];
        // Each stage fails before or after releasing its resource; combined faults check precedence.
        $faultTraces = [
            [['close-0-1-before'], ['open', 'close-0', 'close-0', 'close-1', 'terminate', 'reap']],
            [['close-0-1-after'], ['open', 'close-0', 'close-1', 'terminate', 'reap']],
            [['read'], $readFault],
            [['close-1-1-before'], ['open', 'close-0', 'read', 'close-1', 'close-1', 'terminate', 'reap']],
            [['close-1-1-after'], $readFault],
            [['reap-1-before'], array_merge($normal, ['terminate', 'reap'])],
            [['reap-1-after'], $normal],
            [['read', 'close-1-1-after'], $readFault],
            [['read', 'terminate'], $readFault],
            [['read', 'reap-1-after'], $readFault],
            [['read', 'close-1-1-after', 'terminate', 'reap-1-after'], $readFault],
            [['close-0-1-before', 'close-0-2-after'], ['open', 'close-0', 'close-0', 'close-1', 'terminate', 'reap']],
        ];
        foreach ($faultTraces as [$keys, $events]) $cases[] = ['fault', $keys, $events, null];
        $cases[] = ['terminate-failed', ['read'], $readFault, null];
        $launch = ["'fixture-command' 'two words' 2>&1", [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], null, ['PMSS_FIXTURE' => 'yes']];
        $expected = [];
        foreach ($cases as [, $keys, $events, $result])
            array_push($expected, ...array_fill(0, $keys === [] ? 1 : 2, [$result, true, false, $events, $launch]));
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script, ['PMSS_TEST_AGENT_COMMAND_CLEANUP' => json_encode($cases)]));
    }
}
