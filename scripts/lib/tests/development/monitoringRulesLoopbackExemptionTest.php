<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';
require_once __DIR__.'/../fixtures/UpdateStep2FlowTrait.php';
require_once dirname(__DIR__, 2).'/network/iptables.php';
require_once dirname(__DIR__, 2).'/traffic.php';

class MonitoringRulesLoopbackExemptionTest extends EntrypointFixtureTestCase
{
    use UpdateStep2FlowTrait;
    public function testMonitoringRulesUseAccountUidsAsMarks(): void
    {
        $rules = \networkMonitoringRulesRender([1001, 2002, 4004], ['10.0.0.0/8']);
        foreach ([1001, 2002, 4004] as $uid) {
            $this->assertStringContainsString("--uid-owner {$uid} -j MARK --set-mark {$uid}", $rules);
        }
        $this->assertStringNotContainsString('--set-mark 1\n', $rules);
    }

    public function testNoRegisteredPortsPreservesAccountingBytes(): void
    {
        $expected = "/sbin/iptables -A OUTPUT -d 127.0.0.0/8 -j ACCEPT\n"
            ."/sbin/iptables -A OUTPUT -d 10.0.0.0/8 -m owner --uid-owner 1001 -j ACCEPT\n"
            ."/sbin/iptables -A OUTPUT ! -d 10.0.0.0/8 -m owner --uid-owner 1001 -j MARK --set-mark 1001\n"
            ."/sbin/iptables -A OUTPUT -m owner --uid-owner 1001 -j ACCEPT\n"
            ."/sbin/iptables -A OUTPUT -d 10.0.0.0/8 -j ACCEPT\n";
        $this->assertSame($expected, \networkMonitoringRulesRender(['fixtur01' => 1001], ['10.0.0.0/8']));
        $this->assertSame("/sbin/iptables -A OUTPUT -d 127.0.0.0/8 -j ACCEPT\n", \networkMonitoringRulesRender([], []));
    }

    public function testOwnerGuardPrecedesLoopbackAndKeepsAccountingBytes(): void
    {
        $users = ['fixtur01' => 1001, 'fixtur02' => '2002'];
        $prefix = '';
        foreach ([1001 => [22001, 32001], 2002 => [22002]] as $uid => $ports) {
            foreach ($ports as $port) {
                $prefix .= "/sbin/iptables -A OUTPUT -o lo -p tcp --syn --dport {$port} -m owner ! --uid-owner {$uid} -m owner ! --uid-owner 0 -j REJECT --reject-with tcp-reset\n";
            }
        }
        $rules = \networkMonitoringRulesRender($users, ['10.0.0.0/8'], ['fixtur01' => [22001, 32001], 'fixtur02' => [22002]]);
        $this->assertSame($prefix.\networkMonitoringRulesRender($users, ['10.0.0.0/8']), $rules);
        // Parsing for either apply path must retain both negated owners verbatim.
        $this->assertSame(explode("\n", rtrim(str_replace('/sbin/iptables ', '', $rules))), \networkParseMonitoringCommands($rules));
    }

    public function testOwnerGuardRejectsMalformedInputsAndDeduplicatesPorts(): void
    {
        $users = ['fixtur01' => 1001, 'fixtur02' => '2002;id', 'fixtur03' => 1.5, 'fixtur04' => -1, 'fixtur05' => '4294967295'];
        $ports = ['fixtur01' => [true, 1023, 1024, '1024', 65535, 65536, '22000;id', "22000\0", [], 3.5],
            'fixtur02' => [23000], 'fixtur03' => [24000], 'fixtur04' => [25000], 'fixtur05' => [26000]];
        $rules = \networkMonitoringRulesRender($users, [], $ports);
        $guard = strstr($rules, '/sbin/iptables -A OUTPUT -d 127.0.0.0/8', true);
        $this->assertSame(2, substr_count($guard, '-j REJECT'));
        $this->assertStringContainsAllStrings(['--dport 1024 ', '--dport 65535 '], $guard);
        $this->assertSame(2, substr_count($guard, '--uid-owner 1001 -m owner ! --uid-owner 0'));
    }

    public function testOwnerUidRequiresUnsignedIntegerWithinLinuxRange(): void
    {
        foreach ([null, [], true, 1.5, -1, '', '1e3', "1001\0", '4294967295', str_repeat('9', 40)] as $uid) {
            $this->assertSame(null, \networkMonitoringOwnerUid($uid));
        }
        foreach ([0 => '0', 1001 => '01001', 4294967294 => '4294967294'] as $expected => $uid) {
            $this->assertSame($expected, \networkMonitoringOwnerUid($uid));
        }
    }

    public function testOwnerGuardEmptyMapKeepsLegacyRules(): void
    {
        $users = ['fixtur01' => 1001, 'fixtur02' => 1002];
        foreach ([[], ['10.0.0.0/8', '192.168.0.0/16']] as $localnets) {
            $this->assertSame(\networkMonitoringRulesRender($users, $localnets), \networkMonitoringRulesRender($users, $localnets, []));
        }
    }

    public function testMonitoringCallerAlwaysReadsRegistryWithoutHostMarker(): void
    {
        // Run the rule builder with fixture accounts and a fixture WebUI port registry: the produced rules carry the
        // cross-account loopback guard, ahead of the loopback exemption, whatever host marker files exist.
        $path = $this->pmssRepoPath('scripts/util/makeMonitoringRules.php');
        $script = <<<'PHP'
namespace MonitoringRulesFixture;
function pmssResourceLogManagedUserUids() { return ['fixtur01' => 1001]; }
function networkIptablesOwnerMatchAvailable() { return true; }
function networkLoadLocalnets() { return ['10.0.0.0/8']; }
function networkQbittorrentWebUiPortsRead($userUids) { return getenv('FIXTURE_PORTS') === '' ? [] : ['fixtur01' => [22001]]; }
PHP;
        $script .= 'eval('.var_export('namespace MonitoringRulesFixture;'.$this->pmssEntrypointFileSource('scripts/util/makeMonitoringRules.php',
            ['\'/scripts/lib/' => '\''.$this->pmssRepoPath('scripts/lib').'/', '__DIR__' => var_export(dirname($path), true)]), true).');';
        $guard = '/sbin/iptables -A OUTPUT -o lo -p tcp --syn --dport 22001 -m owner ! --uid-owner 1001 -m owner ! --uid-owner 0 -j REJECT --reject-with tcp-reset';

        $rules = $this->pmssExecInlinePhp($script, ['FIXTURE_PORTS' => '1']);
        $this->assertSame(0, $rules['rc'], $rules['output']);
        $this->assertOrderedStrings([$guard, '/sbin/iptables -A OUTPUT -d 127.0.0.0/8 -j ACCEPT', '--uid-owner 1001 -j MARK --set-mark 1001'], $rules['output']);
        $without = $this->pmssExecInlinePhp($script, ['FIXTURE_PORTS' => '']);
        $this->assertStringNotContainsString('REJECT', $without['output'], 'Without registered ports there is no guard line');
        $this->assertStringContainsString('--uid-owner 1001 -j MARK --set-mark 1001', $without['output']);
    }

    public function testOwnerGuardCountersAreExcludedFromTrafficAccounting(): void
    {
        $usage = "0 0 ACCEPT all -- * * 0.0.0.0/0 127.0.0.0/8\n"
            ."2 120 ACCEPT all -- * * 0.0.0.0/0 0.0.0.0/0 owner UID match 1001\n";
        $guard = "3 180 REJECT tcp -- * lo 0.0.0.0/0 0.0.0.0/0 tcp dpt:22001 flags:0x17/0x02 owner UID match ! 1001 owner UID match ! 0 reject-with tcp-reset\n";
        $this->assertSame(\pmssTrafficParseOutputUsage($usage, []), \pmssTrafficParseOutputUsage($guard.$usage, []));
    }

    public function testUpdateRemovesObsoleteMarkerWithoutFollowingLinks(): void
    {
        $events = $this->pmssRunUpdateStep2Flow()['events'];
        $commands = array_column(array_filter($events, static function (array $event): bool { return $event[0] === 'step'; }), 2, 1);
        $cleanup = $commands['Removing retired host marker files'];
        foreach (['qbittorrentLoopbackOwnerGuard', 'socket-table-privacy', 'qbittorrentWebuiEnforce', 'agentWebLogin', 'ext4-group-prealloc'] as $retired) {
            $this->assertStringContainsString('/etc/seedbox/config/'.$retired.'.enabled', $cleanup, $retired.' marker must be removed by update');
        }
        $root = $this->pmssMakeTempDir('pmss-loopback-cleanup-');
        $path = $root.'/marker';
        $this->pmssWriteFile($root.'/target', 'keep');
        $this->pmssEnsureDir($root.'/directory');
        $command = preg_replace('/for path in [^;]+;/', 'for path in '.escapeshellarg($path).';', $cleanup, 1, $replaced);
        $this->assertSame(1, $replaced, 'the test must replace every live path with its temp path');
        foreach (['missing', 'file', 'link', 'dangling', 'directory-link', 'directory'] as $kind) {
            if ($kind === 'file') $this->pmssWriteFile($path, '');
            if ($kind === 'link') symlink($root.'/target', $path);
            if ($kind === 'dangling') symlink($root.'/absent', $path);
            if ($kind === 'directory-link') symlink($root.'/directory', $path);
            if ($kind === 'directory') $this->pmssEnsureDir($path);
            // Repeating the same migration is harmless, including for missing paths.
            for ($run = 0; $run < 2; $run++) {
                $result = $this->pmssExecShellCommand($command);
                $this->assertSame(0, $result['rc']);
                clearstatcache();
                $this->assertFalse(is_link($path));
                $this->assertSame($kind === 'directory', file_exists($path));
                $this->assertSame('keep', file_get_contents($root.'/target'));
                $this->assertTrue(is_dir($root.'/directory'));
                $this->assertFalse(file_exists($root.'/absent'));
            }
        }
    }
}
