<?php
/** Lock-scoped state and summary publication for the account-home ownership scan. @license GPL-3.0-only */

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
    try {
        $state = pmssHomeOwnerScanMerge(pmssHomeOwnerScanStateRead($dir), $out, $now);
        $summary = pmssHomeOwnerScanSummary($state, $now);
        $stateJson = pmssJsonEncodeSafe($state, JSON_UNESCAPED_SLASHES);
        $summaryJson = pmssJsonEncodeSafe($summary, JSON_UNESCAPED_SLASHES);
        $ok = is_string($stateJson) && is_string($summaryJson) && pmssHomeOwnerScanEventsAppend($dir, $out['events'])
            && pmssWriteManagedFile($dir.'/state.json', $stateJson."\n", 'root', 'root', 0600)
            && pmssWriteManagedFile($dir.'/summary.json', $summaryJson."\n", 'root', 'root', 0600);
    } finally {
        // Loading, encoding and publication faults must not retain the owned state lock.
        fclose($lock);
    }
    return $ok;
}

/** Publish a summary that says the scan could not look (for example /home not mounted); the state is left as it was. */
function pmssHomeOwnerScanUnknown(string $dir, int $now, string $reason, int $lockSeconds = 30): bool
{
    if (!pmssEnsureSafeDir($dir, 0700) || ($lock = pmssHomeOwnerScanLock($dir, $lockSeconds)) === false) {
        return false;
    }
    try {
        $summary = ['status' => 'unknown', 'reason' => $reason] + pmssHomeOwnerScanSummary(pmssHomeOwnerScanStateRead($dir), $now);
        $json = pmssJsonEncodeSafe($summary, JSON_UNESCAPED_SLASHES);
        $ok = is_string($json) && pmssWriteManagedFile($dir.'/summary.json', $json."\n", 'root', 'root', 0600);
    } finally {
        // The unknown-summary path owns the same lock lifetime as a completed scan.
        fclose($lock);
    }
    return $ok;
}
