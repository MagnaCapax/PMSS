<?php
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/EntrypointFixtureTestCase.php';

class SetupNetworkPortBlockTest extends EntrypointFixtureTestCase
{
    /** Run the root network script with the host effects recorded: what it asks of the setup library, in order. */
    private function setupNetworkEvents(bool $ownerMatch, bool $atomicApplies): array
    {
        $path = $this->pmssRepoPath('scripts/util/setupNetwork.php');
        $stubs = <<<'STUBS'
namespace SetupNetworkFixture;
function note(...$event) { $GLOBALS['events'][] = $event; }
function pmssListManagedUsers($script) { return ['fixtur01']; }
function networkLoadConfig() { return ['marker' => 'config']; }
function networkLoadLocalnets() { return ['fixture-net']; }
function networkSetupUplinkRead($config) { note('uplink', $config); return ['eth-fixture', 1000]; }
function networkIptablesOwnerMatchAvailable() { return $GLOBALS['ownerMatch']; }
function networkLoadMonitoringCommands() { return ['monitor-rule']; }
function networkSetupDropsPrivateSources($config) { return true; }
function networkSetupFirewallCommands($monitoring, $dropsPrivate) { note('firewall', $monitoring, $dropsPrivate); return ['filter' => ['f'], 'nat' => ['n']]; }
function file_put_contents($path, $data, $flags = 0) { note('write', $path, $data); return false; }
function logMessage($message) { note('log', $message); }
function networkIptablesRenderCommandSets($filter, $nat, $replacements) { note('render', $replacements); return ['filter' => 'F', 'nat' => 'N']; }
function networkApplyIptablesAtomically($filter, $nat) { note('apply'); return $GLOBALS['atomicApplies']; }
function networkApplyIptablesFallback($filter, $nat, $replacements) { note('fallback'); }
function networkBuildFireqosConfig($config, $users, $localnets) { note('fireqos-config', $config['interface'], $config['speed'], $users, $localnets); return 'fireqos'; }
function networkApplyFireqos($config) { note('fireqos-apply', $config); return true; }
STUBS;
        $script = '$GLOBALS["events"] = []; $GLOBALS["ownerMatch"] = '.var_export($ownerMatch, true).'; $GLOBALS["atomicApplies"] = '.var_export($atomicApplies, true).';'
            .'register_shutdown_function(function () { echo "\n@@".json_encode($GLOBALS["events"]); }); eval('.var_export($stubs, true).');'
            .'eval('.var_export('namespace SetupNetworkFixture;'.$this->pmssEntrypointFileSource(
                'scripts/util/setupNetwork.php', ["'/scripts/" => "'".dirname($path, 2)."/"]), true).');';
        $result = $this->pmssExecInlinePhp($script);
        $this->assertSame(0, $result['rc'], $result['output']);
        return $this->pmssDecodeJsonArray(substr($result['output'], (int) strrpos($result['output'], '@@') + 2), $result['output']);
    }

    /**
     * The rule set (DROP for the default torrent web ports and the rate-limited low-MSS log) and the refusal of an unsafe
     * interface name are run by networkSetupCharacterizationTest. This runs the root script that calls the library: the
     * firewall is built from the uplink and the monitoring rules, forwarding is switched on, and a failed forwarding write
     * is logged.
     */
    public function testSetupNetworkKeepsPortBlockAndSafetyContracts(): void
    {
        $this->assertSame('yes', $this->pmssRunRepoInlinePhpRequire('scripts/lib/network/setup.php',
            'echo function_exists("networkSetupUplinkRead") && function_exists("networkSetupFirewallCommands") ? "yes" : "no";'));
        $this->assertSame([
            ['uplink', ['marker' => 'config']], ['firewall', ['monitor-rule'], true],
            ['write', '/proc/sys/net/ipv4/ip_forward', '1'], ['log', 'setupNetwork: unable to enable IPv4 forwarding'],
            ['render', ['##IFACE##' => 'eth-fixture', '##LINK##' => 'eth-fixture']], ['apply'],
            ['fireqos-config', 'eth-fixture', 1000, ['fixtur01'], ['fixture-net']], ['fireqos-apply', 'fireqos'],
        ], $this->setupNetworkEvents(true, true));
        $events = $this->setupNetworkEvents(false, false);
        $this->assertSame(['firewall', [], true], $events[2], 'without the owner match the per-user monitoring rules are left out');
        $this->assertTrue(in_array(['log', 'iptables owner match unavailable; skipping per-user monitoring rules'], $events, true));
        $this->assertTrue(in_array(['fallback'], $events, true), 'a failed atomic restore falls back to sequential rules');
    }
}
