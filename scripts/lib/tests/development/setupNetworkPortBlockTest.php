<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';

class SetupNetworkPortBlockTest extends TestCase
{
    /**
     * The rule set (DROP for the default torrent web ports and the rate-limited low-MSS log) and the refusal of an unsafe
     * interface name are run by networkSetupCharacterizationTest. What is left is what the setup library must load, and the
     * root script that calls it, which needs absolute /scripts paths and /proc, so its call lines are checked as text.
     */
    public function testSetupNetworkKeepsPortBlockAndSafetyContracts(): void
    {
        $this->assertSame('yes', $this->pmssRunRepoInlinePhpRequire('scripts/lib/network/setup.php',
            'echo function_exists("networkSetupUplinkRead") && function_exists("networkSetupFirewallCommands") ? "yes" : "no";'));
        $this->pmssAssertRepoFileContainsAllStrings('scripts/util/setupNetwork.php', [
            "@file_put_contents('/proc/sys/net/ipv4/ip_forward', '1') === false",
            "logMessage('setupNetwork: unable to enable IPv4 forwarding')",
            'networkSetupUplinkRead($networkConfig)',
            'networkSetupFirewallCommands($monitoringCommands, networkSetupDropsPrivateSources($networkConfig))',
        ]);
    }
}
