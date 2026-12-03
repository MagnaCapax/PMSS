<?php
/**
 * Account integrity: passwd classification and the account-name filter. Pure functions, no filesystem access.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

/** Names that may appear in the integrity report; every other name is dropped and counted. */
const PMSS_ACCOUNT_INTEGRITY_NAME_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

/** True when the account name passes the report's name filter. */
function pmssAccountIntegrityNameValid($name): bool
{
    return is_string($name) && preg_match(PMSS_ACCOUNT_INTEGRITY_NAME_PATTERN, $name) === 1;
}

/**
 * Keep the names that pass the filter, in order and unique; count the others in $rejected.
 *
 * @param array<int,mixed> $names
 * @param string|null $placeholderPrefix when set, a rejected name is kept as "<prefix>-N" instead of dropped,
 *                                       so a finding about an unnamable entry is never lost
 * @return array<int,string>
 */
function pmssAccountIntegrityFilterNames(array $names, int &$rejected, $placeholderPrefix = null): array
{
    $kept = [];
    foreach ($names as $name) {
        if (pmssAccountIntegrityNameValid($name)) {
            $kept[$name] = true;
            continue;
        }
        $rejected++;
        if ($placeholderPrefix !== null) $kept[$placeholderPrefix.'-'.$rejected] = true;
    }
    return array_map('strval', array_keys($kept));
}

/**
 * Parse /etc/passwd text into entries; lines with fewer than 7 fields or a non-numeric uid are skipped.
 *
 * @return array<int,array{name:string,uid:int,gid:int,home:string}>
 */
function pmssAccountIntegrityPasswdParse(string $text): array
{
    $entries = [];
    foreach (preg_split('/\r?\n/', $text) as $line) {
        $parts = explode(':', $line);
        if (count($parts) < 7 || $parts[0] === '' || $parts[0][0] === '#' || !ctype_digit($parts[2]) || !ctype_digit($parts[3])) continue;
        $entries[] = ['name' => $parts[0], 'uid' => (int) $parts[2], 'gid' => (int) $parts[3], 'home' => $parts[5]];
    }
    return $entries;
}

/**
 * Find the entries that should not exist on a PMSS host: a second uid 0 and a system uid with a home under /home.
 *
 * @param array<int,array{name:string,uid:int,gid:int,home:string}> $entries
 * @return array{uid0_nonroot:array<int,string>,low_uid_home:array<int,string>}
 */
function pmssAccountIntegrityPasswdClassify(array $entries): array
{
    $classes = ['uid0_nonroot' => [], 'low_uid_home' => []];
    foreach ($entries as $entry) {
        if ($entry['uid'] === 0 && $entry['name'] !== 'root') $classes['uid0_nonroot'][] = $entry['name'];
        elseif ($entry['uid'] >= 1 && $entry['uid'] <= 999 && strpos($entry['home'], '/home/') === 0) $classes['low_uid_home'][] = $entry['name'];
    }
    return $classes;
}
