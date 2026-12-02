<?php
/**
 * State, new/changed/resolved diff and the commit of the account-home ownership scan (ADR 0359).
 * Everything lives in one root-only directory; summary.json (homeOwnerScanSummary.php) is what the
 * nightly account-integrity read collects.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../runtime.php';
require_once __DIR__.'/../runtime/locks.php';
require_once __DIR__.'/homeOwnerScanSummary.php';

/** Resolved findings kept, in rows and in days. */
const PMSS_HOME_OWNER_SCAN_RESOLVED_ROWS = 100;
const PMSS_HOME_OWNER_SCAN_RESOLVED_DAYS = 14;

/** Root-only directory holding summary.json, state.json, state.lock and events.jsonl. */
function pmssHomeOwnerScanStateDir(): string
{
    return rtrim(pmssStateDir(), '/').'/ownership-scan';
}

/** @return array{homes:array<string,array>,resolved:array<int,array>,caps_probe:string} saved state; an unreadable file is a first run */
function pmssHomeOwnerScanStateRead(string $dir): array
{
    $state = pmssJsonFileReadAssoc($dir.'/state.json', true);
    return ['homes' => is_array($state['homes'] ?? null) ? $state['homes'] : [], 'caps_probe' => is_string($state['caps_probe'] ?? null) ? $state['caps_probe'] : 'unknown',
        'resolved' => is_array($state['resolved'] ?? null) ? $state['resolved'] : [], 'last_run' => is_array($state['last_run'] ?? null) ? $state['last_run'] : null];
}

/**
 * Compare one home's findings with what the previous scan knew.
 *
 * Unseen entries are only dropped as resolved when the walk was complete and not cut at the entry limit,
 * and never when their class was not looked at in this scan (a pass that was skipped cannot show that
 * what it would have found is gone).
 *
 * @param array<string,array> $known key => {fp,first_seen,uid,class,path}
 * @param array<string,array{class:string,path:string,uid:?int,fingerprint:string}> $findings key => finding
 * @param array<int,string> $unlooked classes whose known entries are kept as they are
 * @return array{new:array,changed:array,resolved:array,known:array}
 */
function pmssHomeOwnerScanDiff(array $known, array $findings, bool $trustAbsence, int $now = 0, array $unlooked = []): array
{
    $new = $changed = $next = $resolved = [];
    foreach ($findings as $key => $finding) {
        $first = (int) ($known[$key]['first_seen'] ?? $now);
        $next[$key] = ['fp' => $finding['fingerprint'], 'first_seen' => $first, 'uid' => $finding['uid'] ?? null,
            'class' => $finding['class'], 'path' => $finding['path']];
        if (!isset($known[$key])) {
            $new[$key] = $finding;
        } elseif (($known[$key]['fp'] ?? '') !== $finding['fingerprint']) {
            $changed[$key] = $finding;
        }
    }
    foreach ($known as $key => $old) {
        if (isset($findings[$key])) {
            continue;
        }
        if ($trustAbsence && !in_array($old['class'] ?? '', $unlooked, true)) {
            $resolved[$key] = $old;
        } else {
            $next[$key] = $old;
        }
    }
    return ['new' => $new, 'changed' => $changed, 'resolved' => $resolved, 'known' => $next];
}

/**
 * Merge one scan result into a saved state: scanned homes replace their entry, a full run drops homes
 * that left /home, resolved history is pruned by age and rows, and a skipped capability pass keeps the last probe.
 *
 * @param array{homes:array,resolved:array,caps_probe:string} $state
 * @param array{homes:array,resolved:array,caps:string,names:array,full:bool} $out
 */
function pmssHomeOwnerScanMerge(array $state, array $out, int $now): array
{
    foreach ($out['homes'] as $name => $entry) {
        $state['homes'][$name] = $entry;
    }
    if ($out['full']) {
        $state['homes'] = array_intersect_key($state['homes'], array_flip($out['names']));
    }
    $keep = $now - PMSS_HOME_OWNER_SCAN_RESOLVED_DAYS * 86400;
    $state['resolved'] = array_slice(array_values(array_filter(array_merge($state['resolved'], $out['resolved']),
        static function (array $row) use ($keep): bool { return (int) $row['resolved_at'] >= $keep; })), -PMSS_HOME_OWNER_SCAN_RESOLVED_ROWS);
    $state['caps_probe'] = $out['caps'] === 'skipped' ? $state['caps_probe'] : $out['caps'];
    // Only a full run describes the fleet-wide scan; a single pre-repair record must not replace its cost figures.
    $state['last_run'] = $out['full'] ? $out['counts'] : ($state['last_run'] ?? null);
    return $state;
}

/**
 * Merge scanned homes into the saved state under the state lock and publish state and summary
 * atomically as root-only files. The cron run and the pre-repair record share this one writer.
 *
 * @param array{homes:array,resolved:array,events:array,counts:array,caps:string,names:array,full:bool} $out
 */
function pmssHomeOwnerScanCommit(string $dir, array $out, int $now, int $lockSeconds = 60): bool
{
    if (!pmssEnsureSafeDir($dir, 0700) || ($lock = pmssHomeOwnerScanLock($dir, $lockSeconds)) === false) {
        return false;
    }
    $state = pmssHomeOwnerScanMerge(pmssHomeOwnerScanStateRead($dir), $out, $now);
    $summary = pmssHomeOwnerScanSummary($state, $now);
    $stateJson = pmssJsonEncodeSafe($state, JSON_UNESCAPED_SLASHES);
    $summaryJson = pmssJsonEncodeSafe($summary, JSON_UNESCAPED_SLASHES);
    $ok = is_string($stateJson) && is_string($summaryJson) && pmssHomeOwnerScanEventsAppend($dir, $out['events'])
        && pmssWriteManagedFile($dir.'/state.json', $stateJson."\n", 'root', 'root', 0600)
        && pmssWriteManagedFile($dir.'/summary.json', $summaryJson."\n", 'root', 'root', 0600);
    fclose($lock);
    return $ok;
}

/** Append event rows (root-only file); the file is moved aside once past 5 MiB so it stays bounded. */
function pmssHomeOwnerScanEventsAppend(string $dir, array $rows): bool
{
    $path = $dir.'/events.jsonl';
    clearstatcache(true, $path);
    if (is_file($path) && (int) @filesize($path) > 5 * 1048576) {
        @rename($path, $path.'.1');
    }
    foreach ($rows as $row) {
        if (!pmssJsonLineAppend($path, $row)) {
            return false;
        }
    }
    return $rows === [] || @chmod($path, 0600);
}

/** Publish a summary that says the scan could not look (for example /home not mounted); the state is left as it was. */
function pmssHomeOwnerScanUnknown(string $dir, int $now, string $reason, int $lockSeconds = 30): bool
{
    if (!pmssEnsureSafeDir($dir, 0700) || ($lock = pmssHomeOwnerScanLock($dir, $lockSeconds)) === false) {
        return false;
    }
    $summary = ['status' => 'unknown', 'reason' => $reason] + pmssHomeOwnerScanSummary(pmssHomeOwnerScanStateRead($dir), $now);
    $json = pmssJsonEncodeSafe($summary, JSON_UNESCAPED_SLASHES);
    $ok = is_string($json) && pmssWriteManagedFile($dir.'/summary.json', $json."\n", 'root', 'root', 0600);
    fclose($lock);
    return $ok;
}

/** Take the state lock, retrying for up to $seconds; false when it stays held, so a stuck holder never hangs the caller. */
function pmssHomeOwnerScanLock(string $dir, int $seconds)
{
    $deadline = time() + max(0, $seconds);
    do {
        $handle = pmssLockFileAcquire($dir.'/state.lock', true, 'c', false, true, $busy);
        if ($handle !== false || !$busy) {
            return $handle;
        }
        sleep(1);
    } while (time() < $deadline);
    return false;
}
