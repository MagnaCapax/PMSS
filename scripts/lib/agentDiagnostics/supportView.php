<?php
/** Server facts for support diagnostics, and the names-free --support view (ADR 0418).
 * --support is what a support investigation of ONE account may see: states, sizes, counts, versions and PMSS
 * facts, never a file or folder name, file content, command line or another account's name.
 * @license GPL-3.0-only
 */
declare(strict_types=1);

require_once __DIR__.'/accountSupport.php';

/** Count the listening, mount, unit, transfer and VPN states that the common support cases need. */
function pmssAgentDiagnosticsHostSupport(): array
{
    $mount = null;
    foreach (explode("\n", (string) @file_get_contents(pmssAgentDiagnosticsSupportPath('/proc/mounts'))) as $line) {
        $fields = explode(' ', $line);
        if (($fields[1] ?? '') === '/home') $mount = explode(',', $fields[3] ?? '');
    }
    $sockets = pmssAgentDiagnosticsSupportCommand('ss -ltnH 2>/dev/null');
    $listening = null;
    if ($sockets !== null) {
        foreach (['ftp' => 21, 'ssh' => 22, 'http' => 80, 'https' => 443] as $name => $port) {
            $listening[$name] = preg_match('/^\S+\s+\d+\s+\d+\s+\S*:'.$port.'\s/m', $sockets."\n") === 1;
        }
    }
    $failed = pmssAgentDiagnosticsSupportCommand('systemctl --failed --no-legend --plain 2>/dev/null');
    $running = function (string $pattern): int {
        $result = pmssCommandCapture('pgrep -cf '.escapeshellarg($pattern).' 2>/dev/null', 10);
        return (int) trim((string) $result['stdout']);
    };
    $unit = function (string $name): string {
        $state = trim((string) pmssCommandCapture('systemctl is-active '.escapeshellarg($name).' 2>/dev/null', 10)['stdout']);
        return in_array($state, ['active', 'inactive', 'failed', 'activating'], true) ? $state : 'unknown';
    };
    // Only the exit status is kept: nginx names files and accounts in its messages.
    $nginx = (int) (pmssCommandCapture('nginx -t >/dev/null 2>&1', 15)['rc'] ?? 1);
    return [
        'home_mounted' => $mount !== null,
        'home_read_only' => $mount === null ? null : in_array('ro', $mount, true),
        'listening' => $listening,
        'nginx_config_ok' => $nginx === 127 || $nginx === 124 ? null : $nginx === 0,
        'failed_units' => $failed === null ? null : count(pmssNonEmptyStrings(pmssTextLines($failed))),
        'reboot_required' => is_file(pmssAgentDiagnosticsSupportPath('/var/run/reboot-required')),
        'transfers_running' => $running('[u]serTransfer\.php'),
        'update_running' => $running('[u]pdate(-step2)?\.php') > 0,
        'vpn' => ['wireguard' => $unit('wg-quick@wg0'), 'openvpn' => $unit('openvpn@openvpn')],
    ];
}

/** Keep the probes that cannot name anyone else; drop the ones that exist to list names, files or command lines. */
function pmssAgentDiagnosticsSupportSpecs(array $specs): array
{
    unset($specs['motd'], $specs['storage']['fstab'], $specs['users']['consistency'], $specs['users']['integrity'],
        $specs['user_processes'], $specs['user_disk'], $specs['user_identity']);
    $mounts = '/ /home /var /tmp /boot';
    $specs['storage']['df']['command'] = 'df -hP '.$mounts.' 2>/dev/null | awk \'!seen[$0]++\'';
    $specs['storage']['df_inodes']['command'] = 'df -iP '.$mounts.' 2>/dev/null | awk \'!seen[$0]++\'';
    return $specs;
}

/** A failed probe keeps its error label and code: its raw output may name accounts or files. */
function pmssAgentDiagnosticsSupportDropOutput(array $value): array
{
    if (isset($value['error'])) unset($value['stderr'], $value['stdout']);
    foreach ($value as $key => $child) {
        if (is_array($child)) $value[$key] = pmssAgentDiagnosticsSupportDropOutput($child);
    }
    return $value;
}

/** Reduce the collected sections to the account asked about: other accounts become counts, never names. */
function pmssAgentDiagnosticsSupportProject(array $sections, string $user): array
{
    $own = function ($rows) use ($user): array {
        return array_values(array_filter(is_array($rows) ? $rows : [], function ($row) use ($user): bool {
            return is_array($row) && ($row['user'] ?? null) === $user;
        }));
    };
    $sections = pmssAgentDiagnosticsSupportDropOutput($sections);
    $sections['users'] = ['count' => count((array) ($sections['users']['list'] ?? []))];
    if (is_array($sections['cgroup']['docker_daemon_config']['findings'] ?? null)) {
        $sections['cgroup']['docker_daemon_config']['findings'] = array_values(array_filter($sections['cgroup']['docker_daemon_config']['findings'],
            function ($finding) use ($user): bool { return is_array($finding) && ($finding['name'] ?? null) === $user; }));
    }
    $sections['resources'] = $own($sections['resources'] ?? []);
    $sections['traffic'] = ['users' => $own($sections['traffic']['users'] ?? [])];
    // The hidepid probe names the account it sampled; the stats rows name the biggest processes.
    if (is_string($sections['cgroup']['hidepid_functional'] ?? null)) {
        $sections['cgroup']['hidepid_functional'] = preg_replace('/sample_user=\S+/', 'sample_user=-', $sections['cgroup']['hidepid_functional']);
    }
    if (is_array($sections['system']['stats_log_tail'] ?? null)) {
        $sections['system']['stats_log_tail'] = preg_replace('/ \| top_mem:[^|]*?(?= \||$)/', '', $sections['system']['stats_log_tail']);
    }
    if (is_array($sections['system_test']['checks'] ?? null)) {
        $sections['system_test']['checks'] = array_map(function ($check): array {
            return ['name' => (string) ($check['name'] ?? ''), 'status' => (string) ($check['status'] ?? '')];
        }, $sections['system_test']['checks']);
    }
    if (isset($sections['user_settings']) && is_array($sections['user_settings'])) {
        $sections['user_settings'] = array_filter($sections['user_settings'], function ($value): bool {
            return is_int($value) || is_float($value) || is_bool($value);
        });
    }
    return $sections;
}
