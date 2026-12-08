<?php
/** Verify runtime availability evidence without executable or systemd host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/runtime/commandLookup.php';
require_once dirname(__DIR__, 2).'/runtime/system.php';

final class RuntimeAvailabilityProbeSafetyTest extends TestCase
{
    /** Export the real gates beside intercepted probes; retain global runtime dependencies. */
    private function fixtureScript(): string
    {
        $script = 'namespace RuntimeAvailabilityFixture;require_once '
            .var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function shell_exec($command) { $GLOBALS['events'][] = ['lookup', $command]; return $GLOBALS['resolved']; }
function is_executable($path) { $GLOBALS['events'][] = ['executable', $path]; return $GLOBALS['evidence']; }
function is_dir($path) { $GLOBALS['events'][] = ['directory', $path]; return $GLOBALS['evidence']; }
PHP;
        return $script.\pmssTestingFunctionExports(['pmssCommandBinaryNameIsSafe',
            'pmssCommandPathCandidateIsSafe', 'pmssCommandPath', 'pmssSystemdRuntimeAvailable'],
            'RuntimeAvailabilityFixture');
    }

    public function testOnlyNativeTrueEstablishesExecutableOrRuntimeAvailability(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$observed = \pmssTestingTextContainerCapture('1', static function ($containers, $stream) {
    $values = array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1'], array_values($containers));
    $checks = [];
    foreach ($values as $evidence) {
        $GLOBALS['evidence'] = $evidence;
        // Successful discovery retains legacy trimming and the exact lookup command.
        $GLOBALS['resolved'] = " \t/fixture/bin/php\r\n";
        $GLOBALS['events'] = [];
        $checks[] = [pmssCommandPath(' php '), $GLOBALS['events']] === [
            $evidence === true ? '/fixture/bin/php' : '',
            [['lookup', "command -v 'php' 2>/dev/null"], ['executable', '/fixture/bin/php']],
        ];
        foreach ([null, '/fixture/systemd'] as $path) {
            $GLOBALS['events'] = [];
            $available = $path === null ? pmssSystemdRuntimeAvailable() : pmssSystemdRuntimeAvailable($path);
            $checks[] = [$available, $GLOBALS['events']] === [$evidence === true,
                [['directory', $path ?? '/run/systemd/system']]];
        }
    }
    return [$checks, ftell($stream)];
});
echo json_encode($observed);
PHP;
        // Both probes reject containers without conversion hooks or input-stream consumption.
        $this->assertSame([[array_fill(0, 66, true), 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testInvalidLookupInputsAndCapturesNeverReachTheExecutableProbe(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$observed = \pmssTestingTextContainerCapture('/fixture/bin/php', static function ($containers, $stream) {
    $checks = [];
    $GLOBALS['evidence'] = true;
    $GLOBALS['resolved'] = '/fixture/bin/php';
    foreach (['', '../php', 'php;id', "php\0", "php\nother"] as $binary) {
        $GLOBALS['events'] = [];
        $checks[] = [pmssCommandPath($binary), $GLOBALS['events']] === ['', []];
    }
    foreach (array_merge([null, false, true, 0, 1, '', 'relative/php', "/fixture/php\0",
        "/fixture/php\nwarning", "/fixture/php\rwarning"], array_values($containers)) as $resolved) {
        $GLOBALS['resolved'] = $resolved;
        $GLOBALS['events'] = [];
        $checks[] = [pmssCommandPath('php'), $GLOBALS['events']] === ['', [['lookup', "command -v 'php' 2>/dev/null"]]];
    }
    return [$checks, ftell($stream)];
});
echo json_encode($observed);
PHP;
        $this->assertSame([[array_fill(0, 24, true), 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }
}
