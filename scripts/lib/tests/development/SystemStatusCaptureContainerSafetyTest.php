<?php
/** Verify scripts/lib/systemStatus/probes.php capture containers without host probes or command execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../systemStatus.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once __DIR__.'/../../testing/inputFixture.php';

final class SystemStatusCaptureContainerSafetyTest extends TestCase
{
    /** Export the strict context resolver beside a capture shim and fixed host selectors. */
    private function fixtureScript(): string
    {
        return \PMSS\Testing\ProcessFixture\source('SystemStatusCaptureContainerFixture', ['observe', 'operationObserve', 'warningsThrow'])
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/systemStatus.php'), true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function pmssResolvePathFromEnv($key, $default) { return '/fixture/sources'; }
function getDistroCodename() { return 'bookworm'; }
function pmssCommandCapture($command, $timeout) {
    return observe(['capture', $command, $timeout], $GLOBALS['response'], 'capture');
}
function runObserve($response, $dependencies = []) {
    $GLOBALS['response'] = $response;
    $run = pmssStatusContextResolve($dependencies)['runCommand'];
    return operationObserve($run, ['fixture version']);
}
warningsThrow();
PHP
            .\pmssTestingFunctionExport('pmssStatusContextResolve', 'SystemStatusCaptureContainerFixture', [], true);
    }

    public function testMalformedContainersCannotSupplyOutputOrInvokeLookupHooks(): void
    {
        $this->assertSame([[[], 0, 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('tool 1.0', static function ($containers, $stream) {
    $arrayLike = new class(['stdout' => 'tool 1.0']) extends \ArrayObject {
        public $calls = 0;
        public function offsetExists($key): bool { ++$this->calls; throw new \Error('unexpected capture lookup'); }
    };
    $failures = [];
    foreach (array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, NAN, '', 'capture'],
        array_values($containers), [$arrayLike, new \ArrayObject(['stdout' => 'tool 1.0'])]) as $index => $response) {
        if (runObserve($response) !== ['', [['capture', 'fixture version', 15]]]) $failures[] = $index;
    }
    return [$failures, ftell($stream), $arrayLike->calls];
}));
PHP));
    }

    public function testNativeArraysStillRejectMalformedOutputWithoutConversionOrConsumption(): void
    {
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().<<<'PHP'
echo json_encode(\pmssTestingTextContainerCapture('tool 1.0', static function ($containers, $stream) {
    $failures = [];
    $cases = [[], ['rc' => 0], ['stderr' => 'tool 1.0']];
    foreach (array_merge([null, false, true, 0, 1, 0.0, INF, NAN], array_values($containers),
        iterator_to_array(\pmssTestingNulInsertions('tool 1.0'))) as $stdout) $cases[] = ['stdout' => $stdout];
    foreach ($cases as $index => $response) {
        if (runObserve($response) !== ['', [['capture', 'fixture version', 15]]]) $failures[] = $index;
    }
    return [$failures, ftell($stream)];
}));
PHP));
    }

    public function testNativeTextKeepsTrimmingAndExistingExitStatusPolicy(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$failures = [];
foreach (['tool 1.0', " \ttool 1.0\r\n", '0', '', " \t\r\n", "tool 1.0\nsecond line"] as $stdout) {
    // Version probes historically retain output even when a command exits nonzero.
    foreach ([[], ['rc' => 0], ['rc' => 1], ['rc' => 124], ['rc' => 127]] as $fields) {
        if (runObserve($fields + ['stdout' => $stdout, 'stderr' => new \stdClass()]) !==
            [trim($stdout), [['capture', 'fixture version', 15]]]) $failures[] = $stdout;
    }
}
echo json_encode($failures);
PHP));
    }

    public function testCaptureFaultsPropagateWithTheirOriginalIdentity(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson($this->fixtureScript().<<<'PHP'
$failures = [];
foreach ([\RuntimeException::class, \Error::class] as $kind) {
    $fault = $GLOBALS['faults']['capture'] = new $kind('capture fault');
    [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\runObserve', [['stdout' => 'tool 1.0']]);
    if ($result !== null || $caught !== $fault || $GLOBALS['events'] !==
        [['capture', 'fixture version', 15]]) $failures[] = $kind;
}
echo json_encode($failures);
PHP));
    }

    public function testInjectedRunnerStillBypassesNativeCapture(): void
    {
        $this->assertSame(['injected', [['override', 'fixture version']]], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().<<<'PHP'
echo json_encode(runObserve(new \stdClass(), ['runCommand' => static function ($command) {
    return observe(['override', $command], 'injected');
}]));
PHP));
    }
}
