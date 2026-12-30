<?php
/** Account facts for support diagnostics: states, counts and sizes only.
 * No file or folder name, file content, command line or other account name leaves these functions (ADR 0418).
 * Commands come from PATH and paths from PMSS_AGENT_DIAGNOSTICS_SUPPORT_ROOT so the tests can fixture both.
 * Caller: agentDiagnostics.php --user. @license GPL-3.0-only
 */
declare(strict_types=1);

require_once dirname(__DIR__).'/accountIntegrity/logs.php';
require_once __DIR__.'/accountProcesses.php';

/** Prefix a system path with the test fixture root (empty in production). */
function pmssAgentDiagnosticsSupportPath(string $path): string
{
    $root = getenv('PMSS_AGENT_DIAGNOSTICS_SUPPORT_ROOT');
    return (is_string($root) ? rtrim($root, '/') : '').$path;
}

/** Run one bounded read-only probe and return its trimmed stdout, or null when it failed. */
function pmssAgentDiagnosticsSupportCommand(string $command, int $timeout = 10): ?string
{
    $result = pmssCommandCapture($command, $timeout, false, 'Failed to launch command');
    return (int) ($result['rc'] ?? 1) === 0 ? trim((string) ($result['stdout'] ?? '')) : null;
}

/** Login state of the account: present, shell class, password state, expiry and the suspended marker. */
function pmssAgentDiagnosticsAccountLogin(string $user, ?array $entry): array
{
    $shell = $entry === null ? null : basename((string) $entry['shell']);
    $status = pmssAgentDiagnosticsSupportCommand('passwd -S '.escapeshellarg($user).' 2>/dev/null');
    $letter = $status === null ? '' : (preg_split('/\s+/', $status)[1] ?? '');
    $aging = pmssAgentDiagnosticsSupportCommand('LANG=C chage -l '.escapeshellarg($user).' 2>/dev/null');
    $expired = null;
    if ($aging !== null && preg_match('/^Account expires\s*:\s*(.+)$/m', $aging, $match) === 1) {
        $date = trim($match[1]) === 'never' ? false : strtotime(trim($match[1]).' UTC');
        $expired = trim($match[1]) === 'never' ? false : ($date === false ? null : $date < time());
    }
    return [
        'exists' => $entry !== null,
        'shell' => $shell === null ? null : (in_array($shell, ['bash', 'sh', 'dash', 'rbash', 'nologin', 'false'], true) ? $shell : 'other'),
        'password' => ['P' => 'set', 'L' => 'locked', 'NP' => 'none'][$letter] ?? 'unknown',
        'expired' => $expired,
        'suspended_marker' => $entry === null ? null : is_dir(pmssAgentDiagnosticsSupportPath('/home/'.$user.'/www-disabled')),
    ];
}

/** Home directory state and the fixed panel files; presence only, nothing is opened. */
function pmssAgentDiagnosticsAccountHome(string $user, ?array $entry): array
{
    $home = pmssAgentDiagnosticsSupportPath('/home/'.$user);
    $exists = is_dir($home);
    $owner = $exists ? @fileowner($home) : false;
    $mode = $exists ? @fileperms($home) : false;
    return [
        'exists' => $exists,
        'owner_matches' => $exists && $entry !== null && $owner !== false ? $owner === $entry['uid'] : null,
        'mode' => $mode === false ? null : sprintf('%04o', $mode & 07777),
        'htpasswd_present' => is_file($home.'/.lighttpd/.htpasswd'),
        'nginx_user_config_present' => is_file(pmssAgentDiagnosticsSupportPath('/etc/nginx/users/'.$user)),
    ];
}

/** Count failed SSH and FTP logins for exactly this account over 24 hours; only the counts are kept. */
function pmssAgentDiagnosticsAccountAuthFailures(string $user, int $now): array
{
    $name = preg_quote($user, '/');
    $sources = [
        'ssh' => [['/var/log/auth.log', '/var/log/auth.log.1'], '/sshd(?:\[\d+\])?: Failed \S+ for (?:invalid user )?'.$name.' from /'],
        'ftp' => [['/var/log/proftpd/proftpd.log', '/var/log/proftpd/proftpd.log.1'], '/USER '.$name.'(?: \(Login failed\)|: no such user)/'],
    ];
    $counts = [];
    foreach ($sources as $key => $source) {
        $counts[$key] = null;
        foreach ($source[0] as $file) {
            $read = pmssAccountIntegrityTailRead(pmssAgentDiagnosticsSupportPath($file), PMSS_ACCOUNT_INTEGRITY_AUTH_LOG_TAIL_BYTES);
            if ($read === null) continue;
            $counts[$key] = (int) $counts[$key];
            foreach (explode("\n", $read['text']) as $line) {
                if (preg_match($source[1], $line) !== 1) continue;
                $stamp = preg_match('/^(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}\S*|[A-Z][a-z]{2} +\d{1,2} \d{2}:\d{2}:\d{2})/', $line, $m) === 1
                    ? pmssAccountIntegrityAuthStamp($m[1], $now) : null;
                if ($stamp !== null && $stamp >= $now - PMSS_ACCOUNT_INTEGRITY_WINDOW_SECONDS) $counts[$key]++;
            }
        }
    }
    return $counts;
}

/** Whether a PMSS account transfer naming this account is running. */
function pmssAgentDiagnosticsAccountTransferRunning(string $user): bool
{
    $list = (string) pmssAgentDiagnosticsSupportCommand('pgrep -af '.escapeshellarg('[u]serTransfer\.php').' 2>/dev/null');
    return preg_match('/(?:^|[\s\'"=:\/@])'.preg_quote($user, '/').'(?=$|[\s\'"@:\/])/m', $list) === 1;
}

/** Whether the account's lighttpd config parses, tested as the account; the parser output is discarded. */
function pmssAgentDiagnosticsAccountLighttpdConfig(string $user): string
{
    $home = pmssAgentDiagnosticsSupportPath('/home/'.$user);
    $config = $home.'/.lighttpd.conf';
    if (!is_file($config)) return 'no_config';
    // A tenant config can run include_shell, so it is only ever parsed with the tenant's own rights, and from the
    // tenant's home: from a directory it cannot enter the include fails and a good config reads as broken.
    $inner = 'cd '.escapeshellarg($home).' && timeout --kill-after=2 10 lighttpd -t -f '.escapeshellarg($config).' >/dev/null 2>&1';
    $result = pmssCommandCapture('su -s /bin/bash '.escapeshellarg($user).' -c '.escapeshellarg($inner).' 2>/dev/null', 15);
    $rc = (int) ($result['rc'] ?? 1);
    if ($rc === 0) return 'ok';
    return in_array($rc, [124, 126, 127, 137], true) ? 'unknown' : 'invalid';
}

/** Assemble every account fact for one validated account name. */
function pmssAgentDiagnosticsAccountSupport(string $user): array
{
    $line = pmssAgentDiagnosticsSupportCommand('getent passwd '.escapeshellarg($user).' 2>/dev/null');
    $fields = $line === null ? [] : explode(':', $line);
    $entry = count($fields) === 7 && $fields[0] === $user ? ['uid' => (int) $fields[2], 'shell' => $fields[6]] : null;
    $facts = [
        'login' => pmssAgentDiagnosticsAccountLogin($user, $entry),
        'home' => pmssAgentDiagnosticsAccountHome($user, $entry),
        'auth_failures_24h' => pmssAgentDiagnosticsAccountAuthFailures($user, time()),
        'transfer_running' => pmssAgentDiagnosticsAccountTransferRunning($user),
    ];
    if ($entry === null) return $facts;
    $processes = pmssAgentDiagnosticsAccountProcesses($entry['uid']);
    $facts['processes'] = $processes['programs'] === [] ? new stdClass() : $processes['programs'];
    $facts['rtorrent'] = pmssAgentDiagnosticsAccountRtorrent($user, $processes['dirs']['rtorrent'] ?? []);
    $manager = pmssCommandCapture('systemctl is-active '.escapeshellarg('user@'.$entry['uid'].'.service').' 2>/dev/null', 10);
    $facts['lighttpd_config'] = pmssAgentDiagnosticsAccountLighttpdConfig($user);
    $facts['user_manager'] = in_array(trim((string) $manager['stdout']), ['active', 'inactive', 'failed', 'activating'], true)
        ? trim((string) $manager['stdout']) : 'unknown';
    $code = pmssAgentDiagnosticsSupportCommand('curl -sS -m 10 -o /dev/null -w "%{http_code} %{time_total}" '
        .escapeshellarg('http://localhost/user-'.$user.'/rutorrent/').' 2>/dev/null', 15);
    $facts['rutorrent_http'] = $code !== null && preg_match('/^(\d{3}) (\d+(?:\.\d+)?)$/', $code, $m) === 1 && $m[1] !== '000'
        ? ['code' => (int) $m[1], 'seconds' => (float) $m[2]] : ['code' => null, 'seconds' => null];
    return $facts;
}
