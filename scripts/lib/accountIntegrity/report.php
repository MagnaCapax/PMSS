<?php
/**
 * Account integrity report: the read-only account findings an agent or a fleet check needs, in one bounded JSON document.
 *
 * Sources: /etc/passwd (never /etc/shadow), the user database / home / passwd comparison of util/checkUsers.php, the
 * per-account service logs, auth.log and the optional home ownership scan summary. See ADR 0356.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/passwd.php';
require_once __DIR__.'/logs.php';
require_once __DIR__.'/../user/consistency.php';

/** The single path of the optional home ownership scan summary. */
const PMSS_ACCOUNT_INTEGRITY_OWNERSHIP_SUMMARY = '/var/lib/pmss/ownership-scan/summary.json';
const PMSS_ACCOUNT_INTEGRITY_OWNERSHIP_MAX_BYTES = 32768;
const PMSS_ACCOUNT_INTEGRITY_BUDGET_SECONDS = 25.0;
const PMSS_ACCOUNT_INTEGRITY_MAX_ACCOUNTS = 200;
const PMSS_ACCOUNT_INTEGRITY_MAX_TARGETS = 50;

/** Real paths and limits; a caller (a test) replaces any of them. */
function pmssAccountIntegrityDefaults(): array
{
    return [
        'passwd_path' => '/etc/passwd',
        'user_log_dir' => '/var/log/pmss/users',
        'shared_logs' => ['checkLighttpdInstances', 'checkRtorrent', 'checkGui', 'checkRootlessDocker'],
        'shared_log_dir' => '/var/log/pmss',
        'auth_logs' => ['/var/log/auth.log', '/var/log/auth.log.1'],
        'ownership_path' => PMSS_ACCOUNT_INTEGRITY_OWNERSHIP_SUMMARY,
        'consistency' => 'pmssUserConsistencyRead',
        'now' => time(),
        'window' => PMSS_ACCOUNT_INTEGRITY_WINDOW_SECONDS,
        'budget' => PMSS_ACCOUNT_INTEGRITY_BUDGET_SECONDS,
        'clock' => static function (): float { return microtime(true); },
    ];
}

/** Add $n to one counter of an account in a map. */
function pmssAccountIntegrityBump(array &$map, string $name, string $key, int $n): void
{
    if ($n > 0) $map[$name][$key] = ($map[$name][$key] ?? 0) + $n;
}

/**
 * Per-account start-failure counts from the per-user logs and the shared service logs.
 *
 * @return array{accounts:array<string,array<string,int>>,partial:array<int,string>}
 */
function pmssAccountIntegrityScanServiceLogs(array $o, int $cutoff, callable $expired): array
{
    $accounts = [];
    $partial = [];
    $files = is_dir($o['user_log_dir']) ? (glob($o['user_log_dir'].'/*.log') ?: []) : [];
    if ($files === []) $partial[] = 'users-logs';
    foreach ($files as $file) {
        if ($expired()) return ['accounts' => $accounts, 'partial' => array_merge($partial, ['users-logs', 'shared-logs', 'time-budget'])];
        if ((int) @filemtime($file) < $cutoff) continue;   // not written inside the window: nothing to count, nothing to read
        $read = pmssAccountIntegrityTailRead($file, PMSS_ACCOUNT_INTEGRITY_USER_LOG_TAIL_BYTES);
        if ($read === null) continue;
        $first = $read['truncated'] ? pmssAccountIntegrityFirstStamp($read['text']) : null;
        if ($first !== null && $first > $cutoff) $partial[] = 'users-logs';
        $account = basename($file, '.log');
        foreach (pmssAccountIntegrityUserLogCounts($account, $read['text'], $cutoff) as $key => $n) {
            pmssAccountIntegrityBump($accounts, $account, $key, $n);
        }
    }
    $seen = 0;
    foreach ($o['shared_logs'] as $name) {
        if ($expired()) return ['accounts' => $accounts, 'partial' => array_merge($partial, ['shared-logs', 'time-budget'])];
        $read = pmssAccountIntegrityTailRead($o['shared_log_dir'].'/'.$name.'.log', PMSS_ACCOUNT_INTEGRITY_SHARED_LOG_TAIL_BYTES);
        if ($read === null) continue;
        $seen++;
        foreach (pmssAccountIntegritySharedLogCounts($read['text'], $cutoff, $read['mtime'] >= $cutoff) as $account => $counts) {
            foreach ($counts as $key => $n) pmssAccountIntegrityBump($accounts, (string) $account, $key, $n);
        }
    }
    if ($seen === 0) $partial[] = 'shared-logs';
    return ['accounts' => $accounts, 'partial' => array_values(array_unique($partial))];
}

/**
 * FAILED SU counts per target from auth.log and its newest plain rotation.
 *
 * @return array{targets:array<string,int>,partial:array<int,string>}
 */
function pmssAccountIntegrityScanAuth(array $o, int $cutoff, callable $expired): array
{
    $targets = [];
    $partial = [];
    foreach (array_values($o['auth_logs']) as $i => $file) {
        if ($expired()) return ['targets' => $targets, 'partial' => ['auth.log', 'time-budget']];
        if (substr($file, -3) === '.gz') continue;   // compressed rotations are not read
        $read = pmssAccountIntegrityTailRead($file, PMSS_ACCOUNT_INTEGRITY_AUTH_LOG_TAIL_BYTES);
        if ($read === null) {
            if ($i === 0) $partial[] = 'auth.log';   // the live log must be readable; a missing rotation is normal
            continue;
        }
        foreach (pmssAccountIntegrityAuthFailures($read['text'], $cutoff, (int) $o['now']) as $target => $n) {
            $targets[(string) $target] = ($targets[(string) $target] ?? 0) + $n;
        }
        $first = $read['truncated'] ? pmssAccountIntegrityAuthFirstStamp($read['text'], (int) $o['now']) : null;
        if ($first !== null && $first > $cutoff) $partial[] = 'auth.log';
    }
    return ['targets' => $targets, 'partial' => array_values(array_unique($partial))];
}

/**
 * The optional ownership scan summary: null when absent, else its mtime and the decoded content (bounded).
 *
 * @return array{found:bool,value:?array}
 */
function pmssAccountIntegrityOwnershipScan(string $path): array
{
    if (is_link($path) || !is_file($path)) return ['found' => false, 'value' => null];
    $read = pmssAccountIntegrityTailRead($path, PMSS_ACCOUNT_INTEGRITY_OWNERSHIP_MAX_BYTES + 1);
    if ($read === null) return ['found' => true, 'value' => null];
    $decoded = $read['truncated'] || strlen($read['text']) > PMSS_ACCOUNT_INTEGRITY_OWNERSHIP_MAX_BYTES ? false : json_decode($read['text'], true);
    $summary = $read['truncated'] || strlen($read['text']) > PMSS_ACCOUNT_INTEGRITY_OWNERSHIP_MAX_BYTES
        ? ['error' => 'too_large'] : (is_array($decoded) ? $decoded : ['error' => 'not_json']);
    return ['found' => true, 'value' => ['mtime' => $read['mtime'], 'summary' => $summary]];
}

/** Filter, order (largest total first) and cap a per-account counter map; counts dropped names in $rejected. */
function pmssAccountIntegrityLimitAccounts(array $accounts, int &$rejected): array
{
    $zero = ['restart_failed' => 0, 'rtorrent_missing' => 0, 'uid_unresolved' => 0, 'home_unsafe' => 0];
    $kept = [];
    foreach ($accounts as $name => $counts) {
        if (!pmssAccountIntegrityNameValid((string) $name)) { $rejected++; continue; }
        $kept[(string) $name] = array_replace($zero, $counts);
    }
    uksort($kept, static function ($a, $b) use ($kept): int {
        return (array_sum($kept[$b]) <=> array_sum($kept[$a])) ?: strcmp((string) $a, (string) $b);
    });
    return array_slice($kept, 0, PMSS_ACCOUNT_INTEGRITY_MAX_ACCOUNTS, true);
}

/** Filter, order (largest first) and cap the FAILED SU target counts. */
function pmssAccountIntegrityLimitTargets(array $targets, int &$rejected): array
{
    $kept = [];
    foreach ($targets as $name => $n) {
        if (pmssAccountIntegrityNameValid((string) $name)) $kept[(string) $name] = $n; else $rejected++;
    }
    uksort($kept, static function ($a, $b) use ($kept): int { return ($kept[$b] <=> $kept[$a]) ?: strcmp((string) $a, (string) $b); });
    return array_slice($kept, 0, PMSS_ACCOUNT_INTEGRITY_MAX_TARGETS, true);
}

/**
 * Build the report. Contract (schema 1) is in docs/contracts.md; a source that cannot be read gives null or is named in "partial".
 *
 * @param array<string,mixed> $options overrides of pmssAccountIntegrityDefaults()
 */
function pmssAccountIntegrityReport(array $options = []): array
{
    $o = array_replace(pmssAccountIntegrityDefaults(), $options);
    $now = (int) $o['now'];
    $cutoff = $now - (int) $o['window'];
    $deadline = $o['clock']() + (float) $o['budget'];
    $expired = static function () use ($o, $deadline): bool { return $o['clock']() > $deadline; };
    $rejected = 0;
    $partial = [];

    $passwd = is_file($o['passwd_path']) ? @file_get_contents($o['passwd_path'], false, null, 0, 4194304) : false;
    $uid0 = $low = null;
    if (is_string($passwd)) {
        $classes = pmssAccountIntegrityPasswdClassify(pmssAccountIntegrityPasswdParse($passwd));
        $uid0 = pmssAccountIntegrityFilterNames($classes['uid0_nonroot'], $rejected, 'invalid-name');
        $low = pmssAccountIntegrityFilterNames($classes['low_uid_home'], $rejected, 'invalid-name');
    } else {
        $partial[] = 'passwd';
    }

    $passwdOnly = $homeOnly = null;
    try {
        $consistency = $o['consistency']();
        $passwdOnly = pmssAccountIntegrityFilterNames((array) ($consistency['passwd_only'] ?? []), $rejected);
        $homeOnly = pmssAccountIntegrityFilterNames((array) ($consistency['home_only'] ?? []), $rejected);
    } catch (\Throwable $e) {
        $partial[] = 'consistency';
    }

    $service = pmssAccountIntegrityScanServiceLogs($o, $cutoff, $expired);
    $auth = pmssAccountIntegrityScanAuth($o, $cutoff, $expired);
    $ownership = pmssAccountIntegrityOwnershipScan((string) $o['ownership_path']);
    if ($ownership['found'] && $ownership['value'] === null) $partial[] = 'ownership_scan';

    return [
        'schema' => 1,
        'generated_at' => $now,
        'window_seconds' => (int) $o['window'],
        'uid0_nonroot' => $uid0,
        'low_uid_home' => $low,
        'passwd_only' => $passwdOnly,
        'home_only' => $homeOnly,
        'start_failures' => (object) pmssAccountIntegrityLimitAccounts($service['accounts'], $rejected),
        'failed_su' => (object) pmssAccountIntegrityLimitTargets($auth['targets'], $rejected),
        'ownership_scan' => $ownership['value'],
        'partial' => array_values(array_unique(array_merge($partial, $service['partial'], $auth['partial']))),
        'rejected_names' => $rejected,
    ];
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
    return $out.($report['partial'] === [] ? '' : 'partial: '.implode(', ', $report['partial']).PHP_EOL);
}
