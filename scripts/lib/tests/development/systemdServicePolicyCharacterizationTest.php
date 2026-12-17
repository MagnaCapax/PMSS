<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once dirname(__DIR__, 2).'/update/services/systemd.php';

class SystemdServicePolicyCharacterizationTest extends TestCase
{
    /** A seedbox host keeps these system services off; adding a unit to the list is fine, losing one is not. */
    public function testSeedboxSystemServicePolicyListsEveryUnitThatMustStayOff(): void
    {
        $required = ['lighttpd', 'deluged', 'deluge-web', 'transmission-daemon', 'redis-server', 'memcached', 'rpcbind', 'rpcbind.socket',
            'nfs-kernel-server', 'nfs-server', 'nfs-idmapd', 'rpc-statd', 'smbd', 'nmbd', 'samba', 'avahi-daemon', 'avahi-daemon.socket',
            'cups', 'cups.socket', 'cups.path', 'cups-browsed', 'apache2', 'docker.service', 'docker.socket', 'containerd', 'exim4',
            'qbittorrent-nox'];
        $specs = \pmssSeedboxSystemServiceSpecs();
        $this->assertSame([], array_values(array_diff($required, array_keys($specs))), 'units missing from the policy');
        foreach ($specs as $unit => $label) {
            $this->assertTrue(is_string($label) && $label !== '', $unit.' needs a label');
        }
    }
}
