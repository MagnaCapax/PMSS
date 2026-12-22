<?php
/**
 * One process-table read per watchdog pass, used only to confirm healthy accounts. @license GPL-3.0-only
 *
 * pgrep walks every process on the host for each question, so per-account probes grow with accounts times
 * processes. A match here is read again from /proc before it counts. An empty result means "ask pgrep", never
 * "not running": no start or signal may be decided from the snapshot alone.
 */

/** @return array{name:string,state:string,euid:int}|null One task's current identity; null when unreadable or malformed. */
function pmssUserWatchdogProcTaskRead(string $procRoot, int $pid): ?array
{
    $status = (string) @file_get_contents($procRoot.'/'.$pid.'/status');
    // The kernel escapes newlines in Name, so a process cannot forge the fields below it.
    if (strpos($status, "\0") !== false
        || preg_match('/\AName:\t([^\n]*)\n(?:[^\n]*\n)*?State:\t(\S)[^\n]*\n(?:[^\n]*\n)*?Uid:\t\d+\t(\d+)\t/', $status, $m) !== 1
        || ($euid = pmssUnsignedDecimalIntParse($m[3])) === null) return null;
    return ['name' => $m[1], 'state' => $m[2], 'euid' => $euid];
}

/** @return array<int,array<int,string>> Process names by effective uid and PID; an unreadable root gives no rows. */
function pmssUserWatchdogSnapshotRead(string $procRoot = '/proc'): array
{
    $snapshot = [];
    foreach (@scandir($procRoot) ?: [] as $entry) {
        $pid = ctype_digit($entry) ? pmssUnsignedDecimalIntParse($entry) : null;
        $task = $pid === null || $pid < 1 ? null : pmssUserWatchdogProcTaskRead($procRoot, $pid);
        if ($task !== null) $snapshot[$task['euid']][$pid] = $task['name'];
    }
    return $snapshot;
}

/**
 * Return the account's matching snapshot tasks as PID => name, each confirmed live, or [] to ask pgrep.
 *
 * One vanished, renamed, zombie or reused PID discards the whole answer, so callers never see a partial set.
 *
 * @param array<int,array<int,string>> $snapshot @return array<int,string>
 */
function pmssUserWatchdogSnapshotTasks(array $snapshot, string $username, string $namePattern, string $procRoot = '/proc'): array
{
    $account = pmssValidateUsername($username) ? pmssUserAccountLookup($username) : null;
    if (!is_array($account)) return [];
    $uid = (int) $account['uid'];
    $tasks = [];
    foreach ($snapshot[$uid] ?? [] as $pid => $name) {
        if (preg_match($namePattern, $name) !== 1) continue;
        $task = pmssUserWatchdogProcTaskRead($procRoot, $pid);
        if ($task === null || $task['euid'] !== $uid || $task['name'] !== $name
            || in_array($task['state'], ['Z', 'X', 'x'], true)) return [];
        $tasks[$pid] = $name;
    }
    return $tasks;
}

/** @param array<int,array<int,string>> $snapshot @return int[] PIDs of pmssUserWatchdogSnapshotTasks(). */
function pmssUserWatchdogSnapshotPids(array $snapshot, string $username, string $namePattern, string $procRoot = '/proc'): array
{
    return array_keys(pmssUserWatchdogSnapshotTasks($snapshot, $username, $namePattern, $procRoot));
}
