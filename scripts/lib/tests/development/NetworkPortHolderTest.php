<?php
/** Cover service-neutral port owner parsing and cached table reads without host access. */
namespace PMSS\Tests;

require_once __DIR__.'/../../testing/LibraryFixtureTestCase.php';
require_once __DIR__.'/../../testing/booleanFixture.php';
require_once __DIR__.'/../../network/portHolder.php';

final class NetworkPortHolderTest extends LibraryFixtureTestCase
{
    private function row(string $address = '0100007F', string $owner = '1002', string $state = '0A', string $inode = '123'): string
    {
        return "0: {$address}:5BA0 00000000:0000 {$state} 0 0 0 {$owner} 0 {$inode}\n";
    }

    public function testForeignUidAndOwnHolderFlagPreserveIpv4ObserverContract(): void
    {
        foreach (['0100007F', '00000000'] as $address) {
            $this->assertSame(1002, \pmssNetworkPortForeignListenerUid($this->row($address), 23456, 1001, $held));
            $this->assertTrue($held);
            $this->assertSame(null, \pmssNetworkPortForeignListenerUid($this->row($address, '1001'), 23456, 1001, $held));
            $this->assertTrue($held);
        }
        // Row order cannot hide a separate foreign listener or reverse address priority.
        foreach ([$this->row('00000000', '1003').$this->row(), $this->row().$this->row('00000000', '1003')] as $table)
            $this->assertSame(1002, \pmssNetworkPortForeignListenerUid($table, 23456, 1001));
        $this->assertSame(1002, \pmssNetworkPortForeignListenerUid($this->row('0100007F', '1001').$this->row(), 23456, 1001));
        $this->assertSame(0, \pmssNetworkPortForeignListenerUid($this->row('0100007F', '0'), 23456, 1001));
    }

    public function testCorruptOrUnrelatedRowsCannotNameOwners(): void
    {
        foreach (['', 'sl local_address rem_address st', "\0".$this->row(), rtrim($this->row(), "\n")."\0",
            $this->row('0100000A'), $this->row('0100007F', '-1'), $this->row('0100007F', PHP_INT_MAX.'0'),
            $this->row('0100007F', 'unknown'), $this->row('0100007F', '1002', '01'),
            $this->row('0100007F', '1002', '0A', '0'), $this->row('0100007F', '1002', '0A', '000'),
            $this->row('0100007F', '1002', '0A', 'invalid'), str_replace('5BA0', 'ZZZZ', $this->row())] as $table) {
            $this->assertSame(null, \pmssNetworkPortForeignListenerUid($table, 23456, 1001, $held));
            $this->assertFalse($held);
        }
        foreach ([0, 80, 1023, 23457, 65536] as $port)
            $this->assertSame(null, \pmssNetworkPortForeignListenerUid($this->row(), $port, 1001));
        foreach ([-1, 0] as $uid)
            $this->assertSame(null, \pmssNetworkPortForeignListenerUid($this->row(), 23456, $uid));
    }

    public function testDerivedTcp6CoverageExcludesLoopbackAndOtherInterfaces(): void
    {
        // Derived Linux encodings; these are not captured dual-stack runtime evidence.
        foreach (['00000000000000000000000000000000', '0000000000000000FFFF000000000000',
            '0000000000000000FFFF00000100007F'] as $address) {
            $this->assertSame(1002, \pmssNetworkPortForeignListenerUid6($this->row($address), 23456, 1001));
            $this->assertSame(null, \pmssNetworkPortForeignListenerUid6($this->row($address, '1001'), 23456, 1001));
            $this->assertSame(null, \pmssNetworkPortForeignListenerUid($this->row($address), 23456, 1001, $held));
            $this->assertFalse($held);
        }
        foreach (['0100007F', '00000000000000000000000001000000',
            '000080FE000000000000000001000000'] as $address)
            $this->assertSame(null, \pmssNetworkPortForeignListenerUid6($this->row($address), 23456, 1001));
    }

    public function testCacheReadsEachFamilyOnceIncludingFailuresAndRejectsOtherPaths(): void
    {
        $this->assertSame([['fixture', 'fixture', null, null, null, null], ['/proc/net/tcp', '/proc/net/tcp6']],
            $this->pmssRunInlinePhpJson($this->pmssLibraryFixture('PortTableCacheFixture', 'scripts/lib/network/portHolder.php', <<<'PHP'
function file_get_contents($path) { $GLOBALS['reads'][] = $path; return substr($path, -1) === '6' ? false : 'fixture'; }
$reads = [];
PHP
        ).\pmssTestingJsonReportSource(<<<'PHP'
foreach (['tcp', 'tcp', 'tcp6', 'tcp6', '../tcp', 'udp'] as $family) $results[] = pmssNetworkPortSocketTableRead($family);
PHP, '[$results, $reads]', '$results = [];')));
    }
}
