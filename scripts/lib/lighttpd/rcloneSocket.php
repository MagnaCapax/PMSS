<?php
/** The account's private rclone web UI socket: where it lives and whether rclone listens on it. @license GPL-3.0-only */

/** Fixed socket path inside the account's 0700 rclone directory. */
function pmssLighttpdRcloneSocketPath(string $home): string
{
    return rtrim($home, '/').'/.lighttpd/rclone/rc.sock';
}

/** True when /proc/net/unix lists a listening socket bound to exactly this path. */
function pmssLighttpdRcloneSocketListening(string $socket, ?string $table): bool
{
    if (!is_string($table) || strpos($table, $socket) === false) return false;
    foreach (explode("\n", $table) as $line) {
        if (strpos($line, $socket) === false) continue;
        $fields = preg_split('/\s+/', trim($line));
        // Num, RefCount, Protocol, Flags, Type, St, Inode, Path: SO_ACCEPTCON marks a listening socket.
        if (is_array($fields) && count($fields) === 8 && $fields[7] === $socket
            && ctype_xdigit($fields[3]) && (hexdec($fields[3]) & 0x10000) !== 0) return true;
    }
    return false;
}

/**
 * Return the socket path while the account's rclone listens on it, otherwise null.
 *
 * The socket must be a socket node owned by the account, in a directory only the account can enter, read
 * without following links. The directory admits only the account, so a listener on its socket is the account's.
 */
function pmssLighttpdRcloneSocketLive(string $home, int $uid, array $ops = []): ?string
{
    $socket = pmssLighttpdRcloneSocketPath($home);
    // The path is written between quotes into a lighttpd config line: only plain path characters are accepted.
    if (preg_match('~^/[A-Za-z0-9._/-]+$~D', $socket) !== 1) return null;
    clearstatcache();
    $stat = $ops['lstat'] ?? static function (string $path) {
        return @lstat($path);
    };
    $directory = $stat(dirname($socket));
    $entry = $stat($socket);
    if ($uid < 1 || !is_array($directory) || !is_array($entry)
        || ($directory['mode'] & 0177777) !== 0040700 || $directory['uid'] !== $uid
        || ($entry['mode'] & 0170000) !== 0140000 || $entry['uid'] !== $uid) return null;
    $read = $ops['unixTable'] ?? static function (): ?string {
        $raw = @file_get_contents('/proc/net/unix');
        return is_string($raw) ? $raw : null;
    };
    return pmssLighttpdRcloneSocketListening($socket, $read()) ? $socket : null;
}
