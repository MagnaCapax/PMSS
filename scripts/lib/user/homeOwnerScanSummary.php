<?php
/**
 * Fleet summary of the account-home ownership scan (ADR 0359): the one file the nightly account-integrity
 * read collects. It is bounded by construction, so the reader never has to skip it as too large, and it
 * names when the last full scan finished, because update-time records refresh generated_at without a full scan.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/../log/json.php';

/** Summary schema version the fleet-side reader checks. */
const PMSS_HOME_OWNER_SCAN_SCHEMA = 1;

/** Findings listed in the summary (at most 25 per account, most serious kinds first) and resolved findings shown. */
const PMSS_HOME_OWNER_SCAN_SUMMARY_FINDINGS = 200;
const PMSS_HOME_OWNER_SCAN_PER_ACCOUNT = 25;
const PMSS_HOME_OWNER_SCAN_SUMMARY_RESOLVED = 50;

/**
 * Largest summary written, in bytes. The account-integrity reader (`PMSS_ACCOUNT_INTEGRITY_OWNERSHIP_MAX_BYTES`,
 * 32768) replaces a larger file with a too_large error, which would lose every finding listed in it.
 */
const PMSS_HOME_OWNER_SCAN_SUMMARY_MAX_BYTES = 30000;

/** Seriousness order of the finding kinds, lowest first: what survives when a list is cut. */
const PMSS_HOME_OWNER_SCAN_KIND_RANK = ['setuid' => 0, 'filecap' => 1, 'setgid' => 2, 'uid0-account' => 3, 'home-owner' => 4, 'orphan-home' => 5, 'root-owned' => 6, 'foreign-owned' => 7];

/**
 * Listed rows of every account home and the per-kind totals: most serious kind first, newest first within a kind,
 * at most 25 per account. The kind order holds for the whole list as well as for each account, so the cut at
 * 200 rows and the byte bound that follows it drop the least serious rows, never a setuid or capability one.
 */
function pmssHomeOwnerScanSummaryRows(array $homes): array
{
    $rows = [];
    $byClass = [];
    $total = 0;
    foreach ($homes as $name => $home) {
        $mine = [];
        foreach ($home['known'] ?? [] as $row) {
            $byClass[$row['class']] = ($byClass[$row['class']] ?? 0) + 1;
            $mine[] = ['account' => (string) $name, 'path_rel' => (string) $row['path'], 'owner_uid' => $row['uid'] ?? null,
                'kind' => (string) $row['class'], 'first_seen' => gmdate('c', (int) $row['first_seen'])];
        }
        // One flooded home must not push every other account's findings out of the list.
        usort($mine, static function (array $a, array $b): int {
            return (PMSS_HOME_OWNER_SCAN_KIND_RANK[$a['kind']] ?? 9) <=> (PMSS_HOME_OWNER_SCAN_KIND_RANK[$b['kind']] ?? 9) ?: strcmp($b['first_seen'], $a['first_seen']) ?: strcmp($a['path_rel'], $b['path_rel']);
        });
        $rows = array_merge($rows, array_slice($mine, 0, PMSS_HOME_OWNER_SCAN_PER_ACCOUNT));
        $total += count($mine);
    }
    usort($rows, static function (array $a, array $b): int {
        return (PMSS_HOME_OWNER_SCAN_KIND_RANK[$a['kind']] ?? 9) <=> (PMSS_HOME_OWNER_SCAN_KIND_RANK[$b['kind']] ?? 9) ?: strcmp($b['first_seen'], $a['first_seen']) ?: strcmp($a['account'].$a['path_rel'], $b['account'].$b['path_rel']);
    });
    ksort($byClass);
    return [$rows, $byClass, $total];
}

/**
 * Fleet summary built from the whole state.
 *
 * A reader treats a missing file, a last_full_scan_epoch that is old or null, homes_incomplete or
 * homes_truncated above zero, and a status other than ok as "not looked", never as clean. generated_at
 * and oldest_scan_age_seconds are also refreshed by the one-account record taken before a permission
 * repair, so they do not tell whether the daily scan still runs; last_full_scan_epoch does. last_run holds
 * the last full run's own cost: runtime, estimated entries per second, io pressure before, after and
 * averaged over it, and why homes were deferred (io-pressure or budget). The file is cut to
 * PMSS_HOME_OWNER_SCAN_SUMMARY_MAX_BYTES (resolved rows first, then listed findings from the end of the list: least serious, oldest);
 * findings_count and findings_by_class always carry the full totals.
 *
 * @param array{homes:array,resolved:array,caps_probe?:string,last_run?:?array} $state
 */
function pmssHomeOwnerScanSummary(array $state, int $now): array
{
    [$rows, $byClass, $total] = pmssHomeOwnerScanSummaryRows($state['homes']);
    $scanned = $incomplete = $truncated = 0;
    $oldest = null;
    foreach ($state['homes'] as $home) {
        $age = (int) ($home['scanned_at'] ?? 0);
        $scanned += $age > 0 ? 1 : 0;
        $incomplete += ($home['complete'] ?? true) ? 0 : 1;
        $truncated += ($home['truncated'] ?? false) ? 1 : 0;
        $oldest = $oldest === null ? $age : min($oldest, $age);
    }
    $last = $state['last_run'] ?? null;
    $finished = isset($last['finished_at']) ? (int) $last['finished_at'] : null;
    $summary = ['schema' => PMSS_HOME_OWNER_SCAN_SCHEMA, 'generated_at' => gmdate('c', $now), 'generated_epoch' => $now,
        'last_full_scan_epoch' => $finished, 'last_full_scan_at' => $finished === null ? null : gmdate('c', $finished),
        'status' => $incomplete === 0 && $truncated === 0 && ($state['caps_probe'] ?? 'unknown') === 'ok' && (int) ($last['deferred'] ?? 0) === 0 ? 'ok' : 'partial',
        'reason' => $last['skipped_reason'] ?? null, 'caps_probe' => $state['caps_probe'] ?? 'unknown',
        'scanned_accounts' => $scanned, 'homes_incomplete' => $incomplete, 'homes_truncated' => $truncated,
        'oldest_scan_age_seconds' => $oldest === null ? null : max(0, $now - $oldest),
        'findings_count' => $total, 'findings_by_class' => (object) $byClass,
        'findings' => array_slice($rows, 0, PMSS_HOME_OWNER_SCAN_SUMMARY_FINDINGS), 'findings_truncated' => false,
        'resolved_recent' => array_slice(array_reverse($state['resolved']), 0, PMSS_HOME_OWNER_SCAN_SUMMARY_RESOLVED), 'last_run' => $last];
    return pmssHomeOwnerScanSummaryBound($summary, $total);
}

/** Cut a summary to the size limit: resolved rows first, then listed findings from the end of the list (least serious, oldest); findings_truncated says whether any listed row was dropped. */
function pmssHomeOwnerScanSummaryBound(array $summary, int $total): array
{
    while (strlen((string) pmssJsonEncodeSafe($summary, JSON_UNESCAPED_SLASHES)) > PMSS_HOME_OWNER_SCAN_SUMMARY_MAX_BYTES) {
        if ($summary['resolved_recent'] !== []) {
            $summary['resolved_recent'] = array_slice($summary['resolved_recent'], 0, intdiv(count($summary['resolved_recent']), 2));
        } elseif ($summary['findings'] !== []) {
            $summary['findings'] = array_slice($summary['findings'], 0, intdiv(count($summary['findings']) * 4, 5));
        } else {
            break;
        }
    }
    $summary['findings_truncated'] = $total > count($summary['findings']);
    return $summary;
}
