<?php
/** Verify command working-directory evidence without filesystem probes or child launches. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';

class RuntimeCommandCwdEvidenceSafetyTest extends TestCase
{
    private const FAILURE = ['rc' => 17, 'stdout' => '', 'stderr' => 'unsafe proc_open cwd',
        'timed_out' => false, 'launch_failed' => true, 'pipe_failed' => false];

    /** Both truthy and falsy corruption retain the existing launch-failure result. */
    public function testUnknownDirectoryEvidenceCannotAuthorizeEitherLaunchMode(): void
    {
        $this->assertSame([array_fill(0, 44, [self::FAILURE, [['directory', '/fixture/work']]]),
            true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('1', static function ($containers) {
    // Conversion hooks and caller-owned resources cannot establish directory availability.
    $rows = [];
    foreach ([false, true] as $inherited) {
        foreach (array_merge([null, false, 0, 1, -1, 0.0, 1.0, INF, NAN, '', '0', '1', 'true'], $containers) as $value) {
            $GLOBALS['directory'] = $value;
            $rows[] = captureObserve('/fixture/work', $inherited);
        }
    }
    return $rows;
}));
PHP));
    }

    /** Positive probe stubs must not let malformed raw paths reach filesystem operations. */
    public function testMalformedPathBytesStopBeforeDirectoryProbes(): void
    {
        $this->assertSame(array_fill(0, 10, [self::FAILURE, []]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([false, true] as $inherited) {
    foreach (['', "\0", "\0/fixture/work", "/fixture/wo\0rk", "/fixture/work\0"] as $path) {
        $rows[] = captureObserve($path, $inherited);
    }
}
echo json_encode($rows);
PHP));
    }

    /** Preserve literal paths and the inherited-terminal mode's existing omission of cwd. */
    public function testNativeSuccessAndOmittedDirectoriesPreserveLaunchArguments(): void
    {
        $paths = [null, '/fixture/work', 'relative/work', '/fixture/with spaces', "/fixture/tail\n", '0'];
        $expected = [];
        $failure = array_replace(self::FAILURE, ['stderr' => 'fixture launch failed']);
        foreach ([false, true] as $inherited) foreach ($paths as $path) {
            $events = $path === null ? [] : [['directory', $path]];
            if (!$inherited) $events = array_merge($events, [['wrap', 'fixture-command', 0], 'descriptor']);
            $events[] = ['open', 'fixture-command', $inherited ? [] : [0 => ['pipe', 'r']],
                $inherited ? null : $path, null];
            $expected[] = [$failure, $events];
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->fixture()
            .'$paths = '.var_export($paths, true).';'.<<<'PHP'
$rows = [];
foreach ([false, true] as $inherited) foreach ($paths as $path) {
    $rows[] = captureObserve($path, $inherited);
}
echo json_encode($rows);
PHP));
    }

    /** Probe exceptions and errors keep their identity without process setup or retry. */
    public function testDirectoryProbeFaultsPropagateBeforeAnyLaunch(): void
    {
        $this->assertSame(array_fill(0, 4, [null, true, [['directory', '/fixture/work']]]),
            $this->pmssRunInlinePhpJson($this->fixture().<<<'PHP'
$rows = [];
foreach ([false, true] as $inherited) foreach (caseKinds(['directory' => 'directory probe fault']) as $kind) {
    [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\captureObserve', ['/fixture/work', $inherited]);
    $rows[] = [$result, $caught === $GLOBALS['faults']['directory'], $GLOBALS['events']];
}
echo json_encode($rows);
PHP));
    }

    /** Intercept scripts/lib/runtime/commandProcess.php before any real process can be acquired. */
    private function fixture(): string
    {
        return \PMSS\Testing\ProcessFixture\source('CommandCwdEvidenceFixture', ['observe', 'operationObserve', 'caseKinds'])
            .'require_once '.var_export(dirname(__DIR__, 2).'/runtime/filesystem.php', true).';'
            .'require_once '.var_export(dirname(__DIR__, 2).'/testing/inputFixture.php', true).';'.<<<'PHP'
function is_dir($path) { return observe(['directory', $path], $GLOBALS['directory'], 'directory'); }
function pmssCommandProcessGroupWrap($command, $timeout) { return observe(['wrap', $command, $timeout], $command, 'wrap'); }
function pmssProcessPipeDescriptorSpec() { return observe('descriptor', [0 => ['pipe', 'r']]); }
function proc_open($command, $descriptor, &$pipes, $cwd = null, $env = null) {
    // Record forwarding while refusing acquisition; no child or host descriptor is created.
    return observe(['open', $command, $descriptor, $cwd, $env], false, 'open');
}
function captureObserve($cwd, $inherited) {
    return operationObserve(__NAMESPACE__.'\\pmssCommandProcessCapture',
        ['fixture-command', 'fixture-command', 0, 0, false, 'fixture launch failed', 17,
            false, 'fixture stream failure', $cwd, null, $inherited]);
}
$GLOBALS['directory'] = true;
// Suppressed warnings must fail the fixture too, rather than hide an invalid observation.
\PMSS\Testing\ProcessFixture\warningsThrow();
PHP
            .$this->pmssInlinePhpLibraryInNamespace('scripts/lib/runtime/commandProcess.php', 'CommandCwdEvidenceFixture');
    }
}
