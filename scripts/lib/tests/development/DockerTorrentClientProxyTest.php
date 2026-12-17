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
