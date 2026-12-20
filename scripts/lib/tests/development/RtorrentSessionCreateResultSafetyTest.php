<?php
/** Verify rTorrent session-creation diagnostics and continuation without host operations. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class RtorrentSessionCreateResultSafetyTest extends TestCase
{
    public function testNonzeroStatusesWarnAndKeepTheStartAttempt(): void
    {
        foreach ([1, 2, 124, 255, -1] as $rc) {
            $expected = $this->expected();
            $expected['messages'][] = "[WARN] Failed to create rTorrent session directory for fixtur01 (rc={$rc})";
            $this->assertSame($expected, $this->observe(['rc' => $rc]));
        }
    }

    public function testSuccessfulCreationKeepsArgumentsAndHasNoWarning(): void
    {
        $this->assertSame($this->expected(), $this->observe(['rc' => 0]));
    }

    public function testTimeoutStillStopsBeforeContinuationWithoutAnotherWarning(): void
    {
        foreach ([0, 1, 124, 137] as $rc) {
            $expected = $this->expected();
            $expected['continued'] = false;
            $expected['exit'] = 1;
            $this->assertSame($expected, $this->observe(['rc' => $rc, 'timed_out' => true]));
        }
    }

    public function testExistingSessionSkipsCreationAndDiagnostics(): void
    {
        $expected = $this->expected();
        $expected['messages'] = $expected['commands'] = [];
        $this->assertSame($expected, $this->observe(['existing' => true]));
    }

    public function testCommandThrowablesRetainIdentityAndSkipTheWarning(): void
    {
        foreach (['RuntimeException', 'Error'] as $fault) {
            $expected = $this->expected();
            $expected['continued'] = false;
            $expected['fault'] = true;
            $this->assertSame($expected, $this->observe(['fault' => $fault]));
        }
    }

    /** Pin the command and deadline independently of the phase's result handling. */
    private function expected(): array
    {
        return ['messages' => ['Creating rTorrent session directory for fixtur01'],
            'commands' => [['fixtur01', "mkdir -m 755 -p -- '/home/fixtur01/session'", 15, 'rtorrent']],
            'continued' => true, 'exit' => null, 'fault' => null];
    }

    /** Run scripts/lib/rtorrent/startPreflight.php with isolated probes and no real commands. */
    private function observe(array $case): array
    {
        $source = substr($this->pmssReadRepoFile('scripts/lib/rtorrent/startPreflight.php'), 6);
        // Shutdown observes the phase's real early-exit paths, as in RtorrentStartFixture.
        $source = preg_replace('/\bexit\(/', 'fixtureExit(', $source);
        return $this->pmssRunInlinePhpJson(
            'namespace RtorrentSessionCreateFixture;$GLOBALS["case"] = '.var_export($case, true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/processFixtureCapture.php'), true).';'.<<<'PHP'
function logmsg($message) { $GLOBALS['result']['messages'][] = $message; }
function is_file($path) { return false; }
function file_exists($path) { return false; }
function is_dir($path) { return $GLOBALS['case']['existing'] ?? false; }
function pmssUserWatchdogProcessPids($user, $pattern, $excluded, &$rc, &$output) {
    $rc = 0; $output = []; return [];
}
function rtorrentProcessExecutorPids($user, &$rc, &$output) {
    $rc = 0; $output = []; return ['all' => []];
}
function pmssBuildUserShellCommand($user, $command) { return [$user, $command]; }
function pmssUserWatchdogCommandRun($command, $seconds, $user, $service) {
    $GLOBALS['result']['commands'][] = [$command[0], $command[1], $seconds, $service];
    if ($GLOBALS['fault'] !== null) throw $GLOBALS['fault'];
    return ['rc' => $GLOBALS['case']['rc'] ?? 0, 'timed_out' => $GLOBALS['case']['timed_out'] ?? false];
}
function fixtureExit($code) { $GLOBALS['result']['exit'] = $code; exit($code); }
$GLOBALS['result'] = ['messages' => [], 'commands' => [], 'continued' => false, 'exit' => null, 'fault' => null];
$type = $GLOBALS['case']['fault'] ?? null;
$GLOBALS['fault'] = $type === null ? null : ($type === 'Error' ? new \Error('command fault') : new \RuntimeException('command fault'));
register_shutdown_function(static function () { echo json_encode($GLOBALS['result']); });
\PMSS\Testing\ProcessFixture\warningsThrow();
$user = 'fixtur01';
$home = '/home/fixtur01';
PHP
            .'try { eval('.var_export('namespace RtorrentSessionCreateFixture;'.$source, true).');'
            .'$GLOBALS["result"]["continued"] = true; } catch (\Throwable $error) {'
            .'$GLOBALS["result"]["fault"] = $error === $GLOBALS["fault"]; }');
    }
}
