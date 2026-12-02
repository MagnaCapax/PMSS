<?php
/**
 * Metadata walk of one account home for the ownership scan (ADR 0359): the commands, their record
 * parsing and the bounded per-home result. Only owner, mode and type are read, never file contents.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../runtime.php';
require_once __DIR__.'/subordinateIds.php';
require_once __DIR__.'/homeOwnerScanPolicy.php';

/** Matching entries kept per pass and home; a home that fills it is flagged truncated. */
const PMSS_HOME_OWNER_SCAN_LIMIT = 500;

/** Lowest scheduling classes: the cron scan yields to every customer and PMSS job. */
const PMSS_HOME_OWNER_SCAN_PREFIX = 'ionice -c3 nice -n19 ';

/** Find predicate for "id is the account's or in its subordinate ranges"; never true without an account id. */
function pmssHomeOwnerScanIdPredicate(string $flag, ?int $id, array $ranges): string
{
    return $id === null ? '-false' : pmssOwnerIdSetFindPredicate($flag, $id, $ranges);
}

/** Command listing entries whose owner is not the account's (or its subordinate ids) and setgid files with a foreign group. */
function pmssHomeOwnerScanOwnerCommand(string $home, ?int $uid, array $uidRanges, ?int $gid, array $gidRanges, string $prefix = PMSS_HOME_OWNER_SCAN_PREFIX): string
{
    $fields = '\\t%U\\t%G\\t%m\\t%y\\t%P\\0';
    return sprintf(
        "set -o pipefail; %sfind %s -xdev -ignore_readdir_race \\( \\( -not %s -printf %s \\) -o \\( -type f -perm /2000 -not %s -printf %s \\) \\) | head -z -n %d",
        $prefix,
        escapeshellarg($home),
        pmssHomeOwnerScanIdPredicate('-uid', $uid, $uidRanges),
        escapeshellarg('o'.$fields),
        pmssHomeOwnerScanIdPredicate('-gid', $gid, $gidRanges),
        escapeshellarg('s'.$fields),
        PMSS_HOME_OWNER_SCAN_LIMIT
    );
}

/** Command listing file capabilities on the account's own executable files (a capability needs no foreign owner). */
function pmssHomeOwnerScanCapsCommand(string $home, int $uid, string $prefix = PMSS_HOME_OWNER_SCAN_PREFIX): string
{
    return sprintf(
        'set -o pipefail; %sfind %s -xdev -ignore_readdir_race -type f -perm /111 -uid %d -print0 | xargs -0 -r getcap | head -n %d',
        $prefix,
        escapeshellarg($home),
        $uid,
        PMSS_HOME_OWNER_SCAN_LIMIT
    );
}

/** @return array<int,array{kind:string,uid:int,gid:int,mode:string,type:string,path:string}> */
function pmssHomeOwnerScanParseOwner(string $raw): array
{
    $entries = [];
    foreach (explode("\0", $raw) as $record) {
        $parts = explode("\t", $record, 6);
        if (count($parts) !== 6 || !in_array($parts[0], ['o', 's'], true) || !ctype_digit($parts[1])
            || !ctype_digit($parts[2]) || !ctype_digit($parts[3]) || strlen($parts[4]) !== 1) {
            continue;
        }
        $entries[] = ['kind' => $parts[0], 'uid' => (int) $parts[1], 'gid' => (int) $parts[2],
            'mode' => $parts[3], 'type' => $parts[4], 'path' => $parts[5]];
    }
    return $entries;
}

/**
 * Parse getcap output (`path cap_x=ep` from libcap 2.4x and later, `path = cap_x+ep` before).
 *
 * @return array<int,array{kind:string,uid:int,gid:int,mode:string,type:string,path:string,caps:string}>
 */
function pmssHomeOwnerScanParseCaps(string $raw, string $home, int $uid): array
{
    $entries = [];
    $prefix = rtrim($home, '/').'/';
    foreach (explode("\n", $raw) as $line) {
        $cut = strrpos($line, ' cap_');
        if ($cut === false || strpos($line, $prefix) !== 0) {
            continue;
        }
        $path = preg_replace('/ =$/', '', substr($line, 0, $cut));
        $entries[] = ['kind' => 'c', 'uid' => $uid, 'gid' => 0, 'mode' => '0', 'type' => 'f',
            'path' => substr((string) $path, strlen($prefix)), 'caps' => trim(substr($line, $cut))];
    }
    return $entries;
}

/**
 * Walk one home and classify what it holds.
 *
 * @param array{name:string,uid:?int,gid:?int,uidRanges:array,gidRanges:array} $account
 * @param callable $capture takes the command and a timeout in seconds, returns rc, stdout and stderr
 * @param array{caps?:bool,prefix?:string} $options caps=false skips the capability pass; prefix replaces the idle-class prefix
 * @return array{findings:array,complete:bool,truncated:bool,caps:string}
 */
function pmssHomeOwnerScanHome(string $home, array $account, array $allowed, callable $capture, int $timeoutSec, array $options = []): array
{
    $prefix = $options['prefix'] ?? PMSS_HOME_OWNER_SCAN_PREFIX;
    $owner = $capture(pmssHomeOwnerScanOwnerCommand($home, $account['uid'], $account['uidRanges'], $account['gid'], $account['gidRanges'], $prefix), $timeoutSec);
    // Cutting the list at the entry limit ends find with 141 (SIGPIPE) or, because PHP hands its children an ignored SIGPIPE, with 1 (write error);
    // any other failure, or 1 without a full list, leaves the home incomplete.
    $rc = (int) $owner['rc'];
    $entries = pmssHomeOwnerScanParseOwner((string) $owner['stdout']);
    $truncated = count($entries) >= PMSS_HOME_OWNER_SCAN_LIMIT;
    $complete = in_array($rc, [0, 141], true) || ($truncated && $rc === 1);
    $caps = 'skipped';
    if ($account['uid'] !== null && ($options['caps'] ?? true)) {
        $capResult = $capture(pmssHomeOwnerScanCapsCommand($home, $account['uid'], $prefix), $timeoutSec);
        // xargs 123 is a file that vanished before getcap read it; 127 (no getcap) and every other code leave the pass unavailable.
        $capsCut = substr_count((string) $capResult['stdout'], "\n") >= PMSS_HOME_OWNER_SCAN_LIMIT;
        $caps = $capsCut || in_array((int) $capResult['rc'], [0, 123, 141], true) ? 'ok' : 'unavailable';
        $complete = $complete && $caps === 'ok';
        $entries = array_merge($entries, pmssHomeOwnerScanParseCaps((string) $capResult['stdout'], $home, $account['uid']));
    }
    $findings = [];
    foreach ($entries as $entry) {
        if (($finding = pmssHomeOwnerScanClassify($entry, $allowed)) !== null) {
            $findings[pmssHomeOwnerScanFindingKey($finding)] = $finding;
        }
    }
    return ['findings' => $findings, 'complete' => $complete, 'truncated' => $truncated, 'caps' => $caps];
}
