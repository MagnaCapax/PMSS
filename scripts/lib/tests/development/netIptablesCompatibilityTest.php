<?php
namespace PMSS\Tests;

require_once dirname(__DIR__, 2).'/net/iptables.php';

class NetIptablesCompatibilityTest extends TestCase
{
    public function testLegacyParseWrapperMatchesCanonicalParser(): void
    {
        $raw = "# comment\n".
            "iptables -A INPUT -s 10.0.0.0/8 -j DROP\n".
            "  /sbin/iptables   -A OUTPUT -j ACCEPT\n";

        $this->assertSame(\networkParseMonitoringCommands($raw), \iptablesParseMonitoring($raw));
    }

}
