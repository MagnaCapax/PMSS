<?php
/** Verify quiet status evidence in scripts/lib/runtime/system.php without systemd or command execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/TextContainerTestCase.php';

final class RuntimeSystemdQuietStatusSafetyTest extends TextContainerTestCase
{
    /** Load the real gates and wrappers beside intercepted runtime and execution observations. */
    private function fixtureScript(): string
    {
        return $this->pmssInputObservationFixture('RuntimeSystemdQuietFixture', 'scripts/lib/runtime/system.php', <<<'PHP'
function is_dir($path) { return observe(['runtime', $path], $GLOBALS['available'], 'runtime'); }
function exec($command, &$output, &$rc) {
    observe(['execute', $command], null, 'execute');
    if ($GLOBALS['assignStatus']) $rc = $GLOBALS['status'];
    return $GLOBALS['result'];
}
$GLOBALS['available'] = $GLOBALS['assignStatus'] = true;
$GLOBALS['status'] = 0;
$GLOBALS['result'] = '';
PHP
            , ['observe', 'operationObserve', 'operationFaultRows']);
    }

    public function testMalformedExecutionCannotCertifySuccessOrConsumeInputs(): void
    {
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunTextContainerFixture(
            $this->fixtureScript(), '', <<<'PHP'
    $failures = [];
    foreach (['is-active', 'is-enabled'] as $action) foreach (array_merge(
        [null, false, true, 0, 1, -1, 0.0, INF, -INF, NAN], array_values($containers)) as $index => $result) {
        $GLOBALS['result'] = $result;
        if (operationObserve(__NAMESPACE__.'\\pmssSystemdUnitQuietStatus', [$action, 'fixture.service']) !== [false, [
            ['runtime', '/run/systemd/system'], ['execute', 'systemctl '.$action." --quiet 'fixture.service'"],
        ]]) $failures[] = [$action, $index];
    }
    return [$failures, ftell($stream)];
PHP));
    }

    public function testOnlyIntegerZeroStatusAuthorizesNativeTextResults(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['', '0', 'ignored output', " \t\r\n", "ignored\0output"] as $result) {
    foreach ([null, false, true, 0, 1, 3, 127, -1, '0', 0.0, [], new \stdClass()] as $status) {
        foreach (['is-active', 'is-enabled'] as $action) {
            if (pmssSystemdUnitQuietStatus($action, 'fixture.service') !== ($status === 0)) $rows[] = $action;
        }
    }
}
// An executor that does not publish an exit status must not leave an undefined read or reuse success.
$GLOBALS['assignStatus'] = false;
if (pmssSystemdUnitQuietStatus('is-active', 'fixture.service') !== false) $rows[] = 'missing status';
restore_error_handler();
PHP)));
    }

    public function testWrappersPreserveActionsUnitBytesAndProbeOrder(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (['pmssSystemdUnitIsActive' => 'is-active', 'pmssSystemdUnitIsEnabled' => 'is-enabled'] as $name => $action) {
    foreach (['fixture.service', ' fixture@unit.timer ', 'fixture'] as $unit) foreach ([0, 3] as $status) {
        if (operationObserve(__NAMESPACE__.'\\'.$name, [$unit]) !== [$status === 0, [
            ['runtime', '/run/systemd/system'], ['execute', 'systemctl '.$action.' --quiet '.escapeshellarg($unit)],
        ]]) $rows[] = [$name, $unit, $status];
    }
}
PHP)));
    }

    public function testRejectedGatesKeepNullWithoutExecution(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([
    ['restart', 'fixture.service', true, []], ['is-active ', 'fixture.service', true, []],
    ['is-active', 'fixture.service', false, [['runtime', '/run/systemd/system']]],
    ['is-enabled', 'fixture.service', null, [['runtime', '/run/systemd/system']]],
    ['is-active', '', true, [['runtime', '/run/systemd/system']]],
    ['is-enabled', '-fixture.service', true, [['runtime', '/run/systemd/system']]],
    ['is-active', "fixture.service\0", true, [['runtime', '/run/systemd/system']]],
] as $index => [$action, $unit, $available, $events]) {
    if (operationObserve(__NAMESPACE__.'\\pmssSystemdUnitQuietStatus', [$action, $unit]) !== [null, $events]) $rows[] = $index;
}
PHP)));
    }

    public function testObservationFaultsKeepTheirOriginalIdentity(): void
    {
        $this->assertSame([], $this->pmssRunInlinePhpJson(
            $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach (operationFaultRows(array_fill_keys(['runtime', 'execute'], 'observation fault'),
    __NAMESPACE__.'\\pmssSystemdUnitQuietStatus', ['is-active', 'fixture.service']) as [$result, $identity]) {
    if ($result !== null || !$identity) $rows[] = 'observation fault';
}
PHP)));
    }
}
