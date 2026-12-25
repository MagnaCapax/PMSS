<?php
/** Decide which account holds a loopback TCP port from the kernel's listener tables. @license GPL-3.0-only */

require_once __DIR__.'/portHolder.php';

/** IPv6 local addresses a dial to 127.0.0.1 can reach: wildcard, mapped wildcard and mapped loopback. */
const PMSS_NETWORK_PORT_OWNER_V6_ADDRESSES = [
    '00000000000000000000000000000000', '0000000000000000FFFF000000000000', '0000000000000000FFFF00000100007F',
];

/** True when the text is a kernel socket table: it starts with its own header row. */
function pmssNetworkPortOwnerTableValid(?string $table): bool
{
    return is_string($table) && strpos((string) strtok($table, "\n"), 'local_address') !== false;
}

/** Keep the header and the LISTEN rows: a busy host holds tens of thousands of other rows. */
function pmssNetworkPortOwnerListenRows(string $table): string
{
    $rows = [];
    foreach (explode("\n", $table) as $index => $line) {
        if ($index === 0 || strpos($line, ' 0A ') !== false) $rows[] = $line;
    }
    return implode("\n", $rows);
}

/**
 * Name the holder of a port as `own`, `foreign`, `none` or `unknown`.
 *
 * Decided like the kernel routes a dial to 127.0.0.1: the exact loopback listeners first, then the IPv4
 * wildcard, then IPv6. A tier with a holder decides alone, so a v6only socket never changes an IPv4 answer,
 * and every holder of the deciding tier must be the account. A table that cannot be read is `unknown`.
 */
function pmssNetworkPortOwnerDecide(?string $tcp, ?string $tcp6, int $port, int $uid): string
{
    if ($uid < 1 || !pmssNetworkPortInRange($port, 1024) || !pmssNetworkPortOwnerTableValid($tcp)) return 'unknown';
    foreach ([['0100007F'], ['00000000']] as $tier) {
        $owners = pmssNetworkPortListenerOwners((string) $tcp, $port, $tier);
        if ($owners !== []) return count(array_unique($owners)) === 1 && $owners[0] === $uid ? 'own' : 'foreign';
    }
    if (!pmssNetworkPortOwnerTableValid($tcp6)) return 'unknown';
    $owners = pmssNetworkPortListenerOwners((string) $tcp6, $port, PMSS_NETWORK_PORT_OWNER_V6_ADDRESSES);
    if ($owners === []) return 'none';
    return count(array_unique($owners)) === 1 && $owners[0] === $uid ? 'own' : 'foreign';
}

/**
 * Return a decider `fn(port, uid)` over the kernel's current listener tables.
 *
 * The tables are read again when the last read is older than $maxAge seconds, so one watchdog pass over
 * many accounts costs one read, and an earlier snapshot never outlives the pass. The reader and the clock
 * are the seams for table fixtures.
 */
function pmssNetworkPortOwnerObserver(?callable $read = null, int $maxAge = 5, ?callable $clock = null): callable
{
    $read = $read ?? static function (string $family): ?string {
        $raw = @file_get_contents('/proc/net/'.$family);
        return is_string($raw) ? $raw : null;
    };
    $clock = $clock ?? 'time';
    $snapshot = null;
    $taken = 0;
    return static function (int $port, int $uid) use ($read, $clock, $maxAge, &$snapshot, &$taken): string {
        $now = $clock();
        if ($snapshot === null || $now - $taken > $maxAge) {
            $snapshot = [];
            foreach (['tcp', 'tcp6'] as $family) {
                $table = $read($family);
                $snapshot[$family] = is_string($table) ? pmssNetworkPortOwnerListenRows($table) : null;
            }
            $taken = $now;
        }
        return pmssNetworkPortOwnerDecide($snapshot['tcp'], $snapshot['tcp6'], $port, $uid);
    };
}
