<?php
/** Lock audit bytes, callback order and process-group signaling in scripts/lib/arrRootGuard.php. */
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/arrRootGuard.php';

final class RootGuardAuditCharacterizationTest extends TestCase
{
    private function fixtureScript(): string
    {
        $script = 'namespace RootGuardAuditFixture;'.<<<'PHP'
function pmssRootGuardScan(...$args) { $GLOBALS['events'][] = ['scan', $args]; return $GLOBALS['processes']; }
function function_exists($name) { return $GLOBALS['hasPgid']; }
function posix_getpgid($pid) { $GLOBALS['events'][] = ['pgid', $pid]; return $GLOBALS['pgid']; }
function posix_kill($pid, $signal) { $GLOBALS['events'][] = ['kill', $pid, $signal]; return $GLOBALS['result']; }
$events = [];
PHP;
        // Rebind the global callback literal to the exported helper beside the signal shims.
        return $script.\pmssTestingFunctionExports(['pmssRootGuardAuditAndKill', 'pmssRootGuardSignal'],
            'RootGuardAuditFixture', ["'pmssRootGuardSignal'" => "__NAMESPACE__.'\\\\pmssRootGuardSignal'"]);
    }

    public function testAuditBytesCountsAndInjectedSignalOrder(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$processes = [
    201 => ['app' => 'Radarr', 'uid' => 0, 'exe' => '/opt/Radarr/app', 'action' => 'kill', 'predicate' => 'uid0,default_port'],
    202 => ['app' => null, 'uid' => 0, 'exe' => '/fixture/unknown', 'action' => 'alert', 'predicate' => 'uid0'],
    203 => ['app' => 'Sonarr', 'uid' => 1046, 'exe' => '/opt/Sonarr/app', 'action' => 'kill', 'predicate' => 'default_port'],
];
$count = pmssRootGuardAuditAndKill(static function ($message) { $GLOBALS['events'][] = ['log', $message]; },
    '/fixture/proc', '/fixture/install', static function ($pid, $signal) {
        $GLOBALS['events'][] = ['signal', $pid, $signal]; return $pid === 201 ? 1 : 0;
    }, '/fixture/net');
echo json_encode([$count, $events]);
PHP;
        $this->assertSame([3, [
            ['scan', ['/fixture/proc', '/fixture/install', '/fixture/net']], ['signal', 201, 9],
            ['log', '###PMSS_ROOT_GUARD_ALERT action=killed pid=201 uid=0 app=Radarr exe=/opt/Radarr/app predicate=uid0,default_port'],
            ['log', '###PMSS_ROOT_GUARD_ALERT action=observed_unknown_root_process pid=202 uid=0 exe=/fixture/unknown predicate=uid0'],
            ['signal', 203, 9],
            ['log', '###PMSS_ROOT_GUARD_ALERT action=kill_failed pid=203 uid=1046 app=Sonarr exe=/opt/Sonarr/app predicate=default_port'],
        ]], $this->pmssRunInlinePhpJson($script));
    }

    public function testEmptyAuditIsSilentAndDefaultSignalRemainsGroupAware(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$processes = [];
$log = static function ($message) { $GLOBALS['events'][] = ['log', $message]; };
$empty = pmssRootGuardAuditAndKill($log);
$emptyEvents = $events;
$events = [];
$processes = [201 => ['app' => 'Radarr', 'uid' => 0, 'exe' => '/opt/Radarr/app', 'action' => 'kill', 'predicate' => 'uid0']];
$hasPgid = true; $pgid = 201; $result = true;
$count = pmssRootGuardAuditAndKill($log);
echo json_encode([$empty, $emptyEvents, $count, $events]);
PHP;
        $this->assertSame([0, [['scan', ['/proc', '/opt', '/proc/net']]], 1, [
            ['scan', ['/proc', '/opt', '/proc/net']], ['pgid', 201], ['kill', -201, 9],
            ['log', '###PMSS_ROOT_GUARD_ALERT action=killed pid=201 uid=0 app=Radarr exe=/opt/Radarr/app predicate=uid0'],
        ]], $this->pmssRunInlinePhpJson($script));
    }

    /** Strict identity authorizes the negative PID; all other observations retain direct-PID signaling. */
    public function testSignalLeadershipGateAndBooleanResult(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$rows = [];
foreach ([true, false] as $hasPgid) {
    foreach ([201, 202, '201', 201.0, false, null] as $pgid) {
        foreach ([true, false, 1, 0] as $result) {
            $events = [];
            $rows[] = [pmssRootGuardSignal(201, 9), $events];
        }
    }
}
echo json_encode($rows);
PHP;
        $expected = [];
        foreach ([true, false] as $hasPgid) {
            foreach ([201, 202, '201', 201.0, false, null] as $pgid) {
                foreach ([true, false, 1, 0] as $result) {
                    $events = $hasPgid ? [['pgid', 201]] : [];
                    $events[] = ['kill', $hasPgid && $pgid === 201 ? -201 : 201, 9];
                    $expected[] = [(bool) $result, $events];
                }
            }
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($script));
    }

    public function testSignalAndLoggerFaultsStopTheAuditAtTheOriginalBoundary(): void
    {
        $script = $this->fixtureScript().<<<'PHP'
$processes = [201 => ['app' => 'Radarr', 'uid' => 0, 'exe' => '/opt/Radarr/app', 'action' => 'kill', 'predicate' => 'uid0'],
    202 => ['app' => null, 'uid' => 0, 'exe' => '/fixture/unknown', 'action' => 'alert', 'predicate' => 'uid0']];
$rows = [];
foreach (['signal', 'log'] as $fault) {
    $events = [];
    $error = new \RuntimeException($fault);
    try {
        pmssRootGuardAuditAndKill(static function ($message) use ($error) { throw $error; },
            '/fixture/proc', '/opt', static function ($pid, $signal) use ($fault, $error) {
                $GLOBALS['events'][] = ['signal', $pid, $signal];
                if ($fault === 'signal') throw $error;
                return true;
            }, '/fixture/net');
    } catch (\Throwable $caught) { $rows[] = [$caught === $error, $events]; }
}
echo json_encode($rows);
PHP;
        $row = [true, [['scan', ['/fixture/proc', '/opt', '/fixture/net']], ['signal', 201, 9]]];
        $this->assertSame([$row, $row], $this->pmssRunInlinePhpJson($script));
    }
}
