<?php
/** Account file-watch identity resolution and bounded row merging (ADR 0422). @license GPL-3.0-only */

require_once __DIR__.'/../agentDiagnostics/accountProcesses.php';

/** Convert the userspace device encoding to the kernel's 12-bit major / 20-bit minor encoding. */
function pmssAccountFileWatchDevice(int $dev): int
{
    $major = (($dev >> 8) & 0xfff) | (($dev >> 32) & ~0xfff);
    $minor = ($dev & 0xff) | (($dev >> 12) & ~0xff);
    return (($major << 20) | $minor) & 0xffffffff;
}

/** Resolve current account names, including numeric account identifiers in subuid. */
function pmssAccountFileWatchIdentity(int $uid, array $subuids): array
{
    $account = false;
    if ($uid >= 1000 && $uid <= 65533) $account = posix_getpwuid($uid);
    if ($uid >= 65536) {
        foreach ($subuids as $line) {
            $parts = explode(':', trim($line));
            if (count($parts) !== 3 || !ctype_digit($parts[1]) || !ctype_digit($parts[2])) continue;
            if ($uid < (int) $parts[1] || $uid - (int) $parts[1] >= (int) $parts[2]) continue;
            $account = ctype_digit($parts[0]) ? posix_getpwuid((int) $parts[0]) : posix_getpwnam($parts[0]);
            break;
        }
    }
    return is_array($account) ? ['uid' => (int) $account['uid'], 'name' => $account['name'], 'dir' => $account['dir']]
        : ['uid' => $uid, 'name' => '#'.$uid, 'dir' => null];
}

/** Only fixed program labels leave the collector; process-selected bytes remain local to this function. */
function pmssAccountFileWatchProgram(array $words): string
{
    $raw = explode("\0", pack('V4', ...$words), 2)[0];
    if (preg_match('/^[\x20-\x7e]*$/D', $raw) !== 1) return 'other';
    foreach (PMSS_AGENT_DIAGNOSTICS_PROGRAMS as $label => $pattern) {
        if (preg_match($pattern, $raw) === 1) return $label;
    }
    return 'other';
}

/** Decode one formatted pair; malformed entries invalidate the pass before any map row is removed. */
function pmssAccountFileWatchRow(array $entry, array $subuids, float $boot): ?array
{
    $key = $entry['formatted']['key'] ?? null;
    $value = $entry['formatted']['value'] ?? null;
    if (!is_array($key) || !is_array($value) || !is_array($entry['key'] ?? null) || count($entry['key']) !== 24) return null;
    foreach ($entry['key'] as $byte) {
        if (!is_string($byte) || preg_match('/^0x[0-9a-f]{2}$/i', $byte) !== 1) return null;
    }
    foreach (['account', 'home_uid', 'seen'] as $field) {
        if (!is_int($key[$field] ?? null) || $key[$field] < 0 || $key[$field] > 0xffffffff) return null;
    }
    if (!is_int($key['home_ino'] ?? null) || $key['home_ino'] <= 0) return null;
    foreach (['count', 'first_ns', 'last_ns', 'pid'] as $field) {
        if (!is_int($value[$field] ?? null) || $value[$field] < 0) return null;
    }
    if (!in_array($key['seen'], [1, 2], true) || !is_array($value['comm'] ?? null) || array_keys($value['comm']) !== [0, 1, 2, 3]) return null;
    foreach ($value['comm'] as $word) {
        if (!is_int($word) || $word < 0 || $word > 0xffffffff) return null;
    }
    $account = pmssAccountFileWatchIdentity($key['account'], $subuids);
    $home = pmssAccountFileWatchIdentity($key['home_uid'], $subuids);
    if ($account['uid'] === $key['home_uid']) return [];
    // The folder's identity decides, not its present owner: a repair before this pass must not turn own use into a crossing.
    $stat = $account['dir'] === null ? false : @lstat($account['dir']);
    return ['account' => $account['name'], 'account_uid' => $account['uid'], 'home' => $home['name'], 'home_uid' => $key['home_uid'],
        'how' => $key['seen'] === 1 ? 'open' : 'held', 'kind' => is_array($stat) && $stat['ino'] === $key['home_ino'] ? 'home-owner' : 'crossing',
        'count' => $value['count'], 'first_epoch' => (int) ($boot + $value['first_ns'] / 1e9),
        'last_epoch' => (int) ($boot + $value['last_ns'] / 1e9), 'pid' => $value['pid'], 'program' => pmssAccountFileWatchProgram($value['comm'])];
}

/** Saved rows must have the complete schema; a damaged summary is treated as a first pass. */
function pmssAccountFileWatchSaved(array $summary): array
{
    if (($summary['schema'] ?? null) !== 1 || !is_array($summary['rows'] ?? null)) return [];
    foreach ($summary['rows'] as $row) {
        if (!is_array($row) || count($row) !== 11) return [];
        foreach (['account', 'home', 'how', 'kind', 'program'] as $field) {
            if (!is_string($row[$field] ?? null)) return [];
        }
        foreach (['account_uid', 'home_uid', 'count', 'first_epoch', 'last_epoch', 'pid'] as $field) {
            if (!is_int($row[$field] ?? null) || $row[$field] < 0) return [];
        }
        if (!in_array($row['how'], ['open', 'held'], true) || !in_array($row['kind'], ['home-owner', 'crossing'], true)
            || ($row['program'] !== 'other' && !array_key_exists($row['program'], PMSS_AGENT_DIAGNOSTICS_PROGRAMS))) return [];
    }
    return $summary['rows'];
}

/** Merge by names, how and kind (a crossing never folds into a home-owner row), retaining the newest process fields and the earliest first time. */
function pmssAccountFileWatchMerge(array $saved, array $incoming, int &$new): array
{
    $rows = [];
    $new = 0;
    foreach ([$saved, $incoming] as $index => $group) {
        foreach ($group as $row) {
            $key = implode("\0", [$row['account'], $row['home'], $row['how'], $row['kind']]);
            if (!isset($rows[$key])) {
                $rows[$key] = $row;
                if ($index === 1) $new++;
                continue;
            }
            $old = $rows[$key];
            $rows[$key] = ($row['last_epoch'] >= $old['last_epoch'] ? $row : $old);
            $rows[$key]['count'] = $old['count'] + $row['count'];
            $rows[$key]['first_epoch'] = min($old['first_epoch'], $row['first_epoch']);
        }
    }
    $rows = array_values($rows);
    usort($rows, static function (array $a, array $b): int { return $b['last_epoch'] <=> $a['last_epoch']; });
    return $rows;
}
