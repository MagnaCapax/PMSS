<?php
/** Collision-free subordinate ID grants for account transfers. @license GPL-3.0-only */

require_once __DIR__.'/subordinateIds.php';

/**
 * Read every owner's reservations; malformed or unavailable input cannot authorize a grant.
 * @return array<int, array{0:string, 1:int, 2:int}>|null
 */
function pmssSubordinateIdEntries(string $kind): ?array
{
    if ($kind !== 'uid' && $kind !== 'gid') {
        return null;
    }
    try {
        $lines = @file(pmssSubordinateIdPath($kind), FILE_IGNORE_NEW_LINES);
    } catch (\Throwable $e) {
        return null;
    }
    if ($lines === false) {
        return null;
    }

    $entries = [];
    foreach ($lines as $line) {
        if ($line === '' || ctype_space($line) || $line[0] === '#') {
            continue;
        }
        $parts = explode(':', $line);
        if (count($parts) !== 3 || $parts[0] === '') {
            return null;
        }
        // Keep low IDs too: every owner's allocation is already spoken for.
        // Do not trim numeric fields: whitespace and NUL corruption must fail closed.
        $range = pmssUnsignedDecimalIntFieldsParse(array_slice($parts, 1));
        if ($range === null || $range[1] < 1 || pmssIntAdd($range[0], $range[1]) === null) {
            return null;
        }
        $entries[] = [$parts[0], $range[0], $range[1]];
    }
    return $entries;
}

/** Find the first unreserved half-open span within the transfer identity's ID bounds. */
function pmssSubordinateIdFreeStart(array $reserved, int $count): ?int
{
    // Bound the request before adding it to a candidate, avoiding integer overflow.
    if ($count < 1 || $count > 4294967295 - 100000) {
        return null;
    }
    usort($reserved, static function (array $a, array $b): int { return $a[0] <=> $b[0]; });
    $first = 100000;
    foreach ($reserved as [$start, $length]) {
        if ($start >= $first && $start - $first >= $count) {
            return $first;
        }
        // Sweeping past overlapping reservations also handles unsorted, nested ranges.
        $first = max($first, $start + $length);
        if ($first > 4294967295 - $count) {
            return null;
        }
    }
    return $first;
}

/** Grant only the missing IDs through shadow, then verify ownership and revoke an unsafe grant. */
function pmssSubordinateIdsEnsureTotal(string $user, int $primaryId, string $kind, int $needed): int
{
    if ($needed < 1) {
        return 0;
    }
    // Count the same username/numeric-owner view that the receiver's mapper consumes.
    $held = array_sum(array_column(pmssSubordinateIdRanges($user, $primaryId, $kind), 1));
    $missing = $needed - $held;
    if ($missing < 1) {
        return 0;
    }
    $entries = pmssSubordinateIdEntries($kind);
    if ($entries === null) {
        throw new RuntimeException('Subordinate ID file is unreadable or malformed', 1);
    }
    // A high primary ID must remain outside the additional subordinate span too.
    $reserved = [[$primaryId, 1]];
    foreach ($entries as $entry) {
        $reserved[] = [$entry[1], $entry[2]];
    }
    $first = pmssSubordinateIdFreeStart($reserved, $missing);
    if ($first === null) {
        throw new RuntimeException('No free subordinate ID span for the target account', 1);
    }

    // Shadow takes inclusive endpoints; reservation and overlap checks stay half-open.
    $span = $first.'-'.($first + $missing - 1);
    logMessage('[INFO] Target '.$user.' holds '.$held.' subordinate '.$kind.'s; source needs '.$needed.'; granting '.$span);
    $flag = $kind === 'uid' ? '--add-subuids' : '--add-subgids';
    $command = pmssBuildCommand('usermod', [$flag, $span, $user]);
    if (runStep('Granting subordinate '.$kind.'s '.$span.' to '.$user, $command) !== 0) {
        throw new RuntimeException('Granting target subordinate IDs failed', 1);
    }

    // usermod does not reject another owner's reservation; recheck after its write.
    $after = pmssSubordinateIdEntries($kind);
    $overlap = false;
    foreach ($after ?? [] as [$owner, $start, $count]) {
        if ($owner !== $user && $owner !== (string) $primaryId
            && $start < $first + $missing && $first < $start + $count) {
            $overlap = true;
        }
    }
    // A successful command exit alone cannot establish that the account gained its IDs.
    $total = array_sum(array_column(pmssSubordinateIdRanges($user, $primaryId, $kind), 1));
    if ($after === null || $overlap || $total < $needed) {
        $flag = $kind === 'uid' ? '--del-subuids' : '--del-subgids';
        $revoked = false;
        try {
            $revoked = runStep('Revoking subordinate '.$kind.'s '.$span.' from '.$user,
                pmssBuildCommand('usermod', [$flag, $span, $user])) === 0;
        } catch (\Throwable $e) {
            // The verification failure must still stop the transfer; a revoke that did not happen is reported below.
        }
        // A span that could not be revoked stays in the file: say so, so the operator removes it with the same usermod call.
        logMessage($revoked
            ? '[ERR] Target subordinate '.$kind.' grant '.$span.' for '.$user.' failed verification and was revoked'
            : '[ERR] Target subordinate '.$kind.' grant '.$span.' for '.$user.' failed verification and could NOT be revoked: run usermod '.$flag.' '.$span.' '.$user);
        throw new RuntimeException(($overlap ? 'Granted subordinate ID span overlaps another account'
            : 'Granted subordinate IDs could not be verified').($revoked ? '' : '; revocation failed'), 1);
    }
    return $missing;
}
