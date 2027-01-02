<?php
/** Lock-scoped account file-watch collection and publication (ADR 0422). @license GPL-3.0-only */

require_once __DIR__.'/homeOwnerScanState.php';
require_once __DIR__.'/../lighttpd/userFileWrite.php';
require_once __DIR__.'/accountFileWatchRows.php';

/** State and pin locations; callers hold the state lock through publication and map cleanup. */
function pmssAccountFileWatchDir(): string { return rtrim(pmssStateDir(), '/').'/file-watch'; }
/** Pinned maps and programs of this collector. */
function pmssAccountFileWatchPin(): string { return pmssResolvePathFromEnv('PMSS_FILE_WATCH_PIN', '/sys/fs/bpf/pmss-file-watch'); }

/** Quote every argument and bound every child, including all bpftool invocations. */
function pmssAccountFileWatchCommand(array $argv): array
{
    return pmssCommandCapture(implode(' ', array_map('escapeshellarg', $argv)), 10);
}

/** A failed command or a JSON object is never an empty map. */
function pmssAccountFileWatchDump(string $path): ?array
{
    $out = pmssAccountFileWatchCommand(['bpftool', 'map', 'dump', 'pinned', $path, '-j']);
    return $out['rc'] === 0 && is_array(json_decode($out['stdout'])) ? json_decode($out['stdout'], true) : null;
}

/** Publish a compact root-only summary before acknowledging any map rows. */
function pmssAccountFileWatchPublish(string $dir, array $before, array $summary, float $started, int $new = 0): bool
{
    $summary['pass_ms'] = (int) round((microtime(true) - $started) * 1000);
    $summary['rows'] = array_slice($summary['rows'], 0, 100);
    // The report reader has a 32 KiB bound, including unusually long account names.
    do {
        $json = pmssJsonEncodeSafe($summary, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) return false;
        if (strlen($json) + 1 <= 32768) break;
        if ($summary['rows'] === []) return false;
        array_pop($summary['rows']);
    } while (true);
    $test = getenv('PMSS_TEST_MODE') === '1';
    $owner = $test ? (string) (posix_getpwuid(posix_geteuid())['name'] ?? '') : 'root';
    $group = $test ? (string) (posix_getgrgid(posix_getegid())['name'] ?? '') : 'root';
    if (!pmssWriteManagedFile($dir.'/summary.json', $json."\n", $owner, $group, 0600)) return false;
    if ($new > 0 || ($before['status'] ?? null) !== $summary['status']) {
        $kinds = array_count_values(array_column($summary['rows'], 'kind'));
        echo 'file-watch status='.$summary['status'].' new='.$new.' rows='.$summary['rows_total']
            .' crossing='.($kinds['crossing'] ?? 0).' home-owner='.($kinds['home-owner'] ?? 0)."\n";
    }
    return true;
}

/** Run one pass under the caller's lock; unavailable results preserve saved rows and never drain maps. */
function pmssAccountFileWatchPass(): bool
{
    $started = microtime(true);
    $dir = pmssAccountFileWatchDir();
    if (!pmssEnsureSafeDir($dir, 0700)) return false;
    $before = pmssJsonFileReadAssoc($dir.'/summary.json', true) ?? [];
    $rows = pmssAccountFileWatchSaved($before);
    $bpf = __DIR__.'/../update/systemPrep/bpf';
    $hash = strtok(trim((string) @file_get_contents($bpf.'/account_file_watch.bpf.o.sha256')), " \t\r\n");
    $summary = ['schema' => 1, 'status' => 'unavailable', 'reason' => null, 'checked_epoch' => time(), 'object' => $hash ?: '',
        'pass_ms' => 0, 'not_stored' => 0, 'too_deep' => 0, 'own_seen' => 0,
        'rows_total' => max(count($rows), (int) ($before['rows_total'] ?? 0)), 'rows' => $rows];
    $pin = pmssAccountFileWatchPin();
    $fail = static function (string $reason) use ($dir, $before, $summary, $started): bool {
        $summary['reason'] = $reason;
        pmssAccountFileWatchPublish($dir, $before, $summary, $started);
        return false;
    };
    if (!pmssPathAbsoluteStringIsSafe($pin, ['allowWhitespace' => false])) return $fail('load-failed');
    if (!file_exists($pin.'/pairs') || ($before['object'] ?? null) !== $hash) {
        pmssAccountFileWatchCommand(['sh', $bpf.'/socket-privacy-load.sh', 'account_file_watch', $pin]);
        clearstatcache();
    }
    if (!file_exists($pin.'/pairs') || !is_string($hash) || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) return $fail('load-failed');
    $home = @stat(pmssResolvePathFromEnv('PMSS_HOME_DIR', '/home'));
    if (!is_array($home)) return $fail('home-unreadable');
    $bytes = unpack('C*', pack('V4', $home['ino'] & 0xffffffff, ($home['ino'] >> 32) & 0xffffffff, pmssAccountFileWatchDevice($home['dev']), 0));
    $value = array_map(static function (int $byte): string { return sprintf('0x%02x', $byte); }, array_values($bytes));
    $out = pmssAccountFileWatchCommand(array_merge(['bpftool', 'map', 'update', 'pinned', $pin.'/home_root', 'key', '0', '0', '0', '0', 'value'], $value));
    if ($out['rc'] !== 0) return $fail('home-unreadable');
    if (@file_get_contents($pin.'/file_held_seen') === false) return $fail('read-failed');
    $pairs = pmssAccountFileWatchDump($pin.'/pairs');
    $counters = pmssAccountFileWatchDump($pin.'/counters');
    $uptime = @file_get_contents(pmssResolvePathFromEnv('PMSS_FILE_WATCH_UPTIME_PATH', '/proc/uptime'));
    if ($pairs === null || $counters === null || count($counters) !== 3 || !is_string($uptime)
        || preg_match('/^([0-9]+(?:\.[0-9]+)?)\s/', $uptime, $match) !== 1) return $fail('read-failed');
    $boot = microtime(true) - (float) $match[1];
    $counts = [];
    foreach ($counters as $entry) {
        $formatted = is_array($entry) ? ($entry['formatted'] ?? null) : null;
        if (!is_array($formatted) || !is_int($formatted['key'] ?? null) || !in_array($formatted['key'], [0, 1, 2], true)
            || !is_int($formatted['value'] ?? null) || $formatted['value'] < 0) return $fail('read-failed');
        $counts[$formatted['key']] = $formatted['value'];
    }
    if (count($counts) !== 3) return $fail('read-failed');
    $subuids = @file(pmssResolvePathFromEnv('PMSS_SUBUID_PATH', '/etc/subuid'), FILE_IGNORE_NEW_LINES) ?: [];
    $incoming = [];
    foreach ($pairs as $entry) {
        $row = is_array($entry) ? pmssAccountFileWatchRow($entry, $subuids, $boot) : null;
        if ($row === null) return $fail('read-failed');
        if ($row !== []) $incoming[] = $row;
    }
    $new = 0;
    $summary['rows'] = pmssAccountFileWatchMerge($rows, $incoming, $new);
    $summary['rows_total'] = count($summary['rows']);
    $summary['status'] = 'on';
    [$summary['not_stored'], $summary['too_deep'], $summary['own_seen']] = [$counts[0], $counts[1], $counts[2]];
    if (!pmssAccountFileWatchPublish($dir, $before, $summary, $started, $new)) return false;
    return pmssAccountFileWatchClear($dir, $pin, $pairs);
}

/** Delete the published rows in one bpftool run: a full table takes 0.1 s this way and 13 s with one process a row. */
function pmssAccountFileWatchClear(string $dir, string $pin, array $pairs): bool
{
    if ($pairs === []) return true;
    $lines = '';
    foreach ($pairs as $entry) $lines .= 'map delete pinned '.$pin.'/pairs key '.implode(' ', $entry['key'])."\n";
    $path = $dir.'/delete.batch';
    $done = pmssAtomicWriteFile($path, $lines, 0600) && pmssAccountFileWatchCommand(['bpftool', 'batch', 'file', $path])['rc'] === 0;
    @unlink($path);
    return $done;
}

/** Remove the pinned program and publish off while retaining the last rows; the caller holds the lock. */
function pmssAccountFileWatchStop(): bool
{
    $started = microtime(true);
    $dir = pmssAccountFileWatchDir();
    $pin = pmssAccountFileWatchPin();
    if (!pmssEnsureSafeDir($dir, 0700) || !pmssPathAbsoluteStringIsSafe($pin)) return false;
    $out = pmssAccountFileWatchCommand(['rm', '-rf', '--', $pin]);
    if ($out['rc'] !== 0) return false;
    $before = pmssJsonFileReadAssoc($dir.'/summary.json', true) ?? [];
    $rows = pmssAccountFileWatchSaved($before);
    $summary = ['schema' => 1, 'status' => 'off', 'reason' => null, 'checked_epoch' => time(), 'object' => $before['object'] ?? '',
        'pass_ms' => 0, 'not_stored' => $before['not_stored'] ?? 0, 'too_deep' => $before['too_deep'] ?? 0,
        'own_seen' => $before['own_seen'] ?? 0, 'rows_total' => max(count($rows), (int) ($before['rows_total'] ?? 0)), 'rows' => $rows];
    return pmssAccountFileWatchPublish($dir, $before, $summary, $started);
}
