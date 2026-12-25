<?php
/**
 * @domain user permissions — deadline of one account's permission pass
 *
 * The pass walks the whole home, so its cost follows the account's entry count, not a
 * fixed number of seconds (ADR 0405). Both update-step2 callers of userPermissions.php
 * take their deadline from here.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once dirname(__DIR__, 2).'/user/log.php';

/**
 * Milliseconds allowed per account entry on top of the base deadline.
 *
 * Measured per entry of one pass's wall time, which includes any wait for the per-account lock behind
 * another walk of the same home: a busy HDD host walked 0.32 ms with an idle-class stat walk (ADR 0359);
 * a 4 to 6 million file account took about 77 minutes, 0.8 to 1.2 ms (4-drive RAID5 host, 2026-12-12; the
 * file count and the 77 minutes are estimates from sampled walks); and a 7.04 million entry account on a
 * virtual guest with its disk saturated (io pressure about 47, steal 22 to 37 percent) had a pass that
 * waited at least 2 h 11 min for that lock, then walked, and was still running at 5 h 34 min: at least
 * 2.8 ms (2026-12-25, read live). 5 ms is about 1.8 times that figure; a 2 ms rate would have cut it
 * in the middle of its walk.
 */
const PMSS_USER_PERMISSIONS_MS_PER_ENTRY = 5;

/**
 * Protective ceiling for one pass, in seconds (24 h, about 17 million entries at 5 ms).
 *
 * Not measured, and no pass is expected near it: an account can raise its own entry count only up
 * to its file quota, and the update holds root cron off while the pass runs, so a walk that never
 * ends must still be cut. A base deadline set higher by the operator is never lowered by it.
 */
const PMSS_USER_PERMISSIONS_CEILING_SECONDS = 86400;

/**
 * Return the number of inodes the account holds on /home from the live quota report.
 *
 * Null when the count is unknown (quota off, no report, no such account), which leaves the
 * base deadline in place.
 */
function pmssUserPermissionsEntryCount(string $user): ?int
{
    // One report per account and run: the restore pass and the refresh pass of one flow share it.
    static $counts = [];
    if (!array_key_exists($user, $counts)) {
        require_once dirname(__DIR__, 2).'/user/quotaFilesReapply.php';
        $rows = pmssQuotaLiveRows([$user]);
        $counts[$user] = isset($rows[$user]['files']) ? (int) $rows[$user]['files'] : null;
    }
    return $counts[$user];
}

/**
 * Size a pass deadline from the account's entry count.
 *
 * Unknown or empty counts keep the base. The scaled value is never below the base and never
 * above the ceiling, except when the base itself is higher. The base is a positive deadline;
 * callers never pass a "no deadline" 0.
 */
function pmssUserPermissionsBudgetSeconds(int $baseSeconds, ?int $entries): int
{
    if ($entries === null || $entries <= 0) {
        return $baseSeconds;
    }
    // Clamp before multiplying so an overflowing counter cannot turn into a float.
    $scaled = $baseSeconds + intdiv(min($entries, 10000000000) * PMSS_USER_PERMISSIONS_MS_PER_ENTRY, 1000);
    return max($baseSeconds, min($scaled, PMSS_USER_PERMISSIONS_CEILING_SECONDS));
}

/**
 * Return the deadline for one account's permission pass and record what it was sized from.
 *
 * The log line carries the entry count so the next change of the rate can be made from
 * measured passes (GH #1268 asks to profile the timeout case before changing any limit).
 */
function pmssUserPermissionsDeadline(string $user, int $baseSeconds): int
{
    $entries = pmssUserPermissionsEntryCount($user);
    $seconds = pmssUserPermissionsBudgetSeconds($baseSeconds, $entries);
    if ($entries !== null && $seconds > 0) {
        pmssUserLog($user, sprintf('userPermissions: deadline %ds for %d entries (base %ds)', $seconds, $entries, $baseSeconds));
    }
    return $seconds;
}
