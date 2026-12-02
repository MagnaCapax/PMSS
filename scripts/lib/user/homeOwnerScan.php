<?php
/**
 * Account-home ownership scan (ADR 0359): finds entries inside account homes whose owner is not the
 * account, setgid files with a foreign group and file capabilities, and reports new, changed and
 * resolved findings. Metadata is read, never file contents; nothing is changed or repaired.
 *
 * @license GPL-3.0-only
 * @author PMSS Team
 */

require_once __DIR__.'/homeOwnerScanWalk.php';
require_once __DIR__.'/homeOwnerScanState.php';
require_once __DIR__.'/homeOwnerScanCost.php';
require_once __DIR__.'/homeOwnerScanHomes.php';

/** Seconds one cron run may spend walking; homes not reached keep their old scan time and go first next run. */
const PMSS_HOME_OWNER_SCAN_BUDGET_SECONDS = 14400;

/** Seconds one home may take before it is left incomplete. */
const PMSS_HOME_OWNER_SCAN_HOME_SECONDS = 3600;

/** Seconds the pre-repair record of one account may take inside a permission repair. */
const PMSS_HOME_OWNER_SCAN_REPAIR_SECONDS = 120;

/** Seconds the pre-repair record waits for the state lock; a stuck holder must never hold up the repair. */
const PMSS_HOME_OWNER_SCAN_REPAIR_LOCK_SECONDS = 10;

/** Production inputs for a scan run: the real /home, clock, account lookup, command capture and pressure reads. */
function pmssHomeOwnerScanIo(array $state, ?string $only = null): array
{
    return ['root' => '/home', 'now' => static function (): int { return time(); }, 'state' => $state,
        'allowed' => pmssHomeOwnerScanRootPaths(), 'account' => 'pmssHomeOwnerScanAccount', 'only' => $only,
        'psi' => 'pmssHomeOwnerScanPsi', 'inodes' => 'pmssHomeOwnerScanInodesUsed', 'sleep' => 'sleep',
        'capture' => static function (string $command, int $timeout): array { return pmssCommandCapture($command, $timeout); }];
}

/** The production inputs plus per-home saving: each home is merged into the saved state when done and diffed against what is saved at that moment. */
function pmssHomeOwnerScanIoCommitting(array $io, string $dir): array
{
    return $io + ['flush' => static function (array $part) use ($dir): bool { return pmssHomeOwnerScanCommit($dir, $part, time()); },
        'saved' => static function (string $name) use ($dir): ?array { return pmssHomeOwnerScanStateRead($dir)['homes'][$name] ?? null; }];
}

/**
 * Scan one home and diff it against what the previous scan knew.
 *
 * @param array<string,mixed> $before previous state entry for this home
 * @return array{result:array,diff:array}
 */
function pmssHomeOwnerScanOne(string $name, string $type, ?array $account, array $before, array $io, int $timeout): array
{
    $result = ['findings' => [], 'complete' => true, 'truncated' => false, 'caps' => 'skipped'];
    // A name with no account, or an account with uid 0, is itself a finding; the first is not walked.
    if ($account === null || $account['root']) {
        $class = $account === null ? 'orphan-home' : 'uid0-account';
        $result['findings'][$class.'|'] = ['class' => $class, 'path' => '', 'uid' => $account === null ? null : 0, 'fingerprint' => $type];
    }
    if ($account !== null) {
        $walk = pmssHomeOwnerScanHome($io['root'].'/'.$name, $account, $io['allowed'], $io['capture'], $timeout, $io['options'] ?? []);
        $walk['findings'] = $result['findings'] + $walk['findings'];
        $result = $walk;
    }
    // Absence proves nothing about a home that was not walked, a walk that was cut, or a pass that did not run:
    // the pre-repair record skips the capability pass, so it must not report file capabilities as gone.
    $trust = $account !== null && $result['complete'] && !$result['truncated'];
    $unlooked = $result['caps'] === 'ok' ? [] : ['filecap'];
    return ['result' => $result, 'diff' => pmssHomeOwnerScanDiff($before['known'] ?? [], $result['findings'], $trust, $io['now'](), $unlooked)];
}

/** Event rows and resolved-history rows for one home's diff. */
function pmssHomeOwnerScanEvents(string $name, array $diff, int $at): array
{
    $events = $resolved = [];
    foreach (['new', 'changed'] as $kind) {
        foreach ($diff[$kind] as $finding) {
            $events[] = ['ts' => gmdate('c', $at), 'event' => 'home_owner_'.$kind, 'home' => $name] + $finding;
        }
    }
    foreach ($diff['resolved'] as $old) {
        $events[] = ['ts' => gmdate('c', $at), 'event' => 'home_owner_resolved', 'home' => $name, 'class' => $old['class'], 'path' => $old['path']];
        $resolved[] = ['account' => $name, 'path_rel' => $old['path'], 'owner_uid' => $old['uid'] ?? null, 'kind' => $old['class'],
            'first_seen' => gmdate('c', (int) $old['first_seen']), 'resolved_at' => $at];
    }
    return [$events, $resolved];
}

/**
 * Scan every home within the time budget, least recently scanned first, and return what to commit.
 * Homes the budget does not reach are left out of the result, so their saved entry keeps its old scan time.
 *
 * @param array $io root, now, state, allowed, account, capture (callables), only (?string), options, home_seconds, budget;
 *              flush (saves one finished home, false when it could not) and saved (what is saved for a home now) when the run commits as it goes
 * @return array{homes:array,resolved:array,events:array,counts:array,caps:string,names:array,full:bool}
 */
function pmssHomeOwnerScanRun(array $io): array
{
    $now = $io['now'];
    $started = $now();
    $found = pmssHomeOwnerScanHomes($io['root']);
    $only = $io['only'] ?? null;
    $homes = $only === null ? $found : array_intersect_key($found, [(string) $only => true]);
    $previous = $io['state']['homes'];
    $names = array_keys($homes);
    usort($names, static function (string $a, string $b) use ($previous): int {
        return ((int) ($previous[$a]['scanned_at'] ?? 0) <=> (int) ($previous[$b]['scanned_at'] ?? 0)) ?: strcmp($a, $b);
    });
    $counts = ['started_at' => $started, 'homes' => count($names), 'scanned' => 0, 'incomplete' => 0, 'deferred' => 0, 'truncated' => 0,
        'new' => 0, 'changed' => 0, 'resolved' => 0, 'first_run' => $previous === [], 'skipped_reason' => null, 'waited_seconds' => 0];
    $out = ['homes' => [], 'resolved' => [], 'events' => [], 'caps' => 'skipped', 'names' => array_keys($found), 'full' => $only === null];
    $limit = array_key_exists('psi_max', $io) ? $io['psi_max'] : PMSS_HOME_OWNER_SCAN_PSI_FULL_AVG60_MAX;
    $deadline = $started + ($io['budget'] ?? PMSS_HOME_OWNER_SCAN_BUDGET_SECONDS);
    $psiStart = $io['psi']();
    $walked = $walkSeconds = 0;
    foreach ($names as $name) {
        $account = $homes[$name] === 'd' ? $io['account']($name) : null;
        $quiet = $account === null || pmssHomeOwnerScanQuiet($io, $limit, $deadline, $counts['waited_seconds']);
        if ($account !== null && (!$quiet || $deadline - $now() < 60)) {
            $counts['deferred']++;
            $counts['skipped_reason'] = $quiet ? 'budget' : 'io-pressure';
            continue;
        }
        // What is saved now, not what was saved when the run began: a pre-repair record may have changed this home since.
        $before = (isset($io['saved']) ? $io['saved']($name) : null) ?? $previous[$name] ?? ['known' => []];
        $walkStart = $now();
        $one = pmssHomeOwnerScanOne($name, $homes[$name], $account, $before, $io,
            (int) min($io['home_seconds'] ?? PMSS_HOME_OWNER_SCAN_HOME_SECONDS, $deadline - $now()));
        $walked += $account !== null ? 1 : 0;
        $walkSeconds += $account !== null ? $now() - $walkStart : 0;
        $counts['scanned']++;
        $counts['incomplete'] += $one['result']['complete'] ? 0 : 1;
        $counts['truncated'] += $one['result']['truncated'] ? 1 : 0;
        foreach (['new', 'changed', 'resolved'] as $kind) {
            $counts[$kind] += count($one['diff'][$kind]);
        }
        if ($one['result']['caps'] !== 'skipped' && $out['caps'] !== 'unavailable') {
            $out['caps'] = $one['result']['caps'];
        }
        [$events, $resolved] = pmssHomeOwnerScanEvents($name, $one['diff'], $now());
        // An incomplete walk keeps the old scan time, so the home's age keeps growing until one finishes.
        $entry = ['scanned_at' => $one['result']['complete'] ? $now() : (int) ($before['scanned_at'] ?? 0),
            'complete' => $one['result']['complete'], 'truncated' => $one['result']['truncated'], 'known' => $one['diff']['known']];
        // A committing run saves each home as soon as it is done; one that could not save it hands it to the final commit.
        if (!isset($io['flush']) || !$io['flush'](['homes' => [$name => $entry], 'resolved' => $resolved, 'events' => $events, 'counts' => [], 'caps' => 'skipped', 'names' => [], 'full' => false])) {
            $out['homes'][$name] = $entry;
            $out['events'] = array_merge($out['events'], $events);
            $out['resolved'] = array_merge($out['resolved'], $resolved);
        }
    }
    $counts['finished_at'] = $now();
    $dirHomes = count(array_filter($homes, static function (string $type): bool { return $type === 'd'; }));
    $out['counts'] = $counts + pmssHomeOwnerScanMetrics($counts, $psiStart, $io['psi'](), $out['full'] ? $io['inodes']() : null, $walked, $dirHomes, $walkSeconds)
        + ['psi_full_avg60_max' => $limit];
    return $out;
}

/**
 * Record one account before the permission repair re-owns what is foreign in it, so the repair cannot
 * erase the evidence. Owner pass only, at the repair's own I/O class, bounded, and never a failure for the repair.
 */
function pmssHomeOwnerScanBeforeRepair(string $user): bool
{
    if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
        return false;
    }
    try {
        $dir = pmssHomeOwnerScanStateDir();
        // No pressure gate: the repair that follows runs regardless, and this pass is bounded by its own limit.
        $io = pmssHomeOwnerScanIo(pmssHomeOwnerScanStateRead($dir), $user) + ['options' => ['caps' => false, 'prefix' => ''], 'psi_max' => null,
            'home_seconds' => PMSS_HOME_OWNER_SCAN_REPAIR_SECONDS, 'budget' => PMSS_HOME_OWNER_SCAN_REPAIR_SECONDS + 60];
        $out = pmssHomeOwnerScanRun($io);
        return $out['homes'] !== [] && pmssHomeOwnerScanCommit($dir, $out, time(), PMSS_HOME_OWNER_SCAN_REPAIR_LOCK_SECONDS);
    } catch (\Throwable $error) {
        return false;
    }
}

/** Deterministic per-host start offset in [0, window): the same host always walks at the same time, hosts spread out. */
function pmssHomeOwnerScanOffsetSeconds(string $host, int $window = 10800): int
{
    return $window > 0 ? (int) (hexdec(hash('crc32b', $host)) % $window) : 0;
}
