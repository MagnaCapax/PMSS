<?php
/** Verify runtime availability evidence without executable or systemd host probes. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/runtime/commandLookup.php';
require_once dirname(__DIR__, 2).'/runtime/system.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

final class RuntimeAvailabilityProbeSafetyTest extends TestCase
{
    /** Export the real gates beside intercepted probes; retain global runtime dependencies. */
    private function fixtureScript(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('RuntimeAvailabilityFixture', ['observe', 'operationObserve']).'require_once '
            .var_export($this->pmssRepoPath('scripts/lib/runtime.php'), true).';require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function shell_exec($command) { return observe(['lookup', $command], $GLOBALS['resolved'], 'lookup'); }
function is_executable($path) { return observe(['executable', $path], $GLOBALS['evidence'], 'executable'); }
function is_dir($path) { return observe(['directory', $path], $GLOBALS['evidence'], 'directory'); }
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
        $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandPath', [' php ']) === [
            $evidence === true ? '/fixture/bin/php' : '',
            [['lookup', "command -v 'php' 2>/dev/null"], ['executable', '/fixture/bin/php']],
        ];
        foreach ([null, '/fixture/systemd'] as $path) {
            $checks[] = operationObserve(__NAMESPACE__.'\\pmssSystemdRuntimeAvailable', $path === null ? [] : [$path]) === [$evidence === true,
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

    public function testInvalidRuntimePathsNeverReachTheDirectoryProbe(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$checks = [];
// Even a successful probe must not certify invalid bytes; faults detect any accidental probe.
$GLOBALS['evidence'] = true;
$GLOBALS['faults']['directory'] = new \RuntimeException('unexpected directory probe');
foreach (['', "\0", "\0/fixture/systemd", "/fixture/\0systemd", "/fixture/systemd\0", "/fixture/systemd\0/other"] as $path) {
    $checks[] = operationObserve(__NAMESPACE__.'\\pmssSystemdRuntimeAvailable', [$path]) === [false, []];
}
echo json_encode($checks);
PHP;
        $this->assertSame(array_fill(0, 6, true), $this->pmssRunInlinePhpJson($script));
    }

    public function testValidRuntimePathsRetainExactBytesAndNativeEvidencePolicy(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$checks = [];
foreach ([true, false, null, 0, 1, '1'] as $evidence) {
    $GLOBALS['evidence'] = $evidence;
    // Preserve relative paths, separators and whitespace rather than normalizing the caller's path.
    foreach (['/fixture/systemd', 'relative/systemd', '/', '/fixture/systemd/', ' /fixture/systemd ', "\t/fixture/systemd\n"] as $path) {
        $checks[] = operationObserve(__NAMESPACE__.'\\pmssSystemdRuntimeAvailable', [$path]) === [
            $evidence === true, [['directory', $path]],
        ];
    }
}
echo json_encode($checks);
PHP;
        $this->assertSame(array_fill(0, 36, true), $this->pmssRunInlinePhpJson($script));
    }

    public function testInvalidLookupInputsAndCapturesNeverReachTheExecutableProbe(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$observed = \pmssTestingTextContainerCapture('/fixture/bin/php', static function ($containers, $stream) {
    $checks = [];
    $GLOBALS['evidence'] = true;
    $GLOBALS['resolved'] = '/fixture/bin/php';
    foreach (['', '../php', 'php;id', "php\0", "php\nother"] as $binary) {
        $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandPath', [$binary]) === ['', []];
    }
    foreach (array_merge([null, false, true, 0, 1, '', 'relative/php', "/fixture/php\0",
        "/fixture/php\nwarning", "/fixture/php\rwarning"], array_values($containers)) as $resolved) {
        $GLOBALS['resolved'] = $resolved;
        $checks[] = operationObserve(__NAMESPACE__.'\\pmssCommandPath', ['php']) === ['', [['lookup', "command -v 'php' 2>/dev/null"]]];
    }
    return [$checks, ftell($stream)];
});
echo json_encode($observed);
PHP;
        $this->assertSame([[array_fill(0, 24, true), 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }
}
