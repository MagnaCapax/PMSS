<?php
/** Hermetic Docker client identity and proxy routing fixtures. */

namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 4).'/etc/skel/bin/dockerInstallLsio.php';
require_once dirname(__DIR__, 2).'/lighttpd/proxyFragments.php';
require_once dirname(__DIR__, 2).'/lighttpd/dockerClientProxy.php';

final class DockerTorrentClientProxyTest extends TestCase
{
    private function inspectFixture(string $app, string $port): array
    {
        return [
            'Name' => '/'.$app,
            'State' => ['Running' => true],
            'Config' => ['Labels' => ['pmss.client' => $app]],
            'NetworkSettings' => ['Ports' => [$port.'/tcp' => [['HostIp' => '127.0.0.1', 'HostPort' => $port]]]],
        ];
    }

    public function testTorrentClientCatalogAndRunCommandUseLoopbackAndLabel(): void
    {
        $spec = \pmssDockerInstallLsioAppSpec('transmission', '/srv/customer', false);
        $spec['peerPort'] = 23002;
        $this->pmssAssertArraySubsetSame([
            'bindHost' => '127.0.0.1', 'containerPort' => '9091',
            'credentialFile' => '/srv/customer/docker/transmission/pmss-credentials.env',
            'mkdirPaths' => ['/srv/customer/docker/transmission/config', '/srv/customer/downloads', '/srv/customer/watch'],
        ], $spec);
        $command = \pmssDockerInstallLsioDockerRunCommand('transmission', '23001', 'UTC', $spec);
        foreach (['--label' => 'pmss.client=transmission', '-p' => '127.0.0.1:23001:9091',
            '--env-file' => $spec['credentialFile']] as $flag => $expected) {
            $this->assertSame($expected, $command[array_search($flag, $command, true) + 1]);
        }
        // The image is named by its content digest, so a moved tag cannot change what customers run.
        $this->assertMatches('~^lscr\.io/linuxserver/transmission:[^@\s]+@sha256:[0-9a-f]{64}$~', end($command));
        $this->assertFalse(in_array('USER=', $command, true));
        $this->assertFalse(in_array('PASS=', $command, true));
    }

    public function testInspectRequiresRunningLabelledLoopbackClient(): void
    {
        $fixture = $this->inspectFixture('transmission', '9091');
        $this->assertSame(9091, \pmssLighttpdDockerClientPortFromInspect($fixture, 'transmission'));
        $this->assertSame(9091, \pmssLighttpdDockerClientPort('customer', 'transmission',
            self::pmssMakeCallbacks(['inspect' => json_encode($fixture)])['inspect']));
        $stopped = $fixture;
        $stopped['State']['Running'] = false;
        $this->assertSame(null, \pmssLighttpdDockerClientPortFromInspect($stopped, 'transmission'));
        $wrongLabel = $fixture;
        $wrongLabel['Config']['Labels']['pmss.client'] = 'other';
        $this->assertSame(null, \pmssLighttpdDockerClientPortFromInspect($wrongLabel, 'transmission'));
        $wildcard = $fixture;
        $wildcard['NetworkSettings']['Ports']['9091/tcp'][0]['HostIp'] = '0.0.0.0';
        $this->assertSame(null, \pmssLighttpdDockerClientPortFromInspect($wildcard, 'transmission'));
        $wrongName = $fixture;
        $wrongName['Name'] = '/other';
        $this->assertSame(null, \pmssLighttpdDockerClientPortFromInspect($wrongName, 'transmission'));
        $this->assertSame(null, \pmssLighttpdDockerClientPort('bad/user', 'transmission', self::pmssMakeCallbacks(['inspect' => '{}'])['inspect']));
    }

    /** timeout(1) exits 124 at the deadline and 137 after a kill; any other failure means Docker answered. */
    public function testInspectOutcomeTellsNoAnswerFromNoClient(): void
    {
        $line = json_encode($this->inspectFixture('qbittorrent', '8080'));
        foreach ([[124, []], [124, [$line]], [137, []], [137, [$line]]] as $case) {
            $this->assertFalse(\pmssLighttpdDockerInspectOutcome($case[0], $case[1]), (string) $case[0]);
        }
        $this->assertSame($line, \pmssLighttpdDockerInspectOutcome(0, [$line]));
        // Docker answered: no such container (1), unusable output, or the shell could not run the command.
        foreach ([[0, []], [0, [$line, $line]], [1, []], [1, [$line]], [2, []], [125, []], [126, []], [127, []], [-1, []]] as $case) {
            $this->assertSame(null, \pmssLighttpdDockerInspectOutcome($case[0], $case[1]), (string) $case[0]);
        }
    }

    public function testClientLookupReportsADaemonThatDidNotAnswer(): void
    {
        $line = json_encode($this->inspectFixture('qbittorrent', '8080'));
        $lookup = function (string $user, ?callable $inspect, bool $before) {
            $timedOut = $before;
            $port = \pmssLighttpdDockerClientPort($user, 'qbittorrent', $inspect, $timedOut);
            return [$port, $timedOut];
        };
        // No answer in time: no port, and the caller is told the client may still run.
        $this->assertSame([null, true], $lookup('customer', static function () { return false; }, false));
        // Answered with no client, or with nothing usable: the account has no Docker client.
        $this->assertSame([null, false], $lookup('customer', static function () { return null; }, true));
        $this->assertSame([null, false], $lookup('customer', static function () { return 'not json'; }, true));
        $this->assertSame([null, false], $lookup('customer', static function () { return '{}'; }, true));
        // A running labelled client keeps its port and is not a timeout.
        $this->assertSame([8080, false], $lookup('customer', static function () use ($line) { return $line; }, true));
        // A refused user or app never reaches the daemon, so it never counts as a timeout, even from a stale flag.
        $this->assertSame([null, false], $lookup('bad/user', static function () { return false; }, true));
        $timedOut = true;
        $this->assertSame(null, \pmssLighttpdDockerClientPort('customer', 'deluge', static function () { return false; }, $timedOut));
        $this->assertFalse($timedOut);
    }

    public function testDockerFragmentsUsePanelGateAndClientPaths(): void
    {
        $transmission = \pmssLighttpdManagedProxyFragment('transmission', 'customer', 9091);
        $this->assertStringNotContainsString('auth.require = ()', $transmission);
        $this->assertStringContainsAllStrings(['"Authorization" => ""', '"host" => "127.0.0.1"',
            '^/user-customer/transmission/', '"/user-customer/transmission/"  => "/transmission/"',
            '"port" => 9091'], $transmission);
    }

    public function testQbittorrentInspectIgnoresPeerPublishesButRejectsUnsafeWebui(): void
    {
        $fixture = $this->inspectFixture('qbittorrent', '8080');
        $fixture['NetworkSettings']['Ports']['8080/tcp'][0]['HostPort'] = '23001';
        foreach (['tcp', 'udp'] as $protocol) {
            $fixture['NetworkSettings']['Ports']['23002/'.$protocol] = [['HostIp' => '0.0.0.0', 'HostPort' => '23002']];
        }
        $this->assertSame(23001, \pmssLighttpdDockerClientPortFromInspect($fixture, 'qbittorrent'));
        $this->assertSame(23001, \pmssLighttpdDockerClientPort('customer', 'qbittorrent',
            self::pmssMakeCallbacks(['inspect' => json_encode($fixture)])['inspect']));
        foreach (['wildcard', 'label', 'stopped', 'name', 'multiple'] as $case) {
            $invalid = $fixture;
            if ($case === 'wildcard') $invalid['NetworkSettings']['Ports']['8080/tcp'][0]['HostIp'] = '0.0.0.0';
            if ($case === 'label') $invalid['Config']['Labels']['pmss.client'] = 'transmission';
            if ($case === 'stopped') $invalid['State']['Running'] = false;
            if ($case === 'name') $invalid['Name'] = '/other';
            if ($case === 'multiple') $invalid['NetworkSettings']['Ports']['8080/tcp'][] = ['HostIp' => '127.0.0.1', 'HostPort' => '23003'];
            $this->assertSame(null, \pmssLighttpdDockerClientPortFromInspect($invalid, 'qbittorrent'), $case);
        }
        $fragment = \pmssLighttpdManagedProxyFragment('qbittorrent', 'customer', 23001);
        $this->assertStringContainsAllStrings(['^/user-customer/qbittorrent/', '"port" => 23001'], $fragment);
    }
}
