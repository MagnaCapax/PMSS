<?php
/** Characterize Deluge credential lifecycle results, retry order and secret-free diagnostics. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once dirname(__DIR__, 2).'/user/delugePasswords.php';
require_once dirname(__DIR__, 2).'/testing/filesystem.php';

final class DelugeCredentialLifecycleCharacterizationTest extends TestCase
{
    private function fixtureScript(): string
    {
        $script = 'namespace DelugeLifecycleFixture;'.<<<'PHP'
function pmssDelugeAuthPath($user) { return '/fixture/auth'; }
function pmssDelugeWebConfPath($user) { return '/fixture/web.conf'; }
function pmssDelugeAuthLocalclientPasswordRead($path) { return $GLOBALS['current']; }
function pmssDelugeTemplateLocalclientPassword() { return 'template-token'; }
function pmssDelugeLegacyLocalclientPassword($password) { return $password === 'retired'; }
function pmssDelugeServicePasswordGenerate() { $GLOBALS['events'][] = ['generate']; return 'generated-service'; }
function pmssDelugeServicePasswordApply($user, $password) {
    $GLOBALS['events'][] = ['apply', $user, $password];
    if ($GLOBALS['fault'] !== null) throw $GLOBALS['fault'];
    return $GLOBALS['success'];
}
function pmssDelugeWebPasswordWrite($path, $password, $owner) {
    $GLOBALS['events'][] = ['web', $path, $password, $owner]; return $GLOBALS['success'];
}
function function_exists($name) { return $GLOBALS['loggerAvailable']; }
function pmssLogStatus($level, $message, $code) { $GLOBALS['events'][] = ['log', $level, $message, $code]; }
PHP;
        $functions = ['pmssEnsureDelugeServicePassword', 'pmssDelugeServicePasswordRotate'];
        // Export by reflection so the same characterization can run against the unsplit include.
        if (\function_exists('pmssDelugeServicePasswordCreate')) $functions[] = 'pmssDelugeServicePasswordCreate';
        return $script.\pmssTestingFunctionExports($functions, 'DelugeLifecycleFixture');
    }

    public function testEnsureAndRotateKeepResultsAndDiagnosticsAcrossSuccessAndFailure(): void
    {
        $script = $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$GLOBALS['fault'] = null;
foreach ([
    ['pmssEnsureDelugeServicePassword', '', 'sync', false],
    ['pmssEnsureDelugeServicePassword', 'template-token', 'sync', false],
    ['pmssEnsureDelugeServicePassword', 'retired', 'sync', false],
    ['pmssEnsureDelugeServicePassword', 'existing-service', 'Web UI password hash sync', true],
    ['pmssEnsureDelugeServicePassword', '0', 'Web UI password hash sync', true],
    ['pmssDelugeServicePasswordRotate', 'existing-service', 'rotation', false],
] as [$function, $current, $diagnostic, $kept]) {
    foreach ([false, true] as $success) foreach ([false, true] as $logging) foreach ([false, true] as $available) {
        $GLOBALS['current'] = $current; $GLOBALS['success'] = $success;
        $GLOBALS['loggerAvailable'] = $available; $GLOBALS['events'] = [];
        $expected = $kept ? $current : ($success ? 'generated-service' : ($function === 'pmssEnsureDelugeServicePassword' ? $current : ''));
        $events = $kept ? [['web', '/fixture/web.conf', $current, 'fixtur01']]
            : [['generate'], ['apply', 'fixtur01', 'generated-service']];
        if (!$success && $logging && $available) $events[] = ['log', 'WARN', $kept
            ? 'Deluge Web UI password hash sync failed' : 'Deluge service credential '.$diagnostic.' failed', 1];
        $call = __NAMESPACE__.'\\'.$function;
        if ([$call('fixtur01', $logging), $GLOBALS['events']] !== [$expected, $events]) $rows[] = [$function, $current, $success, $logging, $available];
    }
}
PHP);
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    public function testApplyThrowablesPropagateWithoutFallbackOrLogging(): void
    {
        $script = $this->fixtureScript().FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$GLOBALS['current'] = ''; $GLOBALS['loggerAvailable'] = true;
foreach (['pmssEnsureDelugeServicePassword', 'pmssDelugeServicePasswordRotate'] as $function) {
    foreach ([new \RuntimeException('fixture failure'), new \Error('fixture failure')] as $fault) {
        $GLOBALS['events'] = []; $GLOBALS['fault'] = $fault; $caught = null;
        $call = __NAMESPACE__.'\\'.$function;
        try { $call('fixtur01'); } catch (\Throwable $error) { $caught = $error; }
        if ($caught !== $fault || $GLOBALS['events'] !== [['generate'], ['apply', 'fixtur01', 'generated-service']]) $rows[] = $function;
    }
}
PHP);
        $this->assertSame([], $this->pmssRunInlinePhpJson($script));
    }

    public function testStartGateEnsuresThenRotatesOnceAndLogsOnlyFinalRefusal(): void
    {
        $script = 'namespace DelugeStartFixture;'.<<<'PHP'
function pmssEnsureDelugeServicePassword($user, $logging) { $GLOBALS['events'][] = ['ensure', $user, $logging]; }
function pmssDelugeServicePasswordRotate($user, $logging) { $GLOBALS['events'][] = ['rotate', $user, $logging]; }
function pmssDelugeLegacyCredentialPresent($user) { $GLOBALS['events'][] = ['legacy', $user]; return array_shift($GLOBALS['legacy']); }
function pmssLogStatus($level, $message, $code) { $GLOBALS['events'][] = ['log', $level, $message, $code]; }
function pmssLogJson($record) { $GLOBALS['events'][] = ['json', $record]; }
PHP;
        $script .= \pmssTestingFunctionExport('pmssDelugeCredentialReadyForStart', 'DelugeStartFixture', [
            "'pmssEnsureDelugeServicePassword'" => var_export('DelugeStartFixture\\pmssEnsureDelugeServicePassword', true),
            "'pmssDelugeServicePasswordRotate'" => var_export('DelugeStartFixture\\pmssDelugeServicePasswordRotate', true),
        ]).FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
foreach ([[false], [true, false], [true, true]] as $legacy) {
    $GLOBALS['legacy'] = $legacy; $GLOBALS['events'] = [];
    $rows[] = [pmssDelugeCredentialReadyForStart('fixtur01'), $GLOBALS['events']];
}
PHP);
        $first = [['ensure', 'fixtur01', false], ['legacy', 'fixtur01']];
        $both = array_merge($first, [['rotate', 'fixtur01', false], ['legacy', 'fixtur01']]);
        $this->assertSame([[true, $first], [true, $both], [false, array_merge($both, [
            ['log', 'WARN', 'Deluge start refused: account credential is unavailable or shared', 1],
            ['json', ['event' => 'deluge_template_credential_refused', 'level' => 'WARN']],
        ])]], $this->pmssRunInlinePhpJson($script));
    }
}
