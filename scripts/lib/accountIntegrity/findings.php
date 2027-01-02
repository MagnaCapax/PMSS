<?php
/** Account integrity finding projection, ranking and human rendering. @license GPL-3.0-only */

require_once __DIR__.'/passwd.php';

/** Filter, order (largest total first) and cap a per-account counter map; counts dropped names in $rejected. */
function pmssAccountIntegrityLimitAccounts(array $accounts, int &$rejected): array
{
    return pmssAccountIntegrityLimitFindings($accounts, $rejected, PMSS_ACCOUNT_INTEGRITY_MAX_ACCOUNTS,
        ['restart_failed' => 0, 'rtorrent_missing' => 0, 'uid_unresolved' => 0, 'home_unsafe' => 0]);
}

/** Filter, order (largest first) and cap the FAILED SU target counts. */
function pmssAccountIntegrityLimitTargets(array $targets, int &$rejected): array
{
    return pmssAccountIntegrityLimitFindings($targets, $rejected, PMSS_ACCOUNT_INTEGRITY_MAX_TARGETS);
}

/** Filter before normalization, then rank by count/total and lexical name, preserving keys and counter order. */
function pmssAccountIntegrityLimitFindings(array $findings, int &$rejected, int $limit, ?array $defaults = null): array
{
    $kept = $scores = [];
    foreach ($findings as $name => $counts) {
        if (!pmssAccountIntegrityNameValid((string) $name)) { $rejected++; continue; }
        $kept[$name] = $defaults === null ? $counts : array_replace($defaults, $counts);
        $scores[$name] = $defaults === null ? $counts : array_sum($kept[$name]);
    }
    uksort($kept, static function ($a, $b) use ($scores): int { return ($scores[$b] <=> $scores[$a]) ?: strcmp((string) $a, (string) $b); });
    return array_slice($kept, 0, $limit, true);
}

/** Short human rendering for a run without --json. */
function pmssAccountIntegrityRenderText(array $report): string
{
    $list = static function ($names): string { return $names === null ? 'unreadable' : ($names === [] ? 'none' : implode(', ', $names)); };
    $out = "== Account Integrity (last ".(int) ($report['window_seconds'] / 3600)." h) ==\n";
    foreach (['uid0_nonroot' => 'uid 0 besides root', 'low_uid_home' => 'uid below 1000 with a /home home', 'passwd_only' => 'only in /etc/passwd', 'home_only' => 'only in /home'] as $key => $label) {
        $out .= $label.': '.$list($report[$key]).PHP_EOL;
    }
    $out .= 'accounts with repeated start failures: '.count((array) $report['start_failures']).PHP_EOL;
    $out .= 'targets with failed su: '.count((array) $report['failed_su']).PHP_EOL;
    $out .= 'ownership scan: '.($report['ownership_scan'] === null ? 'none' : 'present').PHP_EOL;
    $out .= 'file watch: '.(($report['file_watch'] ?? null) === null ? 'none' : 'present').PHP_EOL;
    return $out.($report['partial'] === [] ? '' : 'partial: '.implode(', ', $report['partial']).PHP_EOL);
}
