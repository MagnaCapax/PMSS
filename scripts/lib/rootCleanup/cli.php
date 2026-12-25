<?php
/** Root cleanup CLI control; dry-run remains the default.
 * @license GPL-3.0-only
 */

require_once __DIR__.'/../cli/optionParser.php';
require_once __DIR__.'/../log.php';
require_once __DIR__.'/../runtime/cli.php';
require_once __DIR__.'/policy.php';
require_once __DIR__.'/collect.php';
require_once __DIR__.'/apply.php';
require_once __DIR__.'/report.php';

/** Preserve option parsing and the root-use gate before any candidate scan. */
function pmssSafeRootCleanupMain(array $argv): int
{
    $help = "\nSafe root-filesystem cleanup — reclaim REGENERABLE cruft ONLY (whitelist).\n"
        . "Usage: safeRootCleanup.php [--apply] [--min-pct N] [--log-days N] [--journal-mb N] [--force] [--json PATH] [--quiet]\n\n"
        . "  --apply         Actually free space (DEFAULT is dry-run: report only).\n"
        . "  --min-pct N     In --apply, refuse unless root use%% >= N (default 90). --force overrides.\n"
        . "  --log-days N    Delete rotated/atop logs older than N days (default 3).\n"
        . "  --journal-mb N  journald vacuum target size in MB (default 200).\n"
        . "  --force         Run --apply even below --min-pct (still whitelist-only).\n"
        . "  --json PATH     Per-run JSONL audit (default /var/log/pmss/safe-root-cleanup.jsonl).\n"
        . "  --quiet         Suppress the human summary (cron-friendly).\n\n"
        . "NEVER touches /home, /var/www, customer data, /etc, /root, /boot, or live logs.\n"
        . "Security logs (auth.log, kern.log, wtmp, btmp, lastlog, faillog, users.log, users.jsonl) go LAST: rotated\n"
        . "copies are removed only while root use stays >= max(--min-pct, 90)% after everything else,\n"
        . "oldest first, one stderr warning each (ADR 0357, ADR 0390).\n"
        . "Not a live-log-storm tool — a filling live syslog/kern.log is fixed by killing the source.\n\n";

    if (($parsed = pmssParseCliTokensOrHelp($argv, $help, ['min-pct', 'log-days', 'journal-mb', 'json'])) === null) {
        return 0;
    }

    $apply     = pmssCliOptionPresent($parsed, 'apply');
    $force     = pmssCliOptionPresent($parsed, 'force');
    $quiet     = pmssCliOptionPresent($parsed, 'quiet');
    $minPct    = pmssCliOptionInt($parsed, 'min-pct', null, 90);
    $logDays   = max(1, pmssCliOptionInt($parsed, 'log-days', null, 3));
    $journalMb = max(50, pmssCliOptionInt($parsed, 'journal-mb', null, 200));
    $jsonPath  = pmssCliOptionString($parsed, 'json', null, '/var/log/pmss/safe-root-cleanup.jsonl');

    $now      = time();
    $rootFree = pmssSafeRootCleanupSpaceBytes(@disk_free_space('/'));
    $rootTot  = pmssSafeRootCleanupSpaceBytes(@disk_total_space('/'));
    // Failed free-space reads must use the existing unknown-capacity fallback, not certify 100% use.
    $rootUsePct = $rootFree !== null && $rootTot !== null
        ? pmssSafeRootCleanupRootUsePct($rootFree, $rootTot) : 0;
    $rootFree = $rootFree ?? 0;
    $rootTot = $rootTot ?? 0;

    if ($apply && !$force && $rootUsePct < $minPct) {
        if (!$quiet) {
            echo "Root use {$rootUsePct}% < --min-pct {$minPct}%: nothing to do (use --force to override).\n";
        }
        return 0;
    }

    // Discover once in legacy order; the same candidates supply execution and audit counts.
    [$rotated, $security] = pmssSafeRootCleanupSplitSecurityLogs(pmssSafeRootCleanupCollectRotatedLogs($logDays, $now));
    $candidates = [
        'rotated_logs' => $rotated,
        'atop_logs' => pmssSafeRootCleanupCollectAtopLogs($logDays, $now),
        'distupgrade_tmp' => pmssSafeRootCleanupCollectDistUpgradeTmp(),
    ];
    $estimates = [
        'apt_cache' => pmssSafeRootCleanupPathBytes('/var/cache/apt/archives'),
        'journald' => max(0, pmssSafeRootCleanupPathBytes(pmssSafeRootCleanupDefaultJournalDir()) - ($journalMb * 1048576)),
    ] + array_map('array_sum', $candidates);

    if (!$apply) {
        if (!$quiet) {
            echo "DRY-RUN — root use {$rootUsePct}% (" . pmssSafeRootCleanupHuman($rootFree) . " free). Freeable estimate:\n";
            pmssSafeRootCleanupPrintClasses($estimates);
            echo sprintf("  %-16s %10s\n", 'TOTAL', pmssSafeRootCleanupHuman(array_sum(array_map('intval', $estimates))));
            if ($security !== []) {
                echo sprintf("Last resort only, oldest first, while root use stays >= %d%% after the above: security_logs %s\n",
                    pmssSafeRootCleanupSecurityLogFloorPct($minPct), pmssSafeRootCleanupHuman(array_sum($security)));
            }
            echo "Run with --apply to reclaim (whitelist-only).\n";
        }
        return 0;
    }

    $freed = pmssSafeRootCleanupApply($candidates, $journalMb);
    // Last tier: security logs go only if root is still at the floor after everything else.
    $securityRemoved = pmssSafeRootCleanupApplySecurityLogs($security, pmssSafeRootCleanupSecurityLogFloorPct($minPct), $rootTot);
    if ($securityRemoved !== []) {
        $freed['security_logs'] = array_sum(array_column($securityRemoved, 0));
    }
    $rootFreeAfter = pmssSafeRootCleanupSpaceBytes(@disk_free_space('/'));
    // An unavailable audit reading follows the same unknown-use fallback as the initial gate.
    $rootUsePctAfter = $rootFreeAfter !== null ? pmssSafeRootCleanupRootUsePct($rootFreeAfter, $rootTot) : 0;
    $entry = [
        'ts' => date('c'),
        'tool' => 'safeRootCleanup',
        'host' => gethostname(),
        'root_use_pct_before' => $rootUsePct,
        'root_use_pct_after' => $rootUsePctAfter,
        'freed_bytes' => $freed,
        'freed_total' => array_sum($freed),
        // Legacy field names count discovered candidates, including refused or failed removals.
        'rotated_files_removed' => count($candidates['rotated_logs']),
        'atop_files_removed' => count($candidates['atop_logs']),
        'log_days' => $logDays,
        'journal_mb' => $journalMb,
    ];
    // Additive audit key, present only when a security log was removed as the last resort.
    if ($securityRemoved !== []) {
        $entry['security_logs_removed'] = $securityRemoved;
    }
    pmssSafeRootCleanupReportApplied($entry, $jsonPath, $quiet);
    return 0;
}
