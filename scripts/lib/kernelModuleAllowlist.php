<?php
/**
 * Kernel module allowlist: list parsing and the load decision (ADR 0391).
 *
 * Shared by the kernel.modprobe helper (scripts/util/kernelModuleAllowlist.php) and the updater, so the
 * list format has one reader. Plain PHP 7.3, no other PMSS file is loaded: the helper runs as root with
 * the kernel's empty environment, php started with -n (no php.ini, no extensions).
 *
 * @license GPL-3.0-only
 */

/** Modules always allowed when the base list is missing or unsafe, so a lost list cannot stop a boot, a mount or an md assembly. */
const PMSS_KMOD_EMERGENCY_SET = [
    'ext2', 'ext3', 'ext4', 'jbd2', 'mbcache', 'crc16', 'crc32c', 'crc32c_generic', 'crc32c_intel', 'libcrc32c', 'xfs',
    'vfat', 'fat', 'msdos', 'nls_cp437', 'nls_iso8859_1', 'nls_ascii', 'nls_utf8', 'efivarfs', 'loop', 'fuse',
    'md_mod', 'linear', 'multipath', 'raid0', 'raid1', 'raid10', 'raid456', 'raid6_pq', 'xor',
    'async_tx', 'async_xor', 'async_memcpy', 'async_pq', 'async_raid6_recov', 'dm_mod', 'dm_mirror', 'dm_snapshot',
];

/** Write one warning to the kernel log, at most 20 lines a minute for the whole host, and say how many were dropped. */
function pmssKmodLog(string $root, string $message): void
{
    $line = substr((string) preg_replace('/[^\x20-\x7e]/', '?', $message), 0, 300);
    $emit = true;
    $now = time();
    $start = $now;
    $count = $dropped = 0;
    // One state file under /run counts the lines of the current minute; an unreadable state logs every line.
    $fh = @fopen($root.'/run/pmss-kmod-allowlist.state', 'c+');
    // The lock is waited for: it is held for a few file operations on /run, and a helper that skipped the count when the lock
    // was busy would let a burst of parallel requests write past the cap.
    if ($fh !== false && flock($fh, LOCK_EX)) {
        $seen = explode(' ', trim((string) stream_get_contents($fh)));
        if (count($seen) === 3 && $now - (int) $seen[0] < 60) {
            list($start, $count, $dropped) = array_map('intval', $seen);
        } elseif (count($seen) === 3 && (int) $seen[2] > 0) {
            $line = '(the previous minute dropped '.(int) $seen[2].' lines) '.$line;
        }
        if ($count >= 20) { $dropped++; $emit = false; } else { $count++; }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, $start.' '.$count.' '.$dropped);
    }
    // Closing the state file frees the lock before any output, so a slow kernel log or syslog never holds the other helpers.
    if (is_resource($fh)) fclose($fh);
    if ($emit && @file_put_contents($root.'/dev/kmsg', '<4>pmss-kmod-allowlist: '.$line."\n", FILE_APPEND) === false) {
        openlog('pmss-kmod-allowlist', LOG_PID, LOG_DAEMON);
        syslog(LOG_WARNING, $line);
    }
}

/**
 * Refusals that are expected and already enforced by another rule, so that repeating them tells nothing: request name =>
 * the modules whose refusal it is. A request for the name that resolves to anything else is a surprise and is logged every time.
 */
const PMSS_KMOD_EXPECTED_REFUSALS = [
    // Every rootless Docker daemon start opens a NETLINK_XFRM socket and goes on without it; `install xfrm_user /bin/false` refuses it as well.
    'net-pf-16-proto-6' => ['xfrm_user'],
    // Root PHP's HTTPS streams ask for the kernel TLS ULP and carry on in userspace; ADR 0384 turns the name into `off`.
    'tcp-ulp-tls' => ['tls', 'off'],
];

/** Whether a refusal of this request name is the expected one: the name is listed and every refused module is one it is listed for. */
function pmssKmodExpectedRefusal(string $name, array $refused): bool
{
    return isset(PMSS_KMOD_EXPECTED_REFUSALS[$name]) && array_diff($refused, PMSS_KMOD_EXPECTED_REFUSALS[$name]) === [];
}

/**
 * Log an expected refusal the first time since boot and only count the later ones, so a request that every daemon start
 * repeats cannot use up the 20 lines a minute that a refusal nobody expected needs. The counts are one `name count` row each in a
 * state file under /run, which a boot empties. Without a usable state file every refusal is logged, as pmssKmodLog does.
 */
function pmssKmodLogExpected(string $root, string $name, string $message): void
{
    $first = true;
    $fh = @fopen($root.'/run/pmss-kmod-allowlist.expected', 'c+');
    if ($fh !== false && flock($fh, LOCK_EX)) {
        $counts = [];
        foreach (explode("\n", trim((string) stream_get_contents($fh))) as $row) {
            $seen = explode(' ', $row);
            if (count($seen) === 2 && isset(PMSS_KMOD_EXPECTED_REFUSALS[$seen[0]])) $counts[$seen[0]] = (int) $seen[1];
        }
        $first = !isset($counts[$name]);
        $counts[$name] = ($counts[$name] ?? 0) + 1;
        $rows = '';
        foreach ($counts as $key => $number) $rows .= $key.' '.$number."\n";
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, $rows);
    }
    if (is_resource($fh)) fclose($fh);
    if ($first) pmssKmodLog($root, $message.' (expected: logged once per boot, later ones are counted in /run/pmss-kmod-allowlist.expected)');
}

/** Normalise a module name as modprobe does: dash and underscore are one character. */
function pmssKmodNormalize(string $name): string
{
    return str_replace('-', '_', $name);
}

/**
 * Whether a file or directory may widen what the kernel can load: owned by the helper's user, not world writable,
 * and group writable only by the helper's own group (the updater's permission sweep makes every file under
 * /etc/seedbox/config root:root 0664, and group root has no other member).
 */
function pmssKmodTrusted(array $st): bool
{
    return $st['uid'] === (int) @fileowner('/proc/self') && ($st['mode'] & 002) === 0
        && (($st['mode'] & 020) === 0 || $st['gid'] === (int) @filegroup('/proc/self'));
}

/**
 * Read one list file: `name` or `+name` allows, `-name` removes, `#` starts a comment.
 *
 * @return array|null array('allow' => set, 'deny' => set), or null when the file is absent or not safe to trust
 */
function pmssKmodListRead(string $path, array &$warn): ?array
{
    $st = @lstat($path);
    if ($st === false) return null;
    // A regular file in a trusted directory: a link or a swappable directory would let another account steer the list.
    $dir = @lstat(dirname($path));
    if (($st['mode'] & 0170000) !== 0100000 || !pmssKmodTrusted($st) || $dir === false || ($dir['mode'] & 0170000) !== 0040000 || !pmssKmodTrusted($dir)) {
        $warn[] = 'ignored '.$path.': not a regular file owned by root in a directory owned by root, or world writable, or writable by a group other than root';
        return null;
    }
    $text = @file_get_contents($path);
    if (!is_string($text)) { $warn[] = 'ignored '.$path.': unreadable'; return null; }
    $sets = ['allow' => [], 'deny' => []];
    foreach (preg_split('/\r?\n/', $text) as $number => $line) {
        $line = trim(explode('#', $line, 2)[0]);
        if ($line === '') continue;
        if (!preg_match('/^([+-]?)([A-Za-z0-9_-]{1,64})$/D', $line, $m)) { $warn[] = 'skipped line '.($number + 1).' of '.$path.': not a module name'; continue; }
        $sets[$m[1] === '-' ? 'deny' : 'allow'][pmssKmodNormalize($m[2])] = true;
    }
    return $sets;
}

/**
 * Build the effective allowlist: base list (or the emergency set when it is unusable), then the per-server local file.
 *
 * @return array array(set of allowed names, bool base list was usable)
 */
function pmssKmodEffective(string $basePath, string $localPath, array &$warn): array
{
    $base = pmssKmodListRead($basePath, $warn);
    $local = pmssKmodListRead($localPath, $warn) ?: ['allow' => [], 'deny' => []];
    $baseUsable = $base !== null;
    if (!$baseUsable) {
        $warn[] = 'ERROR base allowlist '.$basePath.' missing or unsafe: only the emergency boot set is allowed';
        $base = ['allow' => array_fill_keys(PMSS_KMOD_EMERGENCY_SET, true), 'deny' => []];
    }
    // The per-server file wins over the shipped one: its + lines add after the base removals, its - lines remove last.
    return [array_diff_key(array_diff_key($base['allow'], $base['deny']) + $local['allow'], $local['deny']), $baseUsable];
}

/** Modules compiled into the running kernel: modprobe treats loading one as a no-op, so they never need a list entry. */
function pmssKmodBuiltin(string $root, string $release): array
{
    $set = [];
    foreach ((array) @file($root.'/lib/modules/'.$release.'/modules.builtin', FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('~([^/]+)\.ko(?:\.\w+)?$~', $line, $m)) $set[pmssKmodNormalize($m[1])] = true;
    }
    return $set;
}

/**
 * Resolve a kernel request name to module names the way modprobe would (aliases, config aliases, built-ins).
 *
 * @return array module names; empty when modprobe finds nothing, with the exit code in $rc
 */
function pmssKmodResolve(string $modprobe, string $name, ?int &$rc): array
{
    $out = [];
    @exec(escapeshellarg($modprobe).' -R -- '.escapeshellarg($name).' 2>/dev/null', $out, $rc);
    $names = preg_split('/\s+/', trim(implode(' ', $out)), -1, PREG_SPLIT_NO_EMPTY);
    return $rc === 0 ? array_map('pmssKmodNormalize', $names ?: []) : [];
}

/** Whether this host's modprobe can resolve a request name at all (kmod older than the -R option cannot): the self-check's proof that the helper can work. */
function pmssKmodCanResolve(string $modprobe): bool
{
    foreach (['ext4', 'loop', 'fuse', 'raid1', 'wireguard', 'nf_tables', 'tcp_bbr'] as $probe) {
        if (pmssKmodResolve($modprobe, $probe, $rc) !== []) return true;
    }
    return false;
}
