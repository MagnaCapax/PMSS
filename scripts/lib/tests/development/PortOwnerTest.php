<?php
namespace PMSS\Tests;

require_once __DIR__.'/../common/TestCase.php';
require_once __DIR__.'/../../network/portOwner.php';

/** The decision names who holds a loopback port from kernel socket tables given as text. */
final class PortOwnerTest extends TestCase
{
    private const HEADER4 = "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n";
    private const HEADER6 = "  sl  local_address                         remote_address                        st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n";

    /** One row of /proc/net/tcp (IPv4 address as 8 hex digits). */
    private function row4(string $address, int $port, string $state, int $uid, int $inode = 777): string
    {
        return sprintf("   0: %s:%04X 00000000:0000 %s 00000000:00000000 00:00000000 00000000 %5d        0 %d 1 0000000000000000 100 0 0 10 0\n",
            $address, $port, $state, $uid, $inode);
    }

    /** One row of /proc/net/tcp6 (address as 32 hex digits). */
    private function row6(string $address, int $port, string $state, int $uid, int $inode = 888): string
    {
        return sprintf("   0: %s:%04X 00000000000000000000000000000000:0000 %s 00000000:00000000 00:00000000 00000000 %5d        0 %d 1 0000000000000000 100 0 0 10 0\n",
            $address, $port, $state, $uid, $inode);
    }

    /** An account's own listener on exact loopback is its own; any other uid on it is foreign. */
    public function testIpv4LoopbackListenerIsOwnOrForeign(): void
    {
        $table = self::HEADER4.$this->row4('0100007F', 24000, '0A', 1001);
        $this->assertSame('own', \pmssNetworkPortOwnerDecide($table, self::HEADER6, 24000, 1001));
        $this->assertSame('foreign', \pmssNetworkPortOwnerDecide($table, self::HEADER6, 24000, 1002));
        $this->assertSame('foreign', \pmssNetworkPortOwnerDecide(self::HEADER4.$this->row4('0100007F', 24000, '0A', 0), self::HEADER6, 24000, 1001));
    }

    /** The IPv4 wildcard serves a dial to 127.0.0.1 as well. */
    public function testIpv4WildcardListenerCounts(): void
    {
        $table = self::HEADER4.$this->row4('00000000', 24000, '0A', 1001);
        $this->assertSame('own', \pmssNetworkPortOwnerDecide($table, self::HEADER6, 24000, 1001));
        $this->assertSame('foreign', \pmssNetworkPortOwnerDecide($table, self::HEADER6, 24000, 1002));
    }

    /** Every holder of the deciding tier must be the account: one foreign holder makes it foreign. */
    public function testMixedHoldersOfOneTierAreForeign(): void
    {
        $table = self::HEADER4.$this->row4('0100007F', 24000, '0A', 1001).$this->row4('0100007F', 24000, '0A', 1002);
        $this->assertSame('foreign', \pmssNetworkPortOwnerDecide($table, self::HEADER6, 24000, 1001));
    }

    /** The exact loopback tier decides before the wildcard tier. */
    public function testExactLoopbackDecidesBeforeWildcard(): void
    {
        $table = self::HEADER4.$this->row4('00000000', 24000, '0A', 1002).$this->row4('0100007F', 24000, '0A', 1001);
        $this->assertSame('own', \pmssNetworkPortOwnerDecide($table, self::HEADER6, 24000, 1001));
    }

    /** A v6only socket held by a different uid never changes the answer for the account's IPv4 listener. */
    public function testForeignIpv6SocketDoesNotOverrideAnIpv4Holder(): void
    {
        $tcp = self::HEADER4.$this->row4('0100007F', 24000, '0A', 1001);
        $tcp6 = self::HEADER6.$this->row6('00000000000000000000000000000000', 24000, '0A', 1002);
        $this->assertSame('own', \pmssNetworkPortOwnerDecide($tcp, $tcp6, 24000, 1001));
    }

    /** Without an IPv4 holder the IPv6 wildcard or mapped listeners decide, as for a dual-stack client. */
    public function testIpv6OnlyHolderDecidesWithoutAnIpv4Holder(): void
    {
        foreach (['00000000000000000000000000000000', '0000000000000000FFFF000000000000', '0000000000000000FFFF00000100007F'] as $address) {
            $tcp6 = self::HEADER6.$this->row6($address, 24000, '0A', 1001);
            $this->assertSame('own', \pmssNetworkPortOwnerDecide(self::HEADER4, $tcp6, 24000, 1001));
            $this->assertSame('foreign', \pmssNetworkPortOwnerDecide(self::HEADER4, $tcp6, 24000, 1002));
        }
        // ::1 is not an address a dial to 127.0.0.1 reaches.
        $tcp6 = self::HEADER6.$this->row6('00000000000000000000000001000000', 24000, '0A', 1002);
        $this->assertSame('none', \pmssNetworkPortOwnerDecide(self::HEADER4, $tcp6, 24000, 1001));
    }

    /** Only LISTEN rows with a socket inode count; the rows a busy host fills the table with do not. */
    public function testOnlyListeningRowsWithAnInodeCount(): void
    {
        $table = self::HEADER4.$this->row4('0100007F', 24000, '06', 0, 0).$this->row4('0100007F', 24000, '01', 1002)
            .$this->row4('0100007F', 24000, '0A', 1002, 0).$this->row4('0100007F', 24001, '0A', 1002);
        $this->assertSame('none', \pmssNetworkPortOwnerDecide($table, self::HEADER6, 24000, 1001));
        $this->assertSame('foreign', \pmssNetworkPortOwnerDecide($table, self::HEADER6, 24001, 1001));
    }

    /** A table that cannot be read or is not a socket table, or a bad request, is unknown, never own. */
    public function testUnreadableOrInvalidInputIsUnknown(): void
    {
        $table = self::HEADER4.$this->row4('0100007F', 24000, '0A', 1001);
        $this->assertSame('unknown', \pmssNetworkPortOwnerDecide(null, self::HEADER6, 24000, 1001));
        $this->assertSame('unknown', \pmssNetworkPortOwnerDecide($table, null, 24999, 1001));
        $this->assertSame('unknown', \pmssNetworkPortOwnerDecide("garbage\n".$this->row4('0100007F', 24000, '0A', 1001), self::HEADER6, 24000, 1001));
        $this->assertSame('unknown', \pmssNetworkPortOwnerDecide($table, self::HEADER6, 24000, 0));
        $this->assertSame('unknown', \pmssNetworkPortOwnerDecide($table, self::HEADER6, 80, 1001));
    }

    /** One read serves the decisions of a pass, the next read is taken once the snapshot is old. */
    public function testObserverReadsAgainOnlyAfterTheSnapshotAgesOut(): void
    {
        $now = 1000;
        $reads = [];
        $table = self::HEADER4.$this->row4('0100007F', 24000, '0A', 1001);
        $observer = \pmssNetworkPortOwnerObserver(static function (string $family) use (&$reads, &$table): ?string {
            $reads[] = $family;
            return $family === 'tcp' ? $table : self::HEADER6;
        }, 5, static function () use (&$now): int { return $now; });
        $this->assertSame('own', $observer(24000, 1001));
        $this->assertSame('foreign', $observer(24000, 1002));
        $this->assertSame(['tcp', 'tcp6'], $reads);
        // The listener changed: a fresh read shows it.
        $table = self::HEADER4.$this->row4('0100007F', 24000, '0A', 1002);
        $now = 1003;
        $this->assertSame('own', $observer(24000, 1001));
        $now = 1006;
        $this->assertSame('foreign', $observer(24000, 1001));
        $this->assertSame(['tcp', 'tcp6', 'tcp', 'tcp6'], $reads);
    }

    /** Filtering keeps the answers: the reduced table decides like the full one. */
    public function testListenRowReductionKeepsTheDecision(): void
    {
        $noise = str_repeat($this->row4('0100007F', 40000, '01', 1001, 5), 50);
        $table = self::HEADER4.$noise.$this->row4('0100007F', 24000, '0A', 1001).$noise;
        $reduced = \pmssNetworkPortOwnerListenRows($table);
        $this->assertSame(2, count(array_filter(explode("\n", $reduced), 'strlen')));
        $this->assertSame(\pmssNetworkPortOwnerDecide($table, self::HEADER6, 24000, 1001), \pmssNetworkPortOwnerDecide($reduced, self::HEADER6, 24000, 1001));
    }
}
