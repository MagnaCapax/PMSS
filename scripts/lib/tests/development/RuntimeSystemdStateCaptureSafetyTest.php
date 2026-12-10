<?php
/** Verify state capture evidence in scripts/lib/runtime/system.php without systemd or command execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/runtime/system.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

final class RuntimeSystemdStateCaptureSafetyTest extends TestCase
{
    /** Export the real state gates beside intercepted runtime and shell observations. */
    private function fixtureScript(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('RuntimeSystemdStateFixture', ['observe', 'operationObserve']).'require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function is_dir($path) { return observe(['runtime', $path], $GLOBALS['available'], 'runtime'); }
function shell_exec($command) {
    observe(['capture', $command], null, 'capture');
    if (isset($GLOBALS['fault'])) throw $GLOBALS['fault'];
    return $GLOBALS['state'];
}
$GLOBALS['available'] = true;
PHP;
        return $script.\pmssTestingFunctionExports(['pmssSystemdRuntimeAvailable', 'pmssSystemdUnitNameIsSafe',
            'pmssSystemdUnitStateActionNameIsSafe', 'pmssSystemdUnitState'], 'RuntimeSystemdStateFixture');
    }

    public function testMalformedCapturesKeepEmptyFallbackWithoutConversionOrConsumption(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$observed = \pmssTestingTextContainerCapture('masked', static function ($containers, $stream) {
    $failures = [];
    $values = array_merge([null, false, true, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN], array_values($containers));
    foreach (['is-active', 'is-enabled'] as $action) foreach ($values as $index => $state) {
        $GLOBALS['state'] = $state;
        if (operationObserve(__NAMESPACE__.'\\pmssSystemdUnitState', [$action, 'fixture.service']) !== ['', [
            ['runtime', '/run/systemd/system'], ['capture', 'systemctl '.$action." 'fixture.service' 2>/dev/null"],
        ]]) $failures[] = [$action, $index];
    }
    return [$failures, ftell($stream)];
});
echo json_encode($observed);
PHP;
        // The shared capture also records all conversion hooks and input-stream ownership.
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testNulAnywhereCannotSupplyARecognizedState(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$failures = [];
foreach (['is-active', 'is-enabled'] as $action) {
    foreach (['active', 'inactive', 'failed', 'masked', 'enabled', 'enabled-runtime', ''] as $text) {
        foreach (\pmssTestingNulInsertions($text) as $offset => $state) {
            $GLOBALS['state'] = $state;
            if (pmssSystemdUnitState($action, 'fixture.service') !== '') $failures[] = [$action, $text, $offset];
        }
    }
}
echo json_encode($failures);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    public function testValidTextPreservesTrimmingCommandBytesAndLegacyUnknownStates(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$failures = [];
foreach (['is-active', 'is-enabled'] as $action) foreach (['fixture.service', ' fixture@unit.timer '] as $unit) {
    foreach (['', " \t\r\n", 'active', 'inactive', 'failed', 'masked', 'enabled-runtime', '0',
        " \t enabled \r\n", "unknown\nextra"] as $state) {
        $GLOBALS['state'] = $state;
        if (operationObserve(__NAMESPACE__.'\\pmssSystemdUnitState', [$action, $unit]) !== [trim($state), [
            ['runtime', '/run/systemd/system'], ['capture', 'systemctl '.$action.' '.escapeshellarg($unit).' 2>/dev/null'],
        ]]) $failures[] = [$action, $unit, $state];
    }
}
echo json_encode($failures);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    public function testRejectedGatesKeepNullAndNeverCapture(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$failures = [];
foreach ([
    ['restart', 'fixture.service', true, []],
    ['is-active ', 'fixture.service', true, []],
    ['is-active', 'fixture.service', false, [['runtime', '/run/systemd/system']]],
    ['is-enabled', 'fixture.service', null, [['runtime', '/run/systemd/system']]],
    ['is-active', '', true, [['runtime', '/run/systemd/system']]],
    ['is-enabled', '-fixture.service', true, [['runtime', '/run/systemd/system']]],
    ['is-active', "fixture.service\0", true, [['runtime', '/run/systemd/system']]],
] as $index => [$action, $unit, $available, $events]) {
    $GLOBALS['available'] = $available;
    if (operationObserve(__NAMESPACE__.'\\pmssSystemdUnitState', [$action, $unit]) !== [null, $events]) $failures[] = $index;
}
echo json_encode($failures);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    public function testCaptureFaultsKeepTheirOriginalIdentity(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$failures = [];
foreach (['is-active', 'is-enabled'] as $action) foreach ([\RuntimeException::class, \Error::class] as $type) {
    $GLOBALS['fault'] = new $type('capture fault');
    [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssSystemdUnitState', [$action, 'fixture.service']);
    if ($result !== null || $caught !== $GLOBALS['fault']) $failures[] = [$action, $type];
}
echo json_encode($failures);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }
}
