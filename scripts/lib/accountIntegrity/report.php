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

require_once __DIR__.'/collection.php';
require_once __DIR__.'/findings.php';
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
    $defaults = [
        'passwd_path' => '/etc/passwd',
        'user_log_dir' => '/var/log/pmss/users',
        'shared_logs' => ['checkLighttpdInstances', 'checkRtorrent', 'checkGui', 'checkRootlessDocker'],
        'shared_log_dir' => '/var/log/pmss',
        'auth_logs' => ['/var/log/auth.log', '/var/log/auth.log.1'],
        'ownership_path' => PMSS_ACCOUNT_INTEGRITY_OWNERSHIP_SUMMARY,
        'file_watch_path' => '/var/lib/pmss/file-watch/summary.json',
        'consistency' => 'pmssUserConsistencyRead',
        'now' => time(),
        'window' => PMSS_ACCOUNT_INTEGRITY_WINDOW_SECONDS,
        'budget' => PMSS_ACCOUNT_INTEGRITY_BUDGET_SECONDS,
        'clock' => static function (): float { return microtime(true); },
    ];
    // Test runs of the command line tool only: every source moves under one directory and no host state is read.
    $root = getenv('PMSS_TEST_MODE') === '1' ? (string) getenv('PMSS_ACCOUNT_INTEGRITY_TEST_ROOT') : '';
    if ($root !== '') {
        $defaults = [
            'passwd_path' => $root.'/passwd', 'user_log_dir' => $root.'/users', 'shared_log_dir' => $root.'/pmss',
            'auth_logs' => [$root.'/auth.log', $root.'/auth.log.1'], 'ownership_path' => $root.'/ownership.json',
            'file_watch_path' => $root.'/file-watch.json',
            'consistency' => static function (): array { return ['passwd_only' => [], 'home_only' => []]; },
        ] + $defaults;
    }

    return $defaults;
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
    $findings = array_fill_keys(['uid0_nonroot', 'low_uid_home', 'passwd_only', 'home_only'], null);
    if (is_string($passwd)) {
        foreach (pmssAccountIntegrityPasswdClassify(pmssAccountIntegrityPasswdParse($passwd)) as $key => $names)
            $findings[$key] = pmssAccountIntegrityFilterNames($names, $rejected, 'invalid-name');
    } else $partial[] = 'passwd';

    try {
        $consistency = $o['consistency']();
        foreach (['passwd_only', 'home_only'] as $key)
            $findings[$key] = pmssAccountIntegrityFilterNames((array) ($consistency[$key] ?? []), $rejected);
    } catch (\Throwable $e) {
        $partial[] = 'consistency';
    }

    $service = pmssAccountIntegrityScanServiceLogs($o, $cutoff, $expired);
    $auth = pmssAccountIntegrityScanAuth($o, $cutoff, $expired);
    $ownership = pmssAccountIntegrityOwnershipScan((string) $o['ownership_path']);
    if ($ownership['found'] && $ownership['value'] === null) $partial[] = 'ownership_scan';
    $fileWatch = pmssAccountIntegrityOwnershipScan((string) $o['file_watch_path']);
    if ($fileWatch['found'] && $fileWatch['value'] === null) $partial[] = 'file_watch';

    return [
        'schema' => 1,
        'generated_at' => $now,
        'window_seconds' => (int) $o['window'],
    ] + $findings + [
        'start_failures' => (object) pmssAccountIntegrityLimitAccounts($service['accounts'], $rejected),
        'failed_su' => (object) pmssAccountIntegrityLimitTargets($auth['targets'], $rejected),
        'ownership_scan' => $ownership['value'],
        'file_watch' => $fileWatch['value'],
        'partial' => array_values(array_unique(array_merge($partial, $service['partial'], $auth['partial']))),
        'rejected_names' => $rejected,
    ];
}
