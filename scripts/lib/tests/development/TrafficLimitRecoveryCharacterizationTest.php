<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/user/trafficLimit.php';

/** Locks trafficLimitThrottle.php and trafficLimitReconcile.php with observations and actions stubbed. */
class TrafficLimitRecoveryCharacterizationTest extends TestCase
{
    public function testCooldownUsesTheSameAgeBoundaryForBothAssertionSources(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('TrafficCooldownFixture', ['observe']).<<<'PHP'
function pmssTrafficLimitMarkerPathIsSafe($path) { return observe('safe', $GLOBALS['safe']); }
function pmssPathExistsOrLink($path) { return observe('exists', $GLOBALS['marker']); }
function pmssTrafficLimitThrottleFilePath($user, $root) { return observe(['path', $user, $root], $GLOBALS['path'], 'path'); }
function pmssRegularFilePathIsReadable($path) { return observe(['readable', $path], $GLOBALS['readable'], 'readable'); }
function filemtime($path) { return observe(['mtime', $path], $GLOBALS['mtime'], 'mtime'); }
function time() { return observe('time', 1000); }
function pmssTrafficLimitLog($user, $message) { observe(['log', $user, $message], null, 'log'); }
function pmssTrafficLimitThrottleOrphanReconcile(...$args) { return observe(['orphan', $args], $GLOBALS['action'], 'orphan'); }
function pmssTrafficLimitThrottleLiftAfterCooldown(...$args) { return observe(['lift', $args], $GLOBALS['action'], 'lift'); }
PHP;
        $script .= \pmssTestingFunctionExport('pmssTrafficLimitThrottleReconcileWithoutUsage', 'TrafficCooldownFixture');
        $base = ['safe' => true, 'marker' => true, 'path' => '/fixture/display', 'readable' => true, 'mtime' => 899, 'action' => true];
        $cases = [array_replace($base, ['safe' => false])];
        $expected = [[false, ['safe', ['log', 'fixtur01', 'traffic throttle marker path unsafe (/fixture/marker)']]]];
        foreach ([true, false] as $marker) {
            foreach ([false, 1001, 1000, 901, 900, 899, 0] as $mtime) {
                foreach ([true, false] as $action) {
                    $cases[] = array_replace($base, compact('marker', 'mtime', 'action'));
                    $path = $marker ? '/fixture/marker' : '/fixture/display';
                    $events = ['safe', 'exists'];
                    if (!$marker) $events = array_merge($events, [['path', 'fixtur01', '/fixture/home'], ['readable', $path]]);
                    $events[] = ['mtime', $path];
                    if ($mtime !== false) $events[] = 'time';
                    $expired = $mtime !== false && $mtime < 900;
                    if ($expired) $events[] = $marker
                        ? ['lift', ['fixtur01', '/fixture/marker', 'traffic throttle removed after cooldown (no usage data)', '/fixture/home']]
                        : ['orphan', ['fixtur01', 0, '/fixture/marker', '/fixture/home']];
                    $expected[] = [$expired ? $action : true, $events];
                }
            }
        }
        foreach ([['path' => null], ['readable' => false]] as $override) {
            $cases[] = array_replace($base, ['marker' => false], $override);
            $events = ['safe', 'exists', ['path', 'fixtur01', '/fixture/home']];
            if (!array_key_exists('path', $override)) $events[] = ['readable', '/fixture/display'];
            $expected[] = [true, $events];
        }
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as $case) {
    foreach ($case as $key => $value) $GLOBALS[$key] = $value;
    $GLOBALS['events'] = [];
    $result = pmssTrafficLimitThrottleReconcileWithoutUsage('fixtur01', '/fixture/marker', 100, '/fixture/home');
    $results[] = [$result, $GLOBALS['events']];
}
echo json_encode($results);
PHP;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testCooldownLiftRetainsTwoAttemptsAndSecondResult(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('TrafficLiftFixture', ['observe']).<<<'PHP'
function pmssTrafficLimitMarkerRemove($user, $path) { return observe(['remove', $user, $path], $GLOBALS['remove'], 'remove'); }
function pmssTrafficLimitLog($user, $message) { observe(['log', $user, $message], null, 'log'); }
function pmssTrafficLimitThrottleApply(...$args) { observe(['apply', $args], null, 'apply'); return array_shift($GLOBALS['attempts']); }
function sleep($seconds) { observe(['sleep', $seconds], null, 'sleep'); }
PHP;
        $script .= \pmssTestingFunctionExport('pmssTrafficLimitThrottleLiftAfterCooldown', 'TrafficLiftFixture');
        $cases = $expected = [];
        foreach ([false, true] as $remove) foreach ([false, true] as $first) foreach ([false, true] as $second) {
            $cases[] = [$remove, $first, $second];
            $events = [['remove', 'fixtur01', '/fixture/marker']];
            if ($remove) $events = array_merge($events, [['log', 'fixtur01', 'fixture reason'],
                ['apply', ['fixtur01', 0, false, '/fixture/home']], ['sleep', 1], ['apply', ['fixtur01', 0, false, '/fixture/home']]]);
            $expected[] = [$remove && $second, $events];
        }
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as [$remove, $first, $second]) {
    $GLOBALS['remove'] = $remove; $GLOBALS['attempts'] = [$first, $second]; $GLOBALS['events'] = [];
    $result = pmssTrafficLimitThrottleLiftAfterCooldown('fixtur01', '/fixture/marker', 'fixture reason', '/fixture/home');
    $results[] = [$result, $GLOBALS['events']];
}
echo json_encode($results);
PHP;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testApplyRetainsActionResultsAndFailureMessages(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('TrafficApplyFixture', ['observe']).<<<'PHP'
function pmssTrafficLimitThrottleFilePath($user, $root) { return observe(['path', $user, $root], $GLOBALS['path'], 'path'); }
function pmssTrafficLimitThrottleFileWrite($path, $cap, &$error) { observe(['write', $path, $cap, $error], null, 'write'); $error = $GLOBALS['error']; return $GLOBALS['ok']; }
function pmssTrafficLimitThrottleFileRemove($path, &$error) { observe(['remove', $path, $error], null, 'remove'); $error = $GLOBALS['error']; return $GLOBALS['ok']; }
function pmssTrafficLimitLog($user, $message) { observe(['log', $user, $message], null, 'log'); }
PHP;
        $script .= \pmssTestingFunctionExport('pmssTrafficLimitThrottleApply', 'TrafficApplyFixture');
        $cases = $expected = [];
        foreach ([null, '/fixture/display'] as $path) foreach ([false, true] as $enable) {
            foreach ([false, true] as $ok) foreach ([null, '', '0', 'fixture error'] as $error) {
                $cases[] = [$path, $enable, $ok, $error];
                $events = [['path', 'fixtur01', '/fixture/home']];
                if ($path !== null) {
                    $events[] = $enable ? ['write', $path, 25, null] : ['remove', $path, null];
                    if (!$ok) $events[] = ['log', 'fixtur01', 'traffic throttle file '.($enable ? 'write' : 'removal').' failed ('.($error ?: $path).')'];
                }
                $expected[] = [$path !== null && $ok, $events];
            }
        }
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as [$path, $enable, $ok, $error]) {
    $GLOBALS['path'] = $path; $GLOBALS['ok'] = $ok; $GLOBALS['error'] = $error; $GLOBALS['events'] = [];
    $result = pmssTrafficLimitThrottleApply('fixtur01', 25, $enable, '/fixture/home');
    $results[] = [$result, $GLOBALS['events']];
}
echo json_encode($results);
PHP;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
