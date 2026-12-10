<?php
/** Verify quiet status evidence in scripts/lib/runtime/system.php without systemd or command execution. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/runtime/system.php';
require_once dirname(__DIR__, 2).'/testing/inputFixture.php';
require_once dirname(__DIR__, 2).'/testing/processFixture.php';

final class RuntimeSystemdQuietStatusSafetyTest extends TestCase
{
    /** Export the real gates and wrappers beside intercepted runtime and execution observations. */
    private function fixtureScript(): string
    {
        $script = \PMSS\Testing\ProcessFixture\source('RuntimeSystemdQuietFixture', ['observe', 'operationObserve']).'require_once '
            .var_export($this->pmssRepoPath('scripts/lib/testing/inputFixture.php'), true).';'.<<<'PHP'
function is_dir($path) { return observe(['runtime', $path], $GLOBALS['available'], 'runtime'); }
function exec($command, &$output, &$rc) {
    observe(['execute', $command], null, 'execute');
    if ($GLOBALS['assignStatus']) $rc = $GLOBALS['status'];
    return $GLOBALS['result'];
}
$GLOBALS['available'] = $GLOBALS['assignStatus'] = true;
$GLOBALS['status'] = 0;
$GLOBALS['result'] = '';
PHP;
        return $script.\pmssTestingFunctionExports(['pmssSystemdRuntimeAvailable', 'pmssSystemdUnitNameIsSafe',
            'pmssSystemdUnitStateActionNameIsSafe', 'pmssSystemdUnitQuietStatus',
            'pmssSystemdUnitIsActive', 'pmssSystemdUnitIsEnabled'], 'RuntimeSystemdQuietFixture');
    }

    public function testMalformedExecutionCannotCertifySuccessOrConsumeInputs(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$observed = \pmssTestingTextContainerCapture('', static function ($containers, $stream) {
    $failures = [];
    $values = array_merge([null, false, true, 0, 1, -1, 0.0, INF, -INF, NAN], array_values($containers));
    foreach (['is-active', 'is-enabled'] as $action) foreach ($values as $index => $result) {
        $GLOBALS['result'] = $result;
        if (operationObserve(__NAMESPACE__.'\\pmssSystemdUnitQuietStatus', [$action, 'fixture.service']) !== [false, [
            ['runtime', '/run/systemd/system'], ['execute', 'systemctl '.$action." --quiet 'fixture.service'"],
        ]]) $failures[] = [$action, $index];
    }
    return [$failures, ftell($stream)];
});
echo json_encode($observed);
PHP;
        $this->assertSame([[[], 0], true, false, 0, 0, 0], $this->pmssRunInlinePhpJson($script));
    }

    public function testOnlyIntegerZeroStatusAuthorizesNativeTextResults(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$failures = [];
foreach (['', '0', 'ignored output', " \t\r\n", "ignored\0output"] as $result) {
    foreach ([null, false, true, 0, 1, 3, 127, -1, '0', 0.0, [], new \stdClass()] as $status) {
        $GLOBALS['result'] = $result;
        $GLOBALS['status'] = $status;
        foreach (['is-active', 'is-enabled'] as $action) {
            if (pmssSystemdUnitQuietStatus($action, 'fixture.service') !== ($status === 0)) $failures[] = $action;
        }
    }
}
// An executor that does not publish an exit status must not leave an undefined read or reuse success.
$GLOBALS['assignStatus'] = false;
\PMSS\Testing\ProcessFixture\warningsThrow();
if (pmssSystemdUnitQuietStatus('is-active', 'fixture.service') !== false) $failures[] = 'missing status';
restore_error_handler();
echo json_encode($failures);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    public function testWrappersPreserveActionsUnitBytesAndProbeOrder(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$failures = [];
foreach (['pmssSystemdUnitIsActive' => 'is-active', 'pmssSystemdUnitIsEnabled' => 'is-enabled'] as $name => $action) {
    foreach (['fixture.service', ' fixture@unit.timer ', 'fixture'] as $unit) foreach ([0, 3] as $status) {
        $GLOBALS['status'] = $status;
        if (operationObserve(__NAMESPACE__.'\\'.$name, [$unit]) !== [$status === 0, [
            ['runtime', '/run/systemd/system'], ['execute', 'systemctl '.$action.' --quiet '.escapeshellarg($unit)],
        ]]) $failures[] = [$name, $unit, $status];
    }
}
echo json_encode($failures);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    public function testRejectedGatesKeepNullWithoutExecution(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$failures = [];
foreach ([
    ['restart', 'fixture.service', true, []], ['is-active ', 'fixture.service', true, []],
    ['is-active', 'fixture.service', false, [['runtime', '/run/systemd/system']]],
    ['is-enabled', 'fixture.service', null, [['runtime', '/run/systemd/system']]],
    ['is-active', '', true, [['runtime', '/run/systemd/system']]],
    ['is-enabled', '-fixture.service', true, [['runtime', '/run/systemd/system']]],
    ['is-active', "fixture.service\0", true, [['runtime', '/run/systemd/system']]],
] as $index => [$action, $unit, $available, $events]) {
    $GLOBALS['available'] = $available;
    if (operationObserve(__NAMESPACE__.'\\pmssSystemdUnitQuietStatus', [$action, $unit]) !== [null, $events]) $failures[] = $index;
}
echo json_encode($failures);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    public function testObservationFaultsKeepTheirOriginalIdentity(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$failures = [];
foreach (['runtime', 'execute'] as $phase) foreach ([\RuntimeException::class, \Error::class] as $type) {
    $fault = $GLOBALS['faults'][$phase] = new $type('observation fault');
    [$result, $caught] = \pmssTestingOperationCapture(__NAMESPACE__.'\\pmssSystemdUnitQuietStatus', ['is-active', 'fixture.service']);
    if ($result !== null || $caught !== $fault) $failures[] = [$phase, $type];
    $GLOBALS['faults'] = [];
}
echo json_encode($failures);
PHP;
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }
}
