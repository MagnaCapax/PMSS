<?php
/** Account process facts from procfs: counts, ages, memory and descriptor use under fixed program labels only.
 * A command line is never read; a process name is only matched against the labels below (ADR 0418).
 * Loaded by accountSupport.php. @license GPL-3.0-only
 */
declare(strict_types=1);

/** Program bucket => process-name (comm, 15 characters) pattern. Only these fixed labels are ever reported. */
const PMSS_AGENT_DIAGNOSTICS_PROGRAMS = [
    'rtorrent' => '/^rtorrent/', 'lighttpd' => '/^lighttpd/', 'php_cgi' => '/^php-cgi/', 'qbittorrent' => '/^qbittorrent/',
    'deluged' => '/^deluged/', 'deluge_web' => '/^deluge-web/', 'jellyfin' => '/^jellyfin/', 'sonarr' => '/^sonarr/i',
    'radarr' => '/^radarr/i', 'lidarr' => '/^lidarr/i', 'prowlarr' => '/^prowlarr/i', 'bazarr' => '/^bazarr/i',
    'jackett' => '/^jackett/i', 'nzbget' => '/^nzbget/', 'sabnzbd' => '/^sabnzbd/i', 'syncthing' => '/^syncthing/',
    'filebrowser' => '/^filebrowser/', 'rclone' => '/^rclone/', 'dockerd' => '/^dockerd/', 'containers' => '/^containerd-shim/',
    'sftp_server' => '/^sftp-server/', 'screen' => '/^screen/',
];

/** Walk procfs for processes of one uid: count, oldest age and resident memory per fixed program bucket. */
function pmssAgentDiagnosticsAccountProcesses(int $uid): array
{
    $hz = (int) (pmssAgentDiagnosticsSupportCommand('getconf CLK_TCK') ?? '100') ?: 100;
    $uptime = (float) @file_get_contents(pmssAgentDiagnosticsSupportPath('/proc/uptime'));
    $rows = [];
    $pids = [];
    foreach (glob(pmssAgentDiagnosticsSupportPath('/proc/[0-9]*'), GLOB_ONLYDIR) ?: [] as $dir) {
        $status = (string) @file_get_contents($dir.'/status');
        if (preg_match('/^Uid:\s+(\d+)\s/m', $status, $match) !== 1 || (int) $match[1] !== $uid) continue;
        $comm = trim((string) @file_get_contents($dir.'/comm'));
        $bucket = 'other';
        foreach (PMSS_AGENT_DIAGNOSTICS_PROGRAMS as $name => $pattern) {
            if (preg_match($pattern, $comm) === 1) { $bucket = $name; break; }
        }
        $stat = (string) @file_get_contents($dir.'/stat');
        $close = strrpos($stat, ')');
        $fields = $close === false ? [] : preg_split('/\s+/', trim(substr($stat, $close + 1)));
        $age = isset($fields[19]) && $uptime > 0 ? max(0, (int) ($uptime - ((float) $fields[19]) / $hz)) : null;
        $rss = preg_match('/^VmRSS:\s+(\d+)\s+kB/m', $status, $match) === 1 ? (int) $match[1] : 0;
        $row = $rows[$bucket] ?? ['count' => 0, 'oldest_s' => null, 'rss_kib' => 0];
        $row['count']++;
        $row['rss_kib'] += $rss;
        if ($age !== null) $row['oldest_s'] = max((int) $row['oldest_s'], $age);
        $rows[$bucket] = $row;
        $pids[$bucket][] = $dir;
    }
    ksort($rows);
    return ['programs' => $rows, 'dirs' => $pids];
}

/** Open descriptors against the soft limit, the control socket and whether it answers, run as the account. */
function pmssAgentDiagnosticsAccountRtorrent(string $user, array $dirs): array
{
    $open = null;
    $limit = null;
    foreach ($dirs as $dir) {
        $entries = @scandir($dir.'/fd');
        $count = $entries === false ? null : max(0, count($entries) - 2);
        if ($count === null || ($open !== null && $count <= $open)) continue;
        $open = $count;
        $limits = (string) @file_get_contents($dir.'/limits');
        $limit = preg_match('/^Max open files\s+(\d+)/m', $limits, $match) === 1 ? (int) $match[1] : null;
    }
    $socket = pmssAgentDiagnosticsSupportPath('/home/'.$user.'/.rtorrent.socket');
    $answers = 'no_socket';
    if (!is_link($socket) && file_exists($socket) && filetype($socket) === 'socket') {
        // A tenant-owned path is only ever connected to as the tenant, never as root.
        $probe = '$s=@stream_socket_client("unix://".$argv[1],$e,$m,3); if(!$s){echo "no";exit;} stream_set_timeout($s,3);'
            .'$b="<?xml version=\"1.0\"?><methodCall><methodName>system.client_version</methodName></methodCall>";'
            .'$h="CONTENT_LENGTH\0".strlen($b)."\0SCGI\0"."1\0"; fwrite($s,strlen($h).":".$h.",".$b);'
            .'echo strpos((string)stream_get_contents($s,4096),"<methodResponse")!==false?"yes":"no";';
        $inner = 'timeout --kill-after=2 5 php -r '.escapeshellarg($probe).' '.escapeshellarg($socket);
        $out = pmssAgentDiagnosticsSupportCommand('su -s /bin/bash '.escapeshellarg($user).' -c '.escapeshellarg($inner).' 2>/dev/null');
        $answers = in_array($out, ['yes', 'no'], true) ? $out : 'unknown';
    }
    return ['open_files' => $open, 'open_files_limit' => $limit, 'control_socket_answers' => $answers];
}
