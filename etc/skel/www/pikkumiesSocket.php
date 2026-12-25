<?php
/** Account-side, accept-only socket credentials; never stores the account password. */
const PMSS_PIKKUMIES_SOCKET_LIFETIME = 28800;

/** Store ids in an account-owned 0600 file: lighttpd 1.4.59 mod_magnet cannot hash. */
function pmssPikkumiesSocketMint(string $home, ?int $now = null): string
{
    $now = $now ?? time();
    $directory = $home.'/.lighttpd';
    $path = $directory.'/pikkumies-socket';
    $file = false;
    try {
        // No root writer or linked parents: this helper runs under the customer UID.
        if (realpath($home) !== $home || is_link($directory) || !is_dir($directory)
            || fileowner($directory) !== posix_geteuid()) return '';
        clearstatcache(true, $path);
        $before = @lstat($path);
        if ($before !== false && (($before['mode'] & 0170000) !== 0100000
            || $before['nlink'] !== 1 || $before['uid'] !== posix_geteuid()
            || ($before['mode'] & 0777) !== 0600)) return '';
        $mask = umask(0077);
        try { $file = @fopen($path, $before === false ? 'x+bn' : 'r+bn'); }
        finally { umask($mask); }
        if (!is_resource($file)) return '';
        $stat = fstat($file);
        clearstatcache(true, $path);
        $entry = @lstat($path);
        if (!is_array($stat) || !is_array($entry) || $stat['ino'] !== $entry['ino']
            || $stat['dev'] !== $entry['dev'] || ($stat['mode'] & 0170000) !== 0100000
            || $stat['nlink'] !== 1 || $stat['uid'] !== posix_geteuid()
            || ($stat['mode'] & 0777) !== 0600 || !flock($file, LOCK_EX | LOCK_NB)) return '';
        // Readers need no lock: an interrupted/partial write only falls back to Basic.
        $content = stream_get_contents($file, 1025);
        if (!is_string($content) || strlen($content) > 1024) return '';
        $live = [];
        foreach (explode("\n", $content) as $line) {
            if (preg_match('/^([0-9a-f]{64})=([0-9]{1,10})$/D', $line, $match) !== 1) continue;
            $created = (int) $match[2];
            if ($created <= $now && $now - $created < PMSS_PIKKUMIES_SOCKET_LIFETIME) $live[$match[1]] = $created;
        }
        arsort($live, SORT_NUMERIC);
        $id = bin2hex(random_bytes(32));
        // A new open gets eight hours; the newest eight opens can coexist.
        $live = [$id => $now] + array_slice($live, 0, 7, true);
        $content = '';
        foreach ($live as $storedId => $created) $content .= $storedId.'='.$created."\n";
        if (!rewind($file) || fwrite($file, $content) !== strlen($content)
            || !ftruncate($file, strlen($content)) || !fflush($file)) return '';
        return $id;
    } catch (Throwable $error) {
        return ''; // Randomness, storage and permission failures must preserve Basic login.
    } finally {
        if (is_resource($file)) fclose($file);
    }
}

/** Emit only after persistence succeeds; the browser never receives an unusable id. */
function pmssPikkumiesSocketIssue(string $home, string $user): bool
{
    if (preg_match('/^[a-z][a-z0-9]{0,7}$/D', $user) !== 1) return false;
    $now = time();
    $id = pmssPikkumiesSocketMint($home, $now);
    return $id !== '' && setcookie('pmss_pikkumies_socket', $id, [
        'expires' => $now + PMSS_PIKKUMIES_SOCKET_LIFETIME,
        'path' => '/user-'.$user.'/pikkumies/ws',
        'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
    ]);
}
