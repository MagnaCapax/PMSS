<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class OpenvpnHelpersTest extends TestCase
{
    private function assertOpenvpnArtifactPathsRemainInlined(string $path, array $needles = []): void
    {
        $this->pmssAssertRepoFileContainsAllStrings($path, array_merge([
            "strpos(\$hostname, '.') !== false",
            "str_replace('.', '-', \$fqdn)",
            "'/home/openvpn-'.\$slug.'.ovpn'",
            "'/home/openvpn-'.\$slug.'.crt'",
        ], $needles));
    }

    public function testConfigureOpenvpnStillBuildsPmFqdnSlugAndHomeArtifactsInline(): void
    {
        $this->assertOpenvpnArtifactPathsRemainInlined('scripts/util/configureOpenvpn.php');
    }

    /** Run the configuration script unchanged with the host's files, commands and logs supplied by the scenario and recorded. */
    private function runConfigureOpenvpn(array $scenario): array
    {
        $dir = '/etc/openvpn/easy-rsa';
        $base = ['/etc/openvpn', $dir, $dir.'/easyrsa', $dir.'/vars', $dir.'/pki/ca.crt', '/etc/skel/www', '/etc/seedbox/config/template.openvpn.client.config'];
        $scenario = $scenario + ['hostname' => 'node.example.test', 'openvpn' => false, 'present' => $base];
        $source = $this->pmssReadRepoFile('scripts/util/configureOpenvpn.php');
        $source = preg_replace('/^\h*require_once [^\n]+;\n/m', '', substr($source, strpos($source, '<?php') + 5));
        $script = 'namespace OpenvpnFixture; $GLOBALS["scenario"] = '.var_export($scenario, true).';'
            .'require_once '.var_export($this->pmssRepoPath('scripts/lib/runtime/filesystemHost.php'), true).';'.<<<'FIXTURE'
$GLOBALS['events'] = [];
register_shutdown_function(static function () { echo "\n@@EVENTS@@".json_encode($GLOBALS['events'])."\n"; });
function ev(string $kind, ...$data): void { $GLOBALS['events'][] = array_merge([$kind], $data); }
function requireRoot() {}
function pmssHostnameRead($default = '') { return $GLOBALS['scenario']['hostname']; }
function pmssCommandPath($name) { return $GLOBALS['scenario']['openvpn'] ? '/usr/sbin/openvpn' : ''; }
function pmssOpenvpnServerCertificateRenewalPlan($path) { return ['renew' => false, 'reason' => 'valid', 'not_after' => null]; }
function pmssOpenvpnDhParametersRepairPlan($dir) { return ['repair' => false, 'reason' => '']; }
function pmssEnvFlagEnabled($name) { return false; }
function pmssSystemdRuntimeAvailable() { return false; }
function logmsg($message) { ev('log', $message); }
function pmssLogStatus($status, $message, $rc) { ev('status', $status, $message); }
function runStep($label, $command) { ev('step', $label, $command); return 0; }
function is_file($path) { return in_array($path, $GLOBALS['scenario']['present'], true); }
function is_dir($path) { return in_array($path, $GLOBALS['scenario']['present'], true); }
function file_exists($path) { return in_array($path, $GLOBALS['scenario']['present'], true); }
function file_get_contents($path) { return 'client ##SERVER_HOSTNAME## ##CONFIG_FILENAME##'; }
function file_put_contents($path, $data) { ev('write', $path); return strlen($data); }
function chmod($path, $mode) { return true; }
FIXTURE
            .'eval('.var_export('namespace OpenvpnFixture;'.$source, true).');';
        $run = $this->pmssExecInlinePhp($script);
        $parts = explode('@@EVENTS@@', $run['output']);
        $events = json_decode((string) end($parts), true);
        $this->assertTrue(is_array($events) && $events !== [], 'configureOpenvpn run failed: '.substr($run['output'], 0, 1500));
        return $events;
    }

    /** The recorded events of one kind, without the kind. */
    private function openvpnEvents(array $events, string $kind): array
    {
        return array_values(array_map(static function (array $event): array { return array_slice($event, 1); },
            array_filter($events, static function (array $event) use ($kind): bool { return $event[0] === $kind; })));
    }

    public function testConfigureOpenvpnSkipRequiresSkelBundle(): void
    {
        $ready = ['/etc/openvpn/openvpn.conf', '/etc/openvpn/easy-rsa/pki/issued/server.crt', '/home/openvpn-node-example-test.ovpn', '/home/openvpn-node-example-test.crt'];
        $present = array_merge(['/etc/openvpn', '/etc/openvpn/easy-rsa', '/etc/openvpn/easy-rsa/easyrsa', '/etc/openvpn/easy-rsa/vars', '/etc/openvpn/easy-rsa/pki/ca.crt', '/etc/skel/www'], $ready);
        // Without the skel download bundle the account is not finished and the provisioning steps run.
        $missing = $this->runConfigureOpenvpn(['openvpn' => true, 'present' => $present]);
        $this->assertSame([], $this->openvpnEvents($missing, 'status'));
        $this->assertTrue(in_array(['Bundling OpenVPN client package for web download'], array_map(static function (array $step): array { return array_slice($step, 0, 1); },
            $this->openvpnEvents($missing, 'step')), true));
        // With all three artifacts the run stops at the skip and changes nothing.
        $done = $this->runConfigureOpenvpn(['openvpn' => true, 'present' => array_merge($present, ['/etc/skel/www/openvpn-config.tgz'])]);
        $this->assertSame([['SKIP', 'OpenVPN already configured; skipping provisioning']], $this->openvpnEvents($done, 'status'));
        $this->assertSame([], $this->openvpnEvents($done, 'step'));
        $this->assertSame([], $this->openvpnEvents($done, 'write'));
    }

    public function testConfigureOpenvpnSkipsWithoutPackagedEasyRsa(): void
    {
        // The package is expected from the dpkg baseline; nothing is fetched at run time when it is missing.
        $events = $this->runConfigureOpenvpn(['present' => ['/etc/openvpn']]);
        $this->assertSame([['Ensuring OpenVPN directory', "install -d -m 0755 '/etc/openvpn'"]], $this->openvpnEvents($events, 'step'));
        $this->assertSame([], $this->openvpnEvents($events, 'write'));
        $this->assertTrue(in_array(['[WARN] EasyRSA package not installed (expected from the dpkg baseline); skipping OpenVPN provisioning'], $this->openvpnEvents($events, 'log'), true));
    }

    public function testConfigureOpenvpnValidatesHostnameBeforeHomeArtifacts(): void
    {
        $artifacts = static function (array $events): array {
            return array_values(array_filter(array_map(static function (array $event): string { return $event[0] === 'write' ? $event[1] : ($event[0] === 'step' ? $event[1] : ''); }, $events),
                static function (string $what): bool { return strpos($what, '/home/') === 0 || strpos($what, 'Exporting CA') === 0 || strpos($what, 'Bundling') === 0; }));
        };
        $valid = $this->runConfigureOpenvpn([]);
        $this->assertSame(['/home/openvpn-node-example-test.ovpn', 'Exporting CA certificate for clients'], $artifacts($valid));
        // A hostname that is not valid publishes nothing under /home and is reported.
        $invalid = $this->runConfigureOpenvpn(['hostname' => 'bad host;name']);
        $this->assertSame([], $artifacts($invalid));
        $this->assertTrue(in_array(['[WARN] OpenVPN hostname invalid; skipping client artifact publication'], $this->openvpnEvents($invalid, 'log'), true));
    }
}
