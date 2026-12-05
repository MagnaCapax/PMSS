<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../testing/processFixture.php';
require_once dirname(__DIR__, 2).'/user/trafficLimit.php';

/** Locks trafficLimitMarkers.php and trafficLimitAccount.php without real accounts or writes. */
class TrafficLimitBoundaryCharacterizationTest extends TestCase
{
    public function testMarkerTouchRetainsGuardWriteAndChmodOrdering(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('TrafficMarkerFixture', ['observe', 'operationObserve']).<<<'PHP'
function pmssTrafficLimitMarkerPathIsSafe($path) { return observe('safe', $GLOBALS['safe']); }
function pmssIntegerSettingFileWrite($path, $value) { return observe(['write', $path, $value], $GLOBALS['written'], 'write'); }
function touch($path) { return observe(['touch', $path], $GLOBALS['written'], 'touch'); }
function chmod($path, $mode) { return observe(['chmod', $path, $mode], $GLOBALS['mode'], 'chmod'); }
function pmssTrafficLimitLog($user, $message) { observe(['log', $user, $message], null, 'log'); }
PHP;
        $script .= \pmssTestingFunctionExport('pmssTrafficLimitMarkerTouch', 'TrafficMarkerFixture');
        $cases = $expected = [];
        foreach ([false, true] as $safe) foreach ([false, true] as $written) foreach ([false, true] as $mode) {
            foreach ([null, 0, 25] as $cap) {
                $cases[] = [$safe, $written, $mode, $cap];
                $events = ['safe'];
                if (!$safe) $events[] = ['log', 'fixtur01', 'traffic throttle marker path unsafe (/fixture/marker)'];
                else {
                    $events[] = $cap === null ? ['touch', '/fixture/marker'] : ['write', '/fixture/marker', $cap];
                    if (!$written) $events[] = ['log', 'fixtur01', 'traffic throttle marker touch failed (/fixture/marker)'];
                    else {
                        $events[] = ['chmod', '/fixture/marker', 0600];
                        if (!$mode) $events[] = ['log', 'fixtur01', 'traffic throttle marker chmod failed (/fixture/marker)'];
                    }
                }
                $expected[] = [$safe && $written, $events];
            }
        }
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as [$safe, $written, $mode, $cap]) {
    $GLOBALS['safe'] = $safe; $GLOBALS['written'] = $written; $GLOBALS['mode'] = $mode;
    $results[] = operationObserve(__NAMESPACE__.'\\pmssTrafficLimitMarkerTouch', ['fixtur01', '/fixture/marker', $cap]);
}
echo json_encode($results);
PHP;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testAccountRefusalsAndHomeFallbackRetainMessagesAndExitCodes(): void
    {
        $script = \PMSS\Testing\ProcessFixture\source('TrafficAccountFixture', ['observe', 'operationObserve']).<<<'PHP'
function function_exists($name) { return in_array($name, ['pmssNormalizeUsername', 'posix_geteuid'], true); }
function pmssNormalizeUsername($raw) { return strtolower(trim($raw)); }
function pmssTrafficLimitCliUsernameNormalize($raw) { $raw = pmssNormalizeUsername($raw); return preg_match('/^[a-z][a-z0-9]{0,7}$/D', $raw) ? $raw : null; }
function posix_geteuid() { return observe('euid', $GLOBALS['uid']); }
function pmssTrafficLimitCliUserAccountLookup($user) { return observe(['lookup', $user], $GLOBALS['account'], 'lookup'); }
function is_dir($path) { return observe(['dir', $path], $GLOBALS['dir'], 'dir'); }
function is_link($path) { return observe(['link', $path], $GLOBALS['link'], 'link'); }
function fwrite($stream, $text) { return observe(['stderr', $text], strlen($text), 'stderr'); }
PHP;
        $script .= \pmssTestingFunctionExport('pmssTrafficLimitResolveCliUserHome', 'TrafficAccountFixture');
        $account = ['dir' => '/fixture/home'];
        $cases = [
            ['  ', 0, $account, true, false], ['BAD-NAME', 0, $account, true, false],
            ['fixtur01', 1001, $account, true, false], ['fixtur01', 0, $account, false, false],
            ['fixtur01', 0, $account, true, true], [' FIXTUR01 ', 0, $account, true, false],
            ['fixtur01', 0, null, true, false], ['fixtur01', 0, ['uid' => 1001], true, false],
        ];
        $expected = [
            [null, 2, [['stderr', "Error: missing username.\nfixture usage\n"]]],
            [null, 2, [['stderr', "Error: invalid username: bad-name\n"]]],
            [null, 1, ['euid', ['stderr', "Error: must run as root.\n"]]],
            [null, 3, ['euid', ['lookup', 'fixtur01'], ['dir', '/fixture/home'], ['stderr', "Error: no such user: fixtur01\n"]]],
            [null, 3, ['euid', ['lookup', 'fixtur01'], ['dir', '/fixture/home'], ['link', '/fixture/home'], ['stderr', "Error: no such user: fixtur01\n"]]],
        ];
        foreach (['/fixture/home', '/home/fixtur01', '/home/fixtur01'] as $home) {
            $expected[] = [['user' => 'fixtur01', 'home' => $home], null,
                ['euid', ['lookup', 'fixtur01'], ['dir', $home], ['link', $home]]];
        }
        $script .= '$cases = '.var_export($cases, true).';'.<<<'PHP'
$results = [];
foreach ($cases as [$raw, $uid, $account, $dir, $link]) {
    $GLOBALS['uid'] = $uid; $GLOBALS['account'] = $account; $GLOBALS['dir'] = $dir; $GLOBALS['link'] = $link;
    $exit = 99;
    [$result, $events] = operationObserve(__NAMESPACE__.'\\pmssTrafficLimitResolveCliUserHome', [$raw, 'fixture usage', &$exit]);
    $results[] = [$result, $exit, $events];
}
echo json_encode($results);
PHP;
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }
}
