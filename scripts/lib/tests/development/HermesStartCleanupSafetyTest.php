<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/outputFixture.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssHermesRuntime.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/pmssHermesInstall.php';

/** Lifecycle and PID capture in etc/skel/bin/pmssHermesRuntime.php use fake process operations. */
class HermesStartCleanupSafetyTest extends FunctionObservationTestCase
{
    public function testGatewayPidRequiresJsonPositivePidAndThisUidGatewayCommand(): void
    {
        foreach (array('healthy' => 42001, 'stale' => null, 'foreign-command' => null, 'other-gateway' => null, 'foreign-uid' => null,
            'broken-json' => null, 'string-pid' => null, 'zero' => null, 'linked' => null, 'missing' => null) as $case => $expected) {
            $this->assertSame(array($expected), $this->gatewayFixture($case, 'echo json_encode([pmssHermesGatewayPid($paths)]);'));
        }
    }

    public function testStopSignalsOnlyTheMarkedAccountsOwnGatewayAndRechecksIdentity(): void
    {
        foreach (array('healthy', 'ignore-term', 'identity-change', 'uid-change', 'foreign-command', 'foreign-uid',
            'stale', 'unmarked') as $case) {
            $row = $this->gatewayFixture($case, 'pmssHermesStop($paths); echo json_encode($GLOBALS["signals"]);');
            $expected = in_array($case, array('healthy', 'ignore-term', 'identity-change', 'uid-change'), true)
                ? array(array(42001, SIGTERM)) : array();
            if ($case === 'ignore-term') $expected[] = array(42001, SIGKILL);
            $this->assertSame($expected, $row);
        }
        // A dashboard restart leaves the gateway and its scheduled jobs running.
        $this->assertSame(array(), $this->gatewayFixture('healthy', 'pmssHermesStop($paths, false); echo json_encode($GLOBALS["signals"]);'));
    }

    /** The gateway refuses to run without the sign-in that config.yaml names (seen live on v0.22.7: it stopped after 2 s). */
    public function testGatewayEnsureSkipsLivePidAndUsesDetachedCleanEnvironment(): void
    {
        $this->assertSame(array(), $this->gatewayFixture('healthy',
            'pmssHermesGatewayEnsure($paths); echo json_encode($GLOBALS["runs"]);'));
        $paths = \pmssHermesPaths($this->pmssMakeTempDir('hermes-gateway-'));
        foreach (array($paths['base'], dirname($paths['exe'])) as $dir) $this->pmssEnsureDir($dir);
        file_put_contents($paths['exe'], "#!/bin/sh\n[ -n \"\$HERMES_DASHBOARD_BASIC_AUTH_PASSWORD\" ] && [ -n \"\$HERMES_DASHBOARD_BASIC_AUTH_SECRET\" ] || exit 1\n"
            ."env > \"\$HERMES_HOME/seen.env\"; tr '\\0' ' ' < /proc/\$\$/cmdline > \"\$HERMES_HOME/seen.cmd\"; cut -d' ' -f6 /proc/\$\$/stat > \"\$HERMES_HOME/seen.sid\"\n");
        chmod($paths['exe'], 0700);
        file_put_contents($paths['env'], 'HERMES_DASHBOARD_BASIC_AUTH_PASSWORD='.str_repeat('a', 64)."\n"
            .'HERMES_DASHBOARD_BASIC_AUTH_SECRET='.str_repeat('b', 64)."\n");
        chmod($paths['env'], 0600);
        putenv('FIXTURE_CALLER_VALUE=leaks');
        try { \pmssHermesGatewayEnsure($paths); } finally { putenv('FIXTURE_CALLER_VALUE'); }
        $env = (string) file_get_contents($paths['base'].'/seen.env');
        $this->assertTrue(strpos($env, 'PASSWORD='.str_repeat('a', 64)) !== false && strpos($env, 'SECRET='.str_repeat('b', 64)) !== false);
        $this->assertTrue(strpos($env, 'FIXTURE_CALLER_VALUE') === false);
        $this->assertTrue((int) file_get_contents($paths['base'].'/seen.sid') !== posix_getsid(0));
        $command = (string) file_get_contents($paths['base'].'/seen.cmd');
        $this->assertTrue(strpos($command, 'gateway ensure') !== false && strpos($command, 'aaaa') === false && strpos($command, 'bbbb') === false);
        chmod($paths['env'], 0644);
        try { \pmssHermesGatewayEnsure($paths); $this->assertTrue(false, 'a credential file others can read was accepted'); }
        catch (\RuntimeException $error) { $this->assertTrue(strpos($error->getMessage(), 'credential') !== false); }
    }

    /** Observe JSON, /proc ownership and signals without starting or killing a process. */
    private function gatewayFixture(string $case, string $actions): array
    {
        $script = $this->pmssObservationFunctionsFixture('HermesGatewayFixture', array('pmssHermesPaths',
            'pmssHermesGatewayPid', 'pmssAgentProcessCommandRead', 'pmssHermesStop', 'pmssHermesGatewayEnsure'), <<<'PHP'
class RuntimeException extends \RuntimeException {}
function clearstatcache(...$args) {}
function is_file($path) {
    return basename($path) === 'pmss-keep-running' ? $GLOBALS['case'] !== 'unmarked' : $GLOBALS['case'] !== 'missing';
}
function is_link($path) { return $GLOBALS['case'] === 'linked'; }
function file_get_contents($path) {
    if (basename($path) === 'gateway.pid') {
        if ($GLOBALS['case'] === 'broken-json') return '{';
        return json_encode(array('pid' => $GLOBALS['case'] === 'string-pid' ? '42001' : ($GLOBALS['case'] === 'zero' ? 0 : 42001)));
    }
    return $GLOBALS['command'];
}
function fileowner($path) { return $GLOBALS['uid']; }
function posix_geteuid() { return 1001; }
function pmssHermesRunningPid($paths) { return null; }
function pmssHermesRelayStop(...$args) {}
function pmssAgentReservedPort($path) { return null; }
function posix_kill($pid, $signal) {
    $GLOBALS['signals'][] = array($pid, $signal);
    if ($GLOBALS['case'] === 'healthy' || $signal === SIGKILL) $GLOBALS['command'] = false;
    return true;
}
function usleep($duration) {
    if ($GLOBALS['case'] === 'identity-change') $GLOBALS['command'] = 'another-service';
    if ($GLOBALS['case'] === 'uid-change') $GLOBALS['uid'] = 1002;
}
function pmssAgentRun($args) { $GLOBALS['runs'][] = $args; return array(0, '{"ready":true}'); }
PHP
            , array());
        $script .= 'require_once '.var_export($this->pmssRepoPath('etc/skel/bin/pmssAccountAgent.php'), true).';';
        $script .= '$GLOBALS["case"] = '.var_export($case, true).'; $paths = pmssHermesPaths("/fixture/alice");'
            .'$GLOBALS["command"] = $GLOBALS["case"] === "stale" ? false : ($GLOBALS["case"] === "foreign-command" ? "other-service"'
            .' : ($GLOBALS["case"] === "other-gateway" ? "openclaw gateway run" : "hermes gateway run"));'
            .'$GLOBALS["uid"] = $GLOBALS["case"] === "foreign-uid" ? 1002 : 1001; $GLOBALS["signals"] = $GLOBALS["runs"] = [];';
        return $this->pmssRunInlinePhpJson($script.$actions);
    }

    public function testLaunchFaultsAttemptAllPipeClosesAndReaping(): void
    {
        $paths = \pmssHermesPaths('/fixture/fixtur01');
        $capture = ['open', 'close-0', 'read', 'close-1', 'close-2', 'reap'];
        $success = array_merge($capture, ['write-pid', 'write-port', 'ready', 'relay']);
        $cases = [
            ['success', [], $success, null],
            ['launch-failed', [], ['open'], 'Dashboard could not launch'],
            ['read-failed', [], $capture, 'Dashboard did not return a PID'],
            ['invalid-pid', [], $capture, 'Dashboard did not return a PID'],
        ];
        // Single faults preserve identity; combined faults retain normal finally precedence.
        foreach ([
            [['open'], ['open']],
            [['close-0-1-before'], ['open', 'close-0', 'close-0', 'close-1', 'close-2', 'reap']],
            [['close-0-1-after'], ['open', 'close-0', 'close-1', 'close-2', 'reap']],
            [['read'], $capture],
            [['close-1-1-before'], ['open', 'close-0', 'read', 'close-1', 'close-1', 'close-2', 'reap']],
            [['close-1-1-after'], $capture],
            [['close-2-1-before'], ['open', 'close-0', 'read', 'close-1', 'close-2', 'close-2', 'reap']],
            [['close-2-1-after'], $capture],
            [['reap-1-before'], array_merge($capture, ['reap'])],
            [['reap-1-after'], $capture],
            [['read', 'close-1-1-after'], $capture],
            [['read', 'close-1-1-after', 'close-2-1-after', 'reap-1-after'], $capture],
            [['close-0-1-before', 'close-0-2-after'], ['open', 'close-0', 'close-0', 'close-1', 'close-2', 'reap']],
            [['ready'], array_merge($capture, ['write-pid', 'write-port', 'ready'])],
        ] as [$keys, $events]) $cases[] = ['fault', $keys, $events, end($keys)];
        $command = \pmssHermesStartCommand($paths, 'https://panel.example.test/user-fixtur01/hermes/',
            24000, $paths['base'].'/logs/pmss-dashboard.log');
        $launch = [$command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], null, []];
        $expected = [];
        foreach ($cases as [, $keys, $events, $message]) {
            $writes = in_array('write-pid', $events, true)
                ? [[$paths['pid'], "12345\n"], [$paths['port'], "24000\n"]] : [];
            array_push($expected, ...array_fill(0, $keys === [] ? 1 : 2, [$message, true, false, $events, $writes, $launch]));
        }
        $this->assertSame($expected, $this->pmssRunInlinePhpJson($this->pmssObservationFunctionsFixture('HermesStartCleanupFixture',
            ['pmssHermesStartCommand', 'pmssHermesStart'], <<<'PHP'
class RuntimeException extends \RuntimeException {}
function is_file($path) { return true; }
function is_link($path) { return false; }
function is_dir($path) { return true; }
function pmssAgentReservedPort($path) { return 24000; }
function pmssHermesPublicUrl($home) { return 'https://panel.example.test/user-fixtur01/hermes/'; }
function pmssHermesRunningPid($paths) { return null; }
function pmssHermesStop($paths) {}
function pmssAgentTcpListenerRows($port) { return []; }
function pmssHermesEnv($paths, $url) { return []; }
function proc_open($command, $descriptor, &$pipes, $cwd, $env) {
    launchRecord([$command, $descriptor, $cwd, $env]);
    if ($GLOBALS['case'] === 'launch-failed') return false;
    return processOpen($pipes, ['close-0', 'close-1', 'close-2']);
}
function fclose($handle) { return release($GLOBALS['names'][(int) $handle], $handle, true); }
function stream_get_contents($handle) {
    return observe('read', $GLOBALS['case'] === 'read-failed' ? false
        : ($GLOBALS['case'] === 'invalid-pid' ? "0\n" : " 12345\n"));
}
function proc_close($process) {
    return release('reap', $process, 7); // Launcher status remains ignored, as before.
}
function file_put_contents($path, $payload) {
    $GLOBALS['writes'][] = [$path, $payload];
    $GLOBALS['events'][] = count($GLOBALS['writes']) === 1 ? 'write-pid' : 'write-port';
    return strlen($payload);
}
function pmssHermesBackendReady($paths, $port) { return observe('ready', true); }
function pmssHermesRelayStart(...$args) { $GLOBALS['events'][] = 'relay'; return true; }
PHP
            , ['caseKinds', 'launchRecord', 'observe', 'operationMessageTrace', 'processOpen', 'release'])
            .'$paths = '.var_export($paths, true).';'.\pmssTestingProcessKeyedRowsSource($cases, <<<'PHP'
    $GLOBALS['case'] = $case;
    $GLOBALS['writes'] = [];
    $trace = operationMessageTrace(__NAMESPACE__.'\\pmssHermesStart', [$paths],
        $keys === [] ? null : $GLOBALS['faults'][end($keys)]);
    $rows[] = array_merge(array_slice($trace, 1), [$GLOBALS['writes'], $GLOBALS['launch']]);
PHP)));
    }

    public function testUntrackedDashboardIsReplacedOnceAndTheSecondStartReusesIt(): void
    {
        foreach (['stale-pid', 'no-pid', 'invalid-pid', 'ignore-term'] as $case) {
            $result = $this->dashboardFixture($case, <<<'PHP'
pmssHermesStart($paths);
$first = $GLOBALS['record'];
pmssHermesStart($paths);
echo json_encode([$first, $GLOBALS['record'], $GLOBALS['listener'], $GLOBALS['signals'],
    $GLOBALS['spawns'], isset($GLOBALS['commands'][42001]), $GLOBALS['gates'], $GLOBALS['relays']]);
PHP
            );
            $signals = [[42001, SIGTERM]];
            if ($case === 'ignore-term') $signals[] = [42001, SIGKILL];
            $this->assertSame(['42003', '42003', 42003, $signals, 1, false, 2, 1], $result);
        }
    }

    public function testStopAndSessionRotationRemoveAnUntrackedDashboard(): void
    {
        foreach (['pmssHermesStop', 'pmssHermesSessionRotate'] as $operation) {
            foreach (['stale-pid', 'no-pid', 'ignore-term'] as $case) {
                $result = $this->dashboardFixture($case, $operation.'($paths);'.<<<'PHP'
echo json_encode([$GLOBALS['listener'], $GLOBALS['signals'], $GLOBALS['spawns'],
    $GLOBALS['sleep'], $GLOBALS['writes'], $GLOBALS['relayStops']]);
PHP
                );
                $signals = [[42001, SIGTERM]];
                if ($case === 'ignore-term') $signals[] = [42001, SIGKILL];
                $this->assertSame([null, $signals, 0, $case === 'ignore-term' ? 1000000 : 0,
                    $operation === 'pmssHermesSessionRotate' ? ['/fixture/session'] : [], 1], $result);
            }
        }
    }

    public function testOccupiedPortsBlockStartWithoutAnotherSpawn(): void
    {
        foreach (['wrong-tree', 'not-dashboard', 'foreign-visible', 'foreign-hidden', 'unkillable'] as $case) {
            $result = $this->dashboardFixture($case, <<<'PHP'
try { pmssHermesStart($paths); $message = null; } catch (\RuntimeException $error) { $message = $error->getMessage(); }
echo json_encode([$message, $GLOBALS['signals'], $GLOBALS['spawns'], $GLOBALS['sleep']]);
PHP
            );
            $this->assertSame(['Reserved port 24000 is held by another process', $case === 'unkillable'
                ? [[42001, SIGTERM], [42001, SIGKILL]] : [], 0, $case === 'unkillable' ? 2000000 : 0], $result);
        }
    }

    public function testEscalationRechecksListenerAndDashboardIdentity(): void
    {
        foreach (['identity-change', 'uid-change', 'listener-change'] as $case) {
            $result = $this->dashboardFixture($case, <<<'PHP'
try { pmssHermesStart($paths); } catch (\RuntimeException $error) { $message = $error->getMessage(); }
echo json_encode([$message, $GLOBALS['signals'], $GLOBALS['spawns'], $GLOBALS['listener'], $GLOBALS['sleep']]);
PHP
            );
            $this->assertSame(['Reserved port 24000 is held by another process', [[42001, SIGTERM]], 0,
                $case === 'listener-change' ? 42002 : 42001, $case === 'identity-change' ? 1000000 : 100000], $result);
        }
    }

    public function testDashboardIdentityDoesNotBroadenTheRecordedPidContract(): void
    {
        foreach (['stale-pid', 'recorded', 'no-pid', 'invalid-pid', 'linked-pid', 'wrong-tree', 'not-dashboard',
            'foreign-visible', 'missing-process', 'empty-command'] as $case) {
            $this->assertSame([!in_array($case, ['wrong-tree', 'not-dashboard', 'foreign-visible', 'missing-process', 'empty-command'], true),
                $case === 'recorded' ? 42001 : null], $this->dashboardFixture($case,
                'echo json_encode([pmssHermesOwnsDashboard($paths, "42001"), pmssHermesRunningPid($paths)]);'));
        }
        $this->assertSame([null, [[42001, SIGTERM]], 1], $this->dashboardFixture('no-port',
            'pmssHermesStop($paths); echo json_encode([$GLOBALS["listener"], $GLOBALS["signals"], $GLOBALS["relayStops"]]);'));
    }

    /** Export the real lifecycle into memory-only file, listener and signal observations. */
    private function dashboardFixture(string $case, string $actions): array
    {
        $script = $this->pmssObservationFunctionsFixture('HermesDashboardFixture', [
            'pmssHermesOwnsDashboard', 'pmssHermesRunningPid', 'pmssHermesStop', 'pmssHermesStart',
            'pmssHermesStartCommand', 'pmssHermesBackendReady', 'pmssHermesListenerReady', 'pmssHermesSessionRotate',
            'pmssAgentProcessCommandRead', 'pmssAgentTcpListenerPid'], <<<'PHP'
class RuntimeException extends \RuntimeException {}
function clearstatcache(...$args) {}
function is_file($path) {
    if ($path === $GLOBALS['paths']['keepRunning']) return false;
    return $path !== $GLOBALS['paths']['pid'] || $GLOBALS['record'] !== null;
}
function is_link($path) { return $path === $GLOBALS['paths']['pid'] && $GLOBALS['case'] === 'linked-pid'; }
function is_dir($path) { return true; }
function file_get_contents($path) {
    if ($path === $GLOBALS['paths']['pid']) return $GLOBALS['record'];
    if (preg_match('~^/proc/([0-9]+)/cmdline$~D', $path, $match)) return $GLOBALS['commands'][(int) $match[1]] ?? false;
    throw new \RuntimeException('Unexpected fixture read');
}
function fileowner($path) { return $GLOBALS['uids'][(int) basename($path)] ?? false; }
function posix_geteuid() { return 1001; }
function pmssAgentReservedPort($path) {
    if ($path !== $GLOBALS['paths']['home'].'/.media-stack-port-hermes') throw new \RuntimeException('Wrong reservation');
    return $GLOBALS['case'] === 'no-port' ? null : 24000;
}
function pmssAgentTcpListenerRows($port) {
    if ($port !== 24000) throw new \RuntimeException('Wrong port');
    if ($GLOBALS['listener'] === null) return [];
    return [$GLOBALS['case'] === 'foreign-hidden' ? 'LISTEN 0 128 127.0.0.1:24000'
        : 'LISTEN users:(("fixture",pid='.$GLOBALS['listener'].',fd=3))'];
}
function pmssHermesRelayStop(...$args) { ++$GLOBALS['relayStops']; }
function posix_kill($pid, $signal) {
    $GLOBALS['signals'][] = [$pid, $signal];
    if ($GLOBALS['case'] === 'unkillable' || ($signal === SIGTERM && in_array($GLOBALS['case'],
        ['ignore-term', 'identity-change', 'uid-change', 'listener-change'], true))) return true;
    unset($GLOBALS['commands'][$pid]);
    if ($GLOBALS['listener'] === $pid) $GLOBALS['listener'] = null;
    return true;
}
function usleep($duration) {
    $GLOBALS['sleep'] += $duration;
    if ($GLOBALS['case'] === 'identity-change') $GLOBALS['commands'][42001] = '/fixture/other-service';
    if ($GLOBALS['case'] === 'uid-change') $GLOBALS['uids'][42001] = 1002;
    if ($GLOBALS['case'] === 'listener-change') $GLOBALS['listener'] = 42002;
}
function pmssHermesPublicUrl($home) { return 'https://panel.example.test/user-fixtur01/hermes/'; }
function pmssHermesEnv(...$args) { return ['HERMES_DASHBOARD_BASIC_AUTH_PASSWORD' => 'fixture-service-password']; }
function pmssHermesGateProbe($port) { ++$GLOBALS['gates']; return true; }
function pmssHermesRelayReady(...$args) { return true; }
function pmssHermesRelayCurrent(...$args) { return true; }
function pmssHermesRelayStart(...$args) { ++$GLOBALS['relays']; return true; }
function proc_open($command, $descriptor, &$pipes, $cwd, $env) {
    ++$GLOBALS['spawns'];
    $GLOBALS['listener'] = 42003;
    $GLOBALS['commands'][42003] = $GLOBALS['paths']['tree'].' dashboard';
    $GLOBALS['uids'][42003] = 1001;
    $pipes = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
    fwrite($pipes[1], "42003\n"); rewind($pipes[1]);
    return fopen('php://memory', 'w+');
}
function proc_close($process) { fclose($process); return 0; }
function file_put_contents($path, $content) {
    $GLOBALS['writes'][] = $path;
    if ($path === $GLOBALS['paths']['pid']) $GLOBALS['record'] = trim($content);
    if ($path === '/fixture/session' && $GLOBALS['listener'] !== null) throw new \RuntimeException('Rotation preceded stop');
    return strlen($content);
}
function tempnam(...$args) { return '/fixture/session'; }
function chmod(...$args) { return true; }
function rename(...$args) { return true; }
function random_bytes($size) { return str_repeat('s', $size); }
PHP
            , []);
        $script .= '$GLOBALS["case"] = '.var_export($case, true).';$paths = $GLOBALS["paths"] = '
            .var_export(\pmssHermesPaths('/fixture/fixtur01'), true).';';
        $script .= <<<'PHP'
$GLOBALS['record'] = in_array($GLOBALS['case'], ['recorded', 'no-port', 'linked-pid'], true) ? '42001' : '49999';
if ($GLOBALS['case'] === 'no-pid') $GLOBALS['record'] = null;
if ($GLOBALS['case'] === 'invalid-pid') $GLOBALS['record'] = '0';
$GLOBALS['listener'] = 42001;
$GLOBALS['commands'] = [42001 => $paths['tree'].' dashboard', 42002 => '/fixture/other-service'];
$GLOBALS['uids'] = [42001 => $GLOBALS['case'] === 'foreign-visible' ? 1002 : 1001, 42002 => 1001];
if ($GLOBALS['case'] === 'wrong-tree') $GLOBALS['commands'][42001] = '/fixture/pikkumies/hermes-agent dashboard';
if ($GLOBALS['case'] === 'not-dashboard') $GLOBALS['commands'][42001] = $paths['tree'].' gateway';
if ($GLOBALS['case'] === 'missing-process') unset($GLOBALS['commands'][42001]);
if ($GLOBALS['case'] === 'empty-command') $GLOBALS['commands'][42001] = '';
$GLOBALS['signals'] = $GLOBALS['writes'] = [];
$GLOBALS['spawns'] = $GLOBALS['sleep'] = $GLOBALS['gates'] = $GLOBALS['relays'] = $GLOBALS['relayStops'] = 0;
PHP;
        return $this->pmssRunInlinePhpJson($script.$actions);
    }
}
