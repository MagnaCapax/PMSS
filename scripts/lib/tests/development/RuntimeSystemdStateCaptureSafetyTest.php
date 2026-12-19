<?php
/** Verify state capture evidence in scripts/lib/runtime/system.php without systemd or command execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

final class RuntimeSystemdStateCaptureSafetyTest extends TextContainerTestCase
{
    /** Load scripts/lib/runtime/system.php beside intercepted runtime and shell observations. */
    private function fixtureScript(): string
    {
        return $this->pmssObservationLibraryFixture('RuntimeSystemdStateFixture', 'scripts/lib/runtime/system.php', 'require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function is_dir($path) { return observe(['runtime', $path], $GLOBALS['available'], 'runtime'); }
function shell_exec($command) { return observe(['capture', $command], $GLOBALS['state'], 'capture'); }
$GLOBALS['available'] = true;
PHP
            , ['observe', 'operationObserve', 'operationFaultRows']);
    }

    public function testMalformedCapturesKeepEmptyFallbackWithoutConversionOrConsumption(): void
    {
        // The shared capture also records all conversion hooks and input-stream ownership.
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunTextContainerFixture(
            $this->fixtureScript(), 'masked', <<<'PHP'
    $failures = [];
    foreach (['is-active', 'is-enabled'] as $action) foreach (array_merge(
        [null, false, true, 0, 1, -1, 0.0, 1.0, INF, -INF, NAN], array_values($containers)) as $index => $state) {
        $GLOBALS['state'] = $state;
        if (operationObserve(__NAMESPACE__.'\\pmssSystemdUnitState', [$action, 'fixture.service']) !== ['', [
            ['runtime', '/run/systemd/system'], ['capture', 'systemctl '.$action." 'fixture.service' 2>/dev/null"],
        ]]) $failures[] = [$action, $index];
    }
    return [$failures, ftell($stream)];
PHP));
    }

    public function testNulAnywhereCannotSupplyARecognizedState(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['is-active', 'is-enabled'] as $action) {
    foreach (['active', 'inactive', 'failed', 'masked', 'enabled', 'enabled-runtime', ''] as $text) {
        foreach (\pmssTestingNulInsertions($text) as $offset => $state) {
            if (pmssSystemdUnitState($action, 'fixture.service') !== '') $rows[] = [$action, $text, $offset];
        }
    }
}
PHP)));
    }

    public function testValidTextPreservesTrimmingCommandBytesAndLegacyUnknownStates(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['is-active', 'is-enabled'] as $action) foreach (['fixture.service', ' fixture@unit.timer '] as $unit) {
    foreach (['', " \t\r\n", 'active', 'inactive', 'failed', 'masked', 'enabled-runtime', '0',
        " \t enabled \r\n", "unknown\nextra"] as $state) {
        if (operationObserve(__NAMESPACE__.'\\pmssSystemdUnitState', [$action, $unit]) !== [trim($state), [
            ['runtime', '/run/systemd/system'], ['capture', 'systemctl '.$action.' '.escapeshellarg($unit).' 2>/dev/null'],
        ]]) $rows[] = [$action, $unit, $state];
    }
}
PHP)));
    }

    public function testRejectedGatesKeepNullAndNeverCapture(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([
    ['restart', 'fixture.service', true, []],
    ['is-active ', 'fixture.service', true, []],
    ['is-active', 'fixture.service', false, [['runtime', '/run/systemd/system']]],
    ['is-enabled', 'fixture.service', null, [['runtime', '/run/systemd/system']]],
    ['is-active', '', true, [['runtime', '/run/systemd/system']]],
    ['is-enabled', '-fixture.service', true, [['runtime', '/run/systemd/system']]],
    ['is-active', "fixture.service\0", true, [['runtime', '/run/systemd/system']]],
] as $index => [$action, $unit, $available, $events]) {
    if (operationObserve(__NAMESPACE__.'\\pmssSystemdUnitState', [$action, $unit]) !== [null, $events]) $rows[] = $index;
}
PHP)));
    }

    public function testCaptureFaultsKeepTheirOriginalIdentity(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$GLOBALS['state'] = '';
foreach (['is-active', 'is-enabled'] as $action) foreach (operationFaultRows(['capture' => 'capture fault'],
    __NAMESPACE__.'\\pmssSystemdUnitState', [$action, 'fixture.service']) as [$result, $identity]) {
    if ($result !== null || !$identity) $rows[] = $action;
}
PHP)));
    }
}
