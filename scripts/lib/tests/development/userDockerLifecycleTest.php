<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/FunctionObservationTestCase.php';
require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';

/** Characterize the deployed CLI's output, exits, shell commands, signals and decision ordering. */
class UserDockerLifecycleTest extends LibraryFixtureTestCase
{
    public function testFailedContainerRuntimeBindDiagnostics(): void
    {
        // Execute only the container handler with account commands and both log sinks intercepted.
        $script = $this->pmssLibraryFixture('DockerMountFixture', 'scripts/lib/user/docker/containers.php',
            'require_once '.var_export($this->pmssRepoPath('scripts/lib/testing/outputFixture.php'), true).';'.<<<'PHP'
class UserConfigStore {}
function pmssUserDockerEnabled($user, $store) { return true; }
function pmssUserLog($user, $message) { $GLOBALS['logs'][] = $message; }
function fwrite($stream, $message) { $GLOBALS['errors'][] = $message; return strlen($message); }
function userDockerRunAs($user, $command, $timeout, &$rc = null) {
    $GLOBALS['commands'][] = [$user, $command, $timeout];
    $rc = 0;
    if (strpos($command, ' docker start ') !== false) { $rc = $GLOBALS['startRc']; return 'started'; }
    if (strpos($command, ' docker inspect ') !== false) { $rc = 1; return $GLOBALS['mounts']; }
    return '';
}
PHP);
        $script .= FunctionObservationTestCase::pmssObservationRowsSource(<<<'PHP'
$bind = static function ($source, $type = 'bind') { return ['Type' => $type, 'Source' => $source]; };
$foreign = $bind('/run/user/2002/docker.sock');
$cases = [
    'foreign' => [[$foreign]],
    'own' => [[$bind('/run/user/1001/docker.sock')]],
    'volume' => [[$bind('/run/user/2002/docker.sock', 'volume')]],
    'prefix' => [[$bind('/run/user/1001-extra/docker.sock')]],
    'ordinary' => [[$bind('/srv/data')]],
    'twice' => [[$foreign, $foreign]],
    'two-containers' => [[$foreign], [$foreign]],
    'runtime-root' => [[$bind('/run/user/2002')]],
    'malformed' => [[null, ['Type' => 'bind', 'Source' => []], $bind('/run/user/no-uid/docker.sock')]],
    'invalid-json' => [],
    'partial-inspect' => [[$foreign]],
    'success' => [[$foreign]],
];
foreach ($cases as $name => $mounts) {
    $GLOBALS['mounts'] = $name === 'invalid-json' ? "not json\nnull\n42" : implode("\n", array_map('json_encode', $mounts));
    $GLOBALS['commands'] = $GLOBALS['logs'] = $GLOBALS['errors'] = [];
    $GLOBALS['startRc'] = $name === 'success' ? 0 : 1;
    $rows[$name] = array_merge(\pmssTestingStdoutCapture(__NAMESPACE__.'\\userDockerStartContainers',
        ['fixtur01', '/run/user/1001', '/run/user/1001/docker.sock', [str_repeat('a', 64), str_repeat('b', 64)]]), [$GLOBALS['commands'], $GLOBALS['logs'], $GLOBALS['errors']]);
}
PHP);
        $results = $this->pmssRunInlinePhpJson($script);
        $this->assertSame(12, count($results));
        foreach ($results as $name => [$rc, $stdout, $commands, $logs, $errors]) {
            $success = $name === 'success';
            $count = in_array($name, ['foreign', 'twice', 'runtime-root', 'partial-inspect'], true) ? 1 : ($name === 'two-containers' ? 2 : 0);
            $this->assertSame($success ? 0 : 1, $rc, $name);
            $this->assertSame("Started 1 of 2 container(s) for fixtur01\n", $stdout, $name);
            $this->assertSame($success ? 3 : 4, count($commands), $name);
            if (!$success) {
                $this->assertSame('fixtur01', $commands[2][0], $name);
                $this->assertSame(30, $commands[2][2], $name);
                $this->assertTrue(strpos($commands[2][1], "inspect --type container --format '{{json .Mounts}}'") !== false, $name);
                $this->assertTrue(strpos($commands[2][1], '2>/dev/null | head -c 1048576') !== false, $name);
            }
            $warning = sprintf("[WARN] %d of 2 container(s) bind a path under another account's runtime directory; this account's runtime directory is /run/user/1001", $count);
            $this->assertSame($count > 0 ? [$warning."\n"] : [], $errors, $name);
            $this->assertSame($count > 0 ? [$warning, 'userDocker: containers by state: '] : ['userDocker: containers by state: '], $logs, $name);
        }
    }

    /**
     * What the deployed CLI must do per case: exit code, text it shows, the signals it sends ("pid:signal") and the
     * commands it runs, each as the fragments that must appear in it. Nothing is issued for a refused request.
     */
    private function lifecycleExpectations(): array
    {
        $none = [];
        $account = static function (string $timeout, string $needle): array { return ["'".$timeout."'", 'account-shell fixtur01', $needle]; };
        $inspect = ["'30s'", 'account-shell fixtur01'];
        return [
            'usage' => [[1, null, 'Usage:', $none, $none], ['argv' => ['userDocker.php']]],
            'invalid-action' => [[1, null, 'Invalid action: bad', $none, $none], ['argv' => ['userDocker.php', 'fixtur01', 'bad']]],
            'invalid-user' => [[1, null, 'Invalid user', $none, $none], ['argv' => ['userDocker.php', '../fixtur01', 'start']]],
            'unknown-user' => [[1, null, 'Unknown user: fixtur01', $none, $none], ['unknown' => true]],
            'root-account' => [[1, null, 'Unsafe user UID', $none, $none], ['uid' => 0]],
            'status-stopped' => [[0, 'docker process: not running', null, $none, $none], ['action' => 'status']],
            'status-running-debug' => [[0, 'docker process: running (pid(s): 39, 41)', null, $none, $none],
                ['action' => 'status', 'running' => true, 'socket' => true, 'unit' => true, 'debug' => true]],
            'status-unknown' => [[0, 'docker process: unknown (process check failed)', null, $none, $none],
                ['action' => 'status', 'pgrep_missing' => true, 'ps_failure' => true]],
            'status-ps-fallback' => [[0, 'docker process: running (pid(s): 39)', null, $none, $none],
                ['action' => 'status', 'pgrep_missing' => true, 'ps_running' => true, 'debug' => true]],
            'start-disabled' => [[0, 'Docker start blocked for fixtur01', null, $none, $none], ['disabled' => true]],
            'start-running' => [[0, 'already running for fixtur01 (pid(s): 39, 41); skipping start', null, $none, $none], ['running' => true, 'debug' => true]],
            'start-socket-unknown' => [[0, 'process check failed; skipping start', null, $none, $none], ['socket' => true, 'pgrep_missing' => true, 'ps_failure' => true]],
            'start-fresh' => [[0, 'Docker start requested for fixtur01', null, $none, [["'300s'", 'slice-shell fixtur01', 'nohup dockerd-rootless.sh']]], []],
            'start-same-uid' => [[0, 'Docker start requested for fixtur01', null, $none, [["'300s'", '/bin/bash -lc', 'nohup dockerd-rootless.sh']]], ['euid' => 1001]],
            'start-linger' => [[0, 'Docker start requested for fixtur01', null, $none, [['enable-linger'], ['start-user-manager'], ["'300s'", 'nohup dockerd-rootless.sh']]],
                ['runtime_missing' => true]],
            'stop-normal' => [[0, 'Docker stop requested for fixtur01', null, ['39:15'], $none], ['action' => 'stop']],
            'stop-unit-fails' => [[0, 'Docker stop requested for fixtur01', null, ['39:15'], [$account('5s', 'systemctl --user stop docker.service')]],
                ['action' => 'stop', 'unit' => true, 'unit_rc' => 3]],
            'stop-disabled-unit' => [[0, 'Docker stop requested for fixtur01', null, ['39:15'], [$account('5s', 'systemctl --user disable --now docker.service')]],
                ['action' => 'stop', 'unit' => true, 'disabled' => true]],
            // The account's own docker processes are asked to stop, then killed; the unrelated process (pid 77) never gets a signal.
            'stop-survivors' => [[1, null, 'Docker stop failed for fixtur01: remaining pid(s): 39, 40, 41', ['39:15', '40:15', '41:15', '39:9', '40:9', '41:9'], $none],
                ['action' => 'stop', 'survivors' => true]],
            // A process directory that no longer belongs to the account is never signalled.
            'stop-owner-changed' => [[0, null, null, $none, $none], ['action' => 'stop', 'owner' => 1003]],
            'restart-normal' => [[0, 'Docker start requested for fixtur01', null, ['39:15'], [["'300s'", 'nohup dockerd-rootless.sh']]], ['action' => 'restart']],
            'restart-scan-fails' => [[1, null, 'process check failed', ['39:15'], $none], ['action' => 'restart', 'scan_failure' => 2]],
            'containers-invalid' => [[1, null, 'Invalid container ID list', $none, $none], ['argv' => ['userDocker.php', 'fixtur01', 'start-containers', 'bad']]],
            'containers-start' => [[0, 'Started 1 of 1 container(s) for fixtur01', null, $none, [$account('5s', 'DOCKER_HOST'), $account('120s', 'DOCKER_HOST'), $account('30s', 'DOCKER_HOST')]],
                ['action' => 'start-containers']],
            'containers-disabled' => [[0, 'Docker start blocked for fixtur01', null, $none, $none], ['action' => 'start-containers', 'disabled' => true]],
            'containers-not-ready' => [[1, null, 'Docker not ready for fixtur01; containers not started', $none, ['each' => $account('5s', 'docker info')]],
                ['action' => 'start-containers', 'not_ready' => true]],
            // A failed start adds the bounded, account-scoped mount inspection.
            'containers-partial' => [[1, 'Started 1 of 1 container(s) for fixtur01', null, $none, [$account('5s', 'DOCKER_HOST'), $account('120s', 'DOCKER_HOST'), $account('30s', 'DOCKER_HOST'), $inspect]],
                ['action' => 'start-containers', 'container_rc' => 1]],
        ];
    }

    public function testLifecycleBehaviorSnapshots(): void
    {
        foreach ($this->lifecycleExpectations() as $name => [$expected, $case]) {
            [$rc, $stdout, $stderr, $signals, $commands] = $expected;
            $action = $case['action'] ?? 'start';
            $case['argv'] = $case['argv'] ?? ['userDocker.php', 'fixtur01', $action];
            if ($action === 'start-containers') $case['argv'][] = str_repeat('a', 64);
            if (!empty($case['debug'])) $case['argv'][] = '--debug';
            $result = $this->pmssExecShellCommand(escapeshellarg(PHP_BINARY).' '.escapeshellarg($this->pmssRepoPath('scripts/lib/tests/fixtures/userDockerLifecycle.php')).' '.escapeshellarg(json_encode($case)));
            $trace = $this->pmssDecodeJsonArray($result['output']);
            $this->assertSame(null, $trace['fatal'], $name);
            $this->assertSame($rc, $result['rc'], $name.' exit code');
            if ($stdout !== null) $this->assertTrue(strpos($trace['stdout'], $stdout) !== false, $name.' stdout: '.$trace['stdout']);
            if ($stderr !== null) $this->assertTrue(strpos(implode('', $trace['stderr']), $stderr) !== false, $name.' stderr: '.implode('', $trace['stderr']));
            else $this->assertSame([], $trace['stderr'], $name.' stderr');
            $sent = [];
            $ran = [];
            foreach ($trace['events'] as $event) {
                if ($event[0] === 'signal') $sent[] = $event[1].':'.$event[2];
                if ($event[0] === 'command' || $event[0] === 'linger') $ran[] = $event[1];
            }
            $this->assertSame($signals, $sent, $name.' signals');
            if (isset($commands['each'])) {
                // The readiness probe is retried; every attempt is the same bounded account-scoped call and nothing else runs.
                $this->assertTrue(count($ran) >= 1, $name.' runs the probe');
                $commands = array_fill(0, count($ran), $commands['each']);
            }
            $this->assertSame(count($commands), count($ran), $name.' commands: '.implode(' | ', $ran));
            foreach ($commands as $index => $fragments) {
                foreach ($fragments as $fragment) $this->assertTrue(strpos($ran[$index], $fragment) !== false, $name.' command '.$index.' lacks '.$fragment.': '.$ran[$index]);
            }
        }
    }
}
