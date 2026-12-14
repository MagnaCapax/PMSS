<?php
/** Attribute listening TCP ports from cached kernel socket tables. @license GPL-3.0-only */

require_once __DIR__.'/../runtime.php';

/** Return valid listener owners in address-priority order; rows never establish bind failure. */
function pmssNetworkPortListenerOwners(string $table, int $port, array $addresses): array
{
    if (!pmssNetworkPortInRange($port, 1024)) return [];
    $owners = [];
    foreach (explode("\n", $table) as $line) {
        $fields = pmssObservedLineColumns($line, 10);
        if ($fields === [] || $fields[3] !== '0A'
            || !ctype_digit($fields[9]) || trim($fields[9], '0') === '') continue;
        // Overflowed or corrupt UIDs cannot name an owner, including UID zero.
        $owner = pmssUnsignedDecimalIntParse($fields[7]);
        if ($owner === null || preg_match('/\A([0-9A-Fa-f]+):([0-9A-Fa-f]{4})\z/', $fields[1], $match) !== 1) continue;
        if (hexdec($match[2]) !== $port || !in_array($match[1], $addresses, true)) continue;
        $owners[$match[1]][] = $owner;
    }
    $result = [];
    foreach ($addresses as $address) {
        foreach ($owners[$address] ?? [] as $owner) $result[] = $owner;
    }
    return $result;
}

/** Name a foreign IPv4 listener, also reporting own-UID evidence to gate tcp6 attribution. */
function pmssNetworkPortForeignListenerUid(string $table, int $port, int $uid, &$held = null): ?int
{
    $held = false;
    if ($uid < 1) return null;
    foreach (pmssNetworkPortListenerOwners($table, $port, ['0100007F', '00000000']) as $owner) {
        $held = true;
        if ($owner !== $uid) return $owner;
    }
    return null;
}

/** Attribute tcp6 only after a failed IPv4 bind and absence of any matching IPv4 listener. */
function pmssNetworkPortForeignListenerUid6(string $table, int $port, int $uid): ?int
{
    if ($uid < 1) return null;
    // Derived Linux proc encodings: wildcard, mapped wildcard and mapped loopback; never ::1.
    $addresses = ['00000000000000000000000000000000', '0000000000000000FFFF000000000000',
        '0000000000000000FFFF00000100007F'];
    foreach (pmssNetworkPortListenerOwners($table, $port, $addresses) as $owner) {
        if ($owner !== $uid) return $owner;
    }
    return null;
}

/** Cache each table once per watchdog process, including unavailable reads. */
function pmssNetworkPortSocketTableRead(string $family = 'tcp'): ?string
{
    static $tables = [];
    if (!in_array($family, ['tcp', 'tcp6'], true)) return null;
    if (!array_key_exists($family, $tables)) $tables[$family] = @file_get_contents('/proc/net/'.$family);
    return is_string($tables[$family]) ? $tables[$family] : null;
}
